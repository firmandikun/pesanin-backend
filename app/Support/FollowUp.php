<?php

namespace App\Support;

use App\Models\Order;
use App\Models\User;
use App\Models\UserIntegration;
use App\Models\WaMessage;
use App\Support\WhatsApp\WhatsAppCloud;

/**
 * Follow up WhatsApp without paying per message:
 *  - by default the CS sends it from their own WhatsApp (wa.me link, free);
 *  - when the buyer messaged the seller's WhatsApp Cloud number in the last 24 hours, the customer-service window is
 *    open and a free-form reply costs nothing, so Pesanin sends it straight through the official API.
 * Business-initiated template messages (the paid kind) are never used here.
 */
class FollowUp
{
    public const WINDOW_HOURS = 24;

    /** Queue: orders from the last N days that still need a message. */
    public const QUEUE_DAYS = 14;

    /** The seller's WhatsApp Cloud integration when its 24-hour window with this buyer is open. */
    public static function openWindow(User $user, ?string $phone): ?UserIntegration
    {
        $waId = WhatsApp::normalize($phone);
        if ($waId === '') {
            return null;
        }
        $i = UserIntegration::where('user_id', $user->id)->where('provider', 'whatsapp_cloud')->where('status', 'active')->first();
        $phoneId = $i?->settings['phone_number_id'] ?? null;
        if (! $phoneId || ! WhatsAppCloud::for($i)) {
            return null;
        }
        $open = WaMessage::where('user_id', $user->id)->where('phone_number_id', $phoneId)->where('wa_id', $waId)
            ->where('direction', 'in')->where('sent_at', '>=', now()->subHours(self::WINDOW_HOURS))->exists();

        return $open ? $i : null;
    }

    /** Which template fits the order now (same rules as the order list's follow-up button). */
    public static function suggestedEvent(Order $o): string
    {
        return match (true) {
            (bool) $o->is_abandoned => 'followup_1',
            $o->status === 'completed' || $o->shipping_status !== 'not_shipped' => $o->tracking_number ? 'completed' : 'upselling',
            $o->status === 'processing' => 'processing',
            (int) $o->followup_count === 0 => 'welcome',
            default => 'followup_'.min(5, (int) $o->followup_count),
        };
    }

    /**
     * Send one follow-up: through the API when the window is open (free), otherwise return a wa.me link for the CS.
     *
     * @return array{via: 'api'|'manual', url: ?string, message: string}
     */
    public static function send(User $user, Order $order, string $message, bool $allowApi = true): array
    {
        if ($allowApi && ($i = self::openWindow($user, $order->phone))) {
            $to = WhatsApp::normalize($order->phone);
            try {
                $r = WhatsAppCloud::for($i)->sendText($to, $message);
                WaMessage::create([
                    'user_id' => $user->id, 'phone_number_id' => $i->settings['phone_number_id'], 'wa_id' => $to, 'direction' => 'out',
                    'message_id' => $r['messages'][0]['id'] ?? null, 'type' => 'text', 'text' => $message, 'status' => 'sent', 'sent_at' => now(),
                ]);

                return ['via' => 'api', 'url' => null, 'message' => $message];
            } catch (\Throwable $e) {
                report($e); // fall back to the CS's own WhatsApp
            }
        }

        return ['via' => 'manual', 'url' => WhatsApp::link($order->phone, $message), 'message' => $message];
    }

    /**
     * Orders that still need a message, oldest first: never contacted, or a transfer still unpaid (up to 5 reminders),
     * plus checkouts left behind in the last 3 days that nobody followed up. Locked (over-quota) orders are left out.
     *
     * @return list<array<string, mixed>>
     */
    public static function queue(User $user, int $limit = 50): array
    {
        $templates = $user->followupTemplates()->where('is_active', true)->get()->keyBy('event');
        if ($templates->isEmpty()) {
            return [];
        }
        $since = now()->subDays(self::QUEUE_DAYS);
        $orders = $user->orders()->getQuery()
            ->where('channel', '!=', 'shopee')->whereNull('marketplace_shop_id')
            ->whereNotNull('phone')->where('phone', '!=', '')
            ->whereNotIn('status', ['cancelled', 'refunded', 'completed'])
            ->where(fn ($q) => $q
                ->where(fn ($a) => $a->where('is_abandoned', false)->whereNull('archived_at')->where('created_at', '>=', $since)->where(fn ($n) => $n
                    ->whereNull('cs_contacted_at')
                    ->orWhere(fn ($u) => $u->where('payment_status', 'unpaid')->where('payment_method', '!=', 'cod')->where('followup_count', '<', 5))))
                ->orWhere(fn ($b) => $b->where('is_abandoned', true)->whereNull('archived_at')->where('followup_count', 0)->where('created_at', '>=', now()->subDays(3))))
            ->with('product:id,name')->orderBy('created_at')->limit($limit * 2)->get();

        $out = [];
        foreach ($orders as $o) {
            if (count($out) >= $limit || OrderQuota::locked($o, $user)) {
                continue;
            }
            $event = self::suggestedEvent($o);
            $t = $templates->get($event) ?? $templates->get('followup_1') ?? $templates->first();
            $o->setRelation('user', $user);
            $out[] = [
                'id' => $o->id, 'code' => $o->code, 'customer_name' => $o->customer_name, 'phone' => $o->phone,
                'product' => $o->product ? $o->productLabel() : null, 'total' => (int) $o->total, 'status' => $o->status, 'payment_status' => $o->payment_status,
                'is_abandoned' => (bool) $o->is_abandoned, 'followup_count' => (int) $o->followup_count, 'created_at' => $o->created_at,
                'event' => $t->event, 'template' => $t->name, 'message' => WhatsApp::fill($t->message, $o),
                'free_api' => self::openWindow($user, $o->phone) !== null,
            ];
        }

        return $out;
    }
}
