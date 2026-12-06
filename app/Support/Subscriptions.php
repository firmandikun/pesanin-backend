<?php

namespace App\Support;

use App\Models\SubscriptionInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class Subscriptions
{
    /** Issue an unpaid invoice, cancelling any earlier unpaid one. Renewing the active plan extends from its expiry. */
    public static function createInvoice(User $user, string $plan, string $billing, string $method, ?string $track = null, bool $addon = false): SubscriptionInvoice
    {
        $track ??= Plans::track($user);
        $amount = Plans::price($plan, $billing, $track, $addon);
        // Renewing the same plan & track extends from its expiry; any change starts now.
        $same = Plans::current($user) === $plan && Plans::track($user) === $track;
        $start = $same && $user->plan_expires_at?->isFuture() ? $user->plan_expires_at->copy()->startOfDay() : now();
        $end = $billing === 'yearly' ? $start->copy()->addYear() : $start->copy()->addMonth();
        $tax = (int) round($amount * Plans::TAX_PERCENT / 100);

        return DB::transaction(function () use ($user, $plan, $billing, $method, $amount, $tax, $start, $end, $track, $addon) {
            $user->subscriptionInvoices()->where('status', 'unpaid')->update(['status' => 'cancelled']);

            return $user->subscriptionInvoices()->create([
                'number' => 'INV/PSN/'.now()->format('ymd').'/'.strtoupper(bin2hex(random_bytes(3))),
                'plan' => $plan, 'billing' => $billing, 'track' => $track, 'addon' => $addon,
                'amount' => $amount, 'tax' => $tax, 'total' => $amount + $tax,
                'method' => $method, 'pay_code' => self::payCode($method, $user->id),
                'status' => 'unpaid', 'period_start' => $start->toDateString(), 'period_end' => $end->toDateString(),
                'due_at' => now()->addDay(),
            ]);
        });
    }

    /** Payment received: activate the invoice's plan until the end of its period. */
    public static function markPaid(SubscriptionInvoice $invoice, string $via = ''): void
    {
        $applied = DB::transaction(function () use ($invoice) {
            // Claimed atomically: the Midtrans notification and the billing page's status check can both arrive.
            if (! SubscriptionInvoice::whereKey($invoice->id)->where('status', '!=', 'paid')->update(['status' => 'paid', 'paid_at' => now()])) {
                return false;
            }
            $invoice->refresh();
            $invoice->user->forceFill(array_filter(['plan_track' => $invoice->track], fn ($v) => $v !== null) + [
                'plan' => $invoice->plan, 'plan_billing' => $invoice->billing, 'plan_addon' => (bool) $invoice->addon,
                'plan_expires_at' => \Carbon\Carbon::parse($invoice->period_end)->endOfDay(), 'plan_auto_renew' => true,
            ])->save();

            return true;
        });
        if ($applied) {
            \App\Models\ActivityLog::record($invoice->user, 'billing.paid', "Pembayaran {$invoice->number} diterima".($via ? " ({$via})" : ''));
        }
    }

    private static function payCode(string $method, int $userId): ?string
    {
        $prefix = ['va_bca' => '39358', 'va_bni' => '8808', 'va_bri' => '26215', 'va_mandiri' => '89608'][$method] ?? null;

        return $prefix ? $prefix.str_pad((string) $userId, 6, '0', STR_PAD_LEFT).random_int(1000, 9999) : null;
    }
}
