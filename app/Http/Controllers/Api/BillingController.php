<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\SubscriptionInvoice;
use App\Support\Plans;
use App\Support\Subscriptions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Pesanin subscription: plan status, usage, and invoices. No payment gateway yet — invoices carry static pay codes. */
class BillingController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user();
        $this->expireOverdue($user->id);

        if ($mt = \App\Support\Midtrans\Midtrans::platform()) {
            foreach ($user->subscriptionInvoices()->where('status', 'unpaid')->get() as $inv) {
                try {
                    $st = $mt->status(\App\Support\Midtrans\Midtrans::invoiceOrderId($inv));
                    // No transaction yet (payment page not opened, Midtrans answers 404): still waiting, not failed.
                    if (empty($st['transaction_status'])) {
                        continue;
                    }
                    $outcome = \App\Support\Midtrans\Midtrans::outcome($st);
                    if ($outcome === 'paid') {
                        Subscriptions::markPaid($inv, 'Midtrans');
                    } elseif ($outcome === 'failed') {
                        $inv->update(['status' => 'cancelled']);
                    }
                } catch (\Throwable) {
                }
            }
        }

        $plan = Plans::current($user);
        $track = Plans::track($user);
        $catalog = fn (string $t) => collect(Plans::all($t))->map(fn ($p, $id) => Plans::publicCard($id, $p, $t) + [
            'self_serve' => in_array($id, Plans::SELF_SERVE, true),
            'addon_monthly' => in_array($id, Plans::SELF_SERVE, true) ? Plans::monthly($id, $t, true) - $p['monthly'] : 0,
            'unlocks' => collect(Plans::features())->filter(fn ($need, $f) => $p['rank'] >= Plans::PLANS[$need]['rank'] && (Plans::FEATURE_TRACK[$f] ?? $t) === $t)->keys()->values(),
        ])->values();

        return [
            'plan' => $plan,
            'track' => $track, 'addon' => Plans::hasAddon($user), 'effective' => Plans::forUser($user),
            'tracks' => Plans::TRACKS, 'yearly_discount' => Plans::YEARLY_DISCOUNT, 'addon_discount' => Plans::ADDON_DISCOUNT,
            'coming_soon' => Plans::COMING_SOON, 'addon_on_sale' => Plans::addonOnSale(),
            'catalog' => ['marketplace' => $catalog('marketplace'), 'social' => $catalog('social')],
            'billing' => $plan === 'gratis' ? null : $user->plan_billing,
            'expires_at' => $plan === 'gratis' ? null : $user->plan_expires_at,
            'auto_renew' => (bool) $user->plan_auto_renew,
            'lapsed' => $user->plan !== 'gratis' && $plan === 'gratis',
            'subscription' => Plans::status($user),
            'trial_days' => Plans::TRIAL_DAYS,
            'grace_days' => Plans::GRACE_DAYS,
            'usage' => Plans::usage($user),
            'plans' => $catalog($track),
            'tax_percent' => Plans::TAX_PERCENT,
            'methods' => Plans::METHODS,
            // Snap popup (client key is public by design; the server key never leaves the backend).
            'midtrans' => \App\Support\Midtrans\Midtrans::platform() ? [
                'client_key' => config('services.midtrans.client_key'), 'production' => (bool) config('services.midtrans.production'),
            ] : null,
            'invoices' => $user->subscriptionInvoices()->latest('id')->limit(30)->get(),
            'can_simulate' => app()->isLocal(),
        ];
    }

    public function checkout(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'plan' => ['required', Rule::in(Plans::SELF_SERVE)],
            'track' => ['nullable', Rule::in(array_keys(Plans::TRACKS))],
            'addon' => 'nullable|boolean',
            'billing' => 'required|in:monthly,yearly',
            // With Midtrans the buyer picks QRIS / VA / e-wallet in the Snap window; the old method list is only the
            // fallback when no Midtrans key is configured.
            'method' => [\App\Support\Midtrans\Midtrans::platform() ? 'nullable' : 'required', Rule::in([...Plans::METHODS, Plans::MIDTRANS_METHOD])],
        ]);

        $track = $data['track'] ?? Plans::track($user);
        abort_if(in_array($track, Plans::COMING_SOON, true) && Plans::track($user) !== $track, 422, Plans::TRACKS[$track].' segera hadir. Untuk sekarang pilih paket '.Plans::TRACKS['marketplace'].'.');
        abort_if(! empty($data['addon']) && ! Plans::addonOnSale(), 422, 'Add-on jalur kedua belum tersedia.');
        $method = \App\Support\Midtrans\Midtrans::platform() ? Plans::MIDTRANS_METHOD : $data['method'];
        $invoice = Subscriptions::createInvoice($user, $data['plan'], $data['billing'], $method, $track, (bool) ($data['addon'] ?? false));
        ActivityLog::record($user, 'billing.checkout', "Membuat tagihan {$invoice->number} paket ".Plans::all($track)[$data['plan']]['name'].' '.Plans::TRACK_SHORT[$track].(! empty($data['addon']) ? ' + add-on' : ''));

        // Pay through Pesanin's own Midtrans account when configured (.env MIDTRANS_SERVER_KEY): the page opens the
        // Snap popup with snap_token.
        $this->snapFor($invoice);

        return response()->json($invoice->fresh(), 201);
    }

    /** "Bayar" on an unpaid invoice: its Snap token (created once, reused while valid) for the payment popup. */
    public function pay(Request $request, SubscriptionInvoice $invoice)
    {
        abort_unless($invoice->user_id === $request->user()->id, 404);
        abort_unless($invoice->status === 'unpaid', 422, 'Tagihan ini sudah tidak menunggu pembayaran.');
        abort_unless(\App\Support\Midtrans\Midtrans::platform(), 422, 'Pembayaran online belum aktif. Hubungi tim Pesanin.');
        abort_unless($this->snapFor($invoice), 502, 'Midtrans belum bisa dihubungi. Coba lagi sebentar lagi.');

        return $invoice->fresh();
    }

    /** Snap token + payment link for an invoice; false when Midtrans isn't configured or refused. */
    private function snapFor(SubscriptionInvoice $invoice): bool
    {
        if ($invoice->snap_token) {
            return true;
        }
        $mt = \App\Support\Midtrans\Midtrans::platform();
        if (! $mt) {
            return false;
        }
        try {
            $snap = $mt->forInvoice($invoice->load('user'), rtrim(config('app.frontend_url'), '/').'/settings/billing');
            $invoice->update(['payment_url' => $snap['redirect_url'], 'snap_token' => $snap['token']]);

            return true;
        } catch (\Throwable $e) {
            // An older invoice whose Snap page was already created: its token is the last part of the payment link.
            if ($invoice->payment_url && preg_match('#/([0-9a-f-]{20,})$#i', $invoice->payment_url, $m)) {
                $invoice->update(['snap_token' => $m[1]]);

                return true;
            }
            \Illuminate\Support\Facades\Log::warning("Midtrans invoice {$invoice->number}: {$e->getMessage()}");

            return false;
        }
    }

    public function cancel(Request $request, SubscriptionInvoice $invoice)
    {
        abort_unless($invoice->user_id === $request->user()->id, 404);
        abort_unless($invoice->status === 'unpaid', 422, 'Tagihan ini sudah tidak bisa dibatalkan.');
        $invoice->update(['status' => 'cancelled']);

        return $invoice;
    }

    /** Local-only stand-in for a payment gateway callback. */
    public function simulatePay(Request $request, SubscriptionInvoice $invoice)
    {
        abort_unless(app()->isLocal(), 404);
        abort_unless($invoice->user_id === $request->user()->id, 404);
        abort_unless($invoice->status === 'unpaid', 422, 'Tagihan ini tidak menunggu pembayaran.');

        DB::transaction(function () use ($invoice) {
            $invoice->update(['status' => 'paid', 'paid_at' => now()]);
            $invoice->user->forceFill(array_filter(['plan_track' => $invoice->track], fn ($v) => $v !== null) + [
                'plan' => $invoice->plan, 'plan_billing' => $invoice->billing, 'plan_addon' => (bool) $invoice->addon,
                'plan_expires_at' => Carbon::parse($invoice->period_end)->endOfDay(), 'plan_auto_renew' => true,
            ])->save();
        });
        ActivityLog::record($request->user(), 'billing.paid', "Pembayaran {$invoice->number} diterima");

        return $invoice->fresh();
    }

    /** Stay on the free plan once the trial or a paid plan is over (unlocks the app with Gratis limits). */
    public function chooseFree(Request $request)
    {
        $user = $request->user();
        abort_unless(in_array(Plans::status($user)['status'], ['expired', 'free'], true), 422, 'Paket kamu masih aktif.');
        $user->forceFill(['plan' => 'gratis', 'plan_billing' => null, 'plan_expires_at' => null, 'plan_auto_renew' => false])->save();
        ActivityLog::record($user, 'billing.free', 'Memilih paket Gratis');

        return $user->fresh();
    }

    /** Switch track while on Gratis or the trial (a paid plan changes track through a new invoice). */
    public function track(Request $request)
    {
        $user = $request->user();
        $data = $request->validate(['track' => ['required', Rule::in(array_keys(Plans::TRACKS))]]);
        abort_unless(in_array(Plans::status($user)['status'], ['free', 'trial', 'expired'], true), 422, 'Paket berbayar pindah jalur lewat tagihan baru: pilih paket di jalur yang diinginkan.');
        abort_if(in_array($data['track'], Plans::COMING_SOON, true) && Plans::track($user) !== $data['track'], 422, Plans::TRACKS[$data['track']].' segera hadir.');
        $user->forceFill(['plan_track' => $data['track']])->save();
        ActivityLog::record($user, 'billing.track', 'Pindah ke jalur '.Plans::TRACKS[$data['track']]);

        return ['track' => $data['track'], 'effective' => Plans::forUser($user->fresh())];
    }

    public function autoRenew(Request $request)
    {
        $data = $request->validate(['auto_renew' => 'required|boolean']);
        $request->user()->forceFill(['plan_auto_renew' => $data['auto_renew']])->save();

        return ['auto_renew' => $data['auto_renew']];
    }

    private function expireOverdue(int $userId): void
    {
        SubscriptionInvoice::where('user_id', $userId)->where('status', 'unpaid')->where('due_at', '<', now())->update(['status' => 'expired']);
    }
}
