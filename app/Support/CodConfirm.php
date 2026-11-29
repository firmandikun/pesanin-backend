<?php

namespace App\Support;

use App\Http\Controllers\Api\WhatsAppChatController;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Models\WaMessage;
use App\Support\WhatsApp\WhatsAppCloud;
use Throwable;

/**
 * Konfirmasi COD otomatis: right after a COD order comes in, the buyer gets a WhatsApp template asking to reply
 * "YA" (or tap a button). The parcel is held — auto resi skips it — until the buyer confirms; a "batal" reply or no
 * reply in time alerts the seller/CS. Low-risk buyers (by Risiko COD) can be skipped so loyal customers aren't asked.
 *
 * Settings in user settings "automation": cod_confirm, cod_confirm_template {name, language, variables},
 * cod_confirm_level (all | medium | high), cod_confirm_hours, cod_confirm_chat and cod_confirm_wait (minutes).
 *
 * Saving on Meta fees (WhatsApp's 24-hour window: after the buyer writes, replies are free for 24 hours):
 *  - "Konfirmasi lewat chat" (cod_confirm_chat): after checkout the buyer is sent to the store's WhatsApp Business
 *    number with "… konfirmasi pesanan ORD-123. YA, kirim" already typed — sending it confirms the order for free.
 *  - The paid template waits cod_confirm_wait minutes for that chat, and is skipped altogether when the buyer
 *    wrote in the last 24 hours: a free text message is sent instead.
 */
class CodConfirm
{
    /** Statuses that keep a COD parcel from being shipped automatically. */
    public const HOLD = ['waiting', 'declined', 'no_reply', 'failed'];

    public const LABELS = [
        'skipped' => 'Tidak perlu konfirmasi', 'waiting' => 'Menunggu konfirmasi', 'confirmed' => 'Dikonfirmasi pembeli',
        'declined' => 'Pembeli membatalkan', 'no_reply' => 'Tidak membalas', 'failed' => 'WA konfirmasi gagal terkirim',
    ];

    private const YES = '/^(ya+|iya+|y|yes|ok|oke+|okay|siap|benar|betul|lanjut|lanjutkan|setuju|konfirmasi|jadi|kirim)\b/u';

    private const NO = '/^(tidak|tdk|gak|ga|nggak|enggak|engga|no|batal|batalkan|cancel|cancelled|gajadi|ga jadi|gak jadi|tidak jadi)\b/u';

    public static function settings(User $user): array
    {
        $a = OrderAutomation::settings($user);

        return [
            'enabled' => (bool) ($a['cod_confirm'] ?? false), 'template' => $a['cod_confirm_template'] ?? null,
            'level' => in_array($a['cod_confirm_level'] ?? null, ['all', 'medium', 'high'], true) ? $a['cod_confirm_level'] : 'all',
            'hours' => max(1, min(72, (int) ($a['cod_confirm_hours'] ?? 12))),
            'chat' => (bool) ($a['cod_confirm_chat'] ?? true), 'wait' => max(0, min(120, (int) ($a['cod_confirm_wait'] ?? 15))),
        ];
    }

    /** On, with a template and a connected WhatsApp number: only then are parcels held. */
    public static function active(User $user): bool
    {
        $s = self::settings($user);

        return $s['enabled'] && ! empty($s['template']['name']) && WhatsAppChatController::integration($user) !== null;
    }

    /** Did this buyer write to the store's WhatsApp in the last 24 hours (free replies)? */
    public static function windowOpen(int $userId, ?string $phone): bool
    {
        $wa = Customer::normalizePhone($phone);

        return $wa && WaMessage::where('user_id', $userId)->where('direction', 'in')->where('wa_id', $wa)->where('sent_at', '>=', now()->subHours(24))->exists();
    }

    /**
     * Checkout success page: send a COD buyer to the store's WhatsApp Business number with the confirmation typed,
     * so the buyer's own message confirms the order (and opens the free 24-hour window). Null when not applicable.
     */
    public static function chatLink(Order $o): ?string
    {
        $user = $o->user;
        if ($o->payment_method !== 'cod' || ! $user || ! self::active($user) || ! self::settings($user)['chat']) {
            return null;
        }
        $phone = WhatsAppChatController::integration($user)?->settings['display_phone'] ?? null;

        return $phone ? WhatsApp::link($phone, "Halo, saya konfirmasi pesanan {$o->code} (COD). YA, kirim.") : null;
    }

    /** Should auto resi wait for this order? */
    public static function holds(Order $o, bool $active): bool
    {
        if (! $active || $o->payment_method !== 'cod') {
            return false;
        }
        // Orders from before the feature ran (older than the automation window) ship as before.
        return in_array($o->cod_confirm_status, self::HOLD, true)
            || ($o->cod_confirm_status === null && $o->created_at && $o->created_at->gte(now()->subDays(OrderAutomation::RECENT_DAYS)));
    }

    /** Every 30 s (orders:automate): send the confirmation for new COD orders, then flag the ones nobody answered. */
    public static function run(): int
    {
        $n = 0;
        foreach (User::where('settings->automation->cod_confirm', true)->get() as $user) {
            if (! self::active($user)) {
                continue;
            }
            $orders = self::pending($user)->whereNull('cod_confirm_status')->where('created_at', '>=', now()->subDays(OrderAutomation::RECENT_DAYS))
                ->orderBy('id')->limit(30)->get();
            CodRisk::attach($orders, $user->id);
            foreach ($orders as $o) {
                // cod_risk is a display attribute (not a column): read it, then drop it before saving.
                $level = $o->cod_risk['level'] ?? 'low';
                $o->offsetUnset('cod_risk');
                $n += self::ask($o, $user, $level) ? 1 : 0;
            }
            self::expire($user);
        }

        return $n;
    }

    private static function pending(User $user)
    {
        return Order::where('user_id', $user->id)->where('channel', '!=', 'shopee')->where('is_abandoned', false)->where('payment_method', 'cod')
            ->whereIn('status', ['pending', 'processing'])->where('shipping_status', 'not_shipped');
    }

    /** Send the WhatsApp template (or skip a low-risk buyer). Returns true when a message went out. */
    public static function ask(Order $o, User $user, string $level = 'low'): bool
    {
        $s = self::settings($user);
        $needed = match ($s['level']) {
            'high' => $level === 'high',
            'medium' => in_array($level, ['medium', 'high'], true),
            default => true,
        };
        if (! $needed) {
            $o->forceFill(['cod_confirm_status' => 'skipped'])->save();

            return false;
        }
        $integration = WhatsAppChatController::integration($user);
        $wa = WhatsAppCloud::for($integration);
        $to = Customer::normalizePhone($o->phone);
        $open = self::windowOpen($user->id, $o->phone);
        // Konfirmasi lewat chat: give the buyer a few minutes to send the prefilled message before paying for a template.
        if (! $open && $s['chat'] && $o->created_at && $o->created_at->gt(now()->subMinutes($s['wait']))) {
            return false;
        }
        try {
            abort_unless($wa && $to, 422, 'Nomor pembeli atau WhatsApp toko belum siap.');
            $o->loadMissing('product:id,name');
            if ($open) {
                // Inside the 24-hour window: a normal message is free (no template needed).
                self::text($o, $user, "Halo {$o->customer_name}, pesanan {$o->code} (".($o->items || $o->product ? $o->productLabel() : 'pesanan').') total Rp'.number_format((int) $o->total, 0, ',', '.')
                    ." dibayar saat paket tiba (COD).\n\nBalas *YA* untuk kami kirim, atau *BATAL* jika tidak jadi.", '[Konfirmasi COD]');
                $o->forceFill(['cod_confirm_status' => 'waiting', 'cod_confirm_sent_at' => now()])->save();

                return true;
            }
            $params = array_slice([$o->customer_name ?: 'Kak', $o->code, ($o->items || $o->product ? $o->productLabel() : 'pesanan'), 'Rp'.number_format((int) $o->total, 0, ',', '.')],
                0, (int) ($s['template']['variables'] ?? 2));
            $res = $wa->sendTemplate($to, $s['template']['name'], $s['template']['language'] ?? 'id', $params);
            if ($mid = $res['messages'][0]['id'] ?? null) {
                WaMessage::firstOrCreate(['message_id' => $mid], [
                    'user_id' => $user->id, 'phone_number_id' => $integration->settings['phone_number_id'] ?? null,
                    'wa_id' => $res['contacts'][0]['wa_id'] ?? $to, 'contact_name' => $o->customer_name, 'direction' => 'out', 'type' => 'template',
                    'text' => "[Konfirmasi COD] {$o->code} · Rp".number_format((int) $o->total, 0, ',', '.'), 'status' => 'sent', 'read' => true, 'sent_at' => now(),
                ]);
            }
            $o->forceFill(['cod_confirm_status' => 'waiting', 'cod_confirm_sent_at' => now()])->save();

            return true;
        } catch (Throwable $e) {
            $o->forceFill(['cod_confirm_status' => 'failed', 'cod_confirm_sent_at' => now()])->save();
            self::alert($o, 'WA konfirmasi COD gagal', "{$o->code}: ".mb_substr($e->getMessage(), 0, 150).'. Konfirmasi manual ke pembeli, lalu tandai di detail pesanan.');

            return false;
        }
    }

    /** Waiting longer than the seller's limit: flag "tidak membalas" so CS calls the buyer before shipping. */
    private static function expire(User $user): void
    {
        $s = self::settings($user);
        foreach (self::pending($user)->where('cod_confirm_status', 'waiting')->where('cod_confirm_sent_at', '<', now()->subHours($s['hours']))->limit(50)->get() as $o) {
            $o->forceFill(['cod_confirm_status' => 'no_reply'])->save();
            self::alert($o, 'Pembeli COD belum konfirmasi', "{$o->code} ({$o->customer_name}) belum membalas {$s['hours']} jam. Hubungi dulu sebelum dikirim.");
        }
    }

    /**
     * Incoming WhatsApp message (webhook): a YA / BATAL reply — or the prefilled "konfirmasi pesanan ORD-123. YA"
     * from the checkout page — settles the buyer's COD order (the one named in the message, else the newest waiting).
     */
    public static function reply(int $userId, string $waId, string $text): ?Order
    {
        $t = mb_strtolower(trim(preg_replace('/[^\p{L}\p{N}\s-]+/u', ' ', $text)));
        $phone = Customer::normalizePhone($waId);
        // Waiting ones, and fresh COD orders not asked yet (the buyer wrote from the checkout page first).
        $candidates = Order::where('user_id', $userId)->where('payment_method', 'cod')->where('created_at', '>=', now()->subDays(7))
            ->where(fn ($w) => $w->whereIn('cod_confirm_status', ['waiting', 'no_reply', 'failed'])
                ->orWhere(fn ($x) => $x->whereNull('cod_confirm_status')->whereIn('status', ['pending', 'processing'])->where('shipping_status', 'not_shipped')))
            ->latest('id')->limit(50)->get()->filter(fn (Order $o) => Customer::normalizePhone($o->phone) === $phone)->values();
        if ($candidates->isEmpty()) {
            return null;
        }
        $named = $candidates->first(fn (Order $o) => $o->code && str_contains($t, mb_strtolower($o->code)));
        $no = preg_match(self::NO, $t) === 1 || preg_match('/\b(batal|batalkan|cancel|tidak jadi|gak jadi|ga jadi)\b/u', $t) === 1;
        $yes = ! $no && (preg_match(self::YES, $t) === 1 || ($named && preg_match('/\b(ya|iya|konfirmasi|kirim)\b/u', $t) === 1));
        if (! $yes && ! $no) {
            return null;
        }
        // A bare "ya" settles only an order that was actually asked; the prefilled message names its order.
        $order = $named ?? $candidates->first(fn (Order $o) => $o->cod_confirm_status !== null);
        if (! $order) {
            return null;
        }
        $order->forceFill(['cod_confirm_status' => $yes ? 'confirmed' : 'declined', 'cod_confirmed_at' => now()])->save();
        $user = User::find($userId);
        if ($no) {
            self::alert($order, 'Pembeli membatalkan pesanan COD', "{$order->code} ({$order->customer_name}) membalas: \"".mb_strimwidth($text, 0, 60, '…').'". Batalkan pesanan atau hubungi pembeli.');
            $user && self::text($order, $user, "Baik kak, pesanan {$order->code} tidak kami kirim. Kalau berubah pikiran, balas pesan ini ya.", '[Konfirmasi COD]', true);
        } elseif ($user) {
            // The buyer just wrote, so this thank-you is free.
            self::text($order, $user, "Terima kasih kak {$order->customer_name}, pesanan {$order->code} dikonfirmasi dan segera kami kirim. 🙏", '[Konfirmasi COD]', true);
        }

        return $order;
    }

    /** A normal (free, inside the 24-hour window) WhatsApp text, logged in the Chat inbox. $quiet: never throws. */
    private static function text(Order $o, User $user, string $body, string $tag, bool $quiet = false): void
    {
        try {
            $integration = WhatsAppChatController::integration($user);
            $to = Customer::normalizePhone($o->phone);
            $res = WhatsAppCloud::for($integration)?->sendText($to, $body);
            if ($mid = $res['messages'][0]['id'] ?? null) {
                WaMessage::firstOrCreate(['message_id' => $mid], [
                    'user_id' => $user->id, 'phone_number_id' => $integration->settings['phone_number_id'] ?? null, 'wa_id' => $to,
                    'contact_name' => $o->customer_name, 'direction' => 'out', 'type' => 'text', 'text' => $body, 'status' => 'sent', 'read' => true, 'sent_at' => now(),
                ]);
            }
        } catch (Throwable $e) {
            if (! $quiet) {
                throw $e;
            }
            \Illuminate\Support\Facades\Log::warning("COD confirm text {$o->code}: {$e->getMessage()}");
        }
    }

    /** Manual from the order detail (CS confirmed by phone, or the buyer cancelled in chat). */
    public static function set(Order $o, string $status): void
    {
        $o->forceFill(['cod_confirm_status' => $status, 'cod_confirmed_at' => in_array($status, ['confirmed', 'declined'], true) ? now() : null])->save();
    }

    /** Seller notification, plus the order's CS (if any) sees it through the order link. */
    private static function alert(Order $o, string $title, string $body): void
    {
        Notifier::send($o->user_id, 'order', $title, $body, '/orders?search='.$o->code, $o->id);
    }
}
