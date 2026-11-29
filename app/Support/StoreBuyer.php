<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\Store;
use App\Models\StoreCustomer;
use App\Models\StoreMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Toko Online buyer sessions and store chat.
 * Buyers send their token in the X-Buyer-Token header (kept apart from the seller's Bearer token); only its SHA-256
 * is stored, it belongs to one store, and it expires after 90 days.
 */
class StoreBuyer
{
    public const HEADER = 'X-Buyer-Token';

    public const TTL_DAYS = 90;

    /** @var array<int, string> store id => slug, for product links in messages */
    private static array $slugs = [];

    public static function issue(StoreCustomer $c): string
    {
        $plain = Str::random(48);
        DB::table('store_customer_tokens')->insert([
            'store_customer_id' => $c->id, 'token' => hash('sha256', $plain),
            'expires_at' => now()->addDays(self::TTL_DAYS), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $c->forceFill(['last_login_at' => now()])->save();

        return $plain;
    }

    /** The signed-in buyer of this store, or null. */
    public static function resolve(Request $request, Store $store): ?StoreCustomer
    {
        $plain = (string) $request->header(self::HEADER);
        if (strlen($plain) < 20) {
            return null;
        }
        $row = DB::table('store_customer_tokens')->where('token', hash('sha256', $plain))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->first();
        $buyer = $row ? StoreCustomer::where('store_id', $store->id)->find($row->store_customer_id) : null;
        if ($buyer && (! $row->last_used_at || now()->diffInMinutes($row->last_used_at, true) > 10)) {
            DB::table('store_customer_tokens')->where('id', $row->id)->update(['last_used_at' => now()]);
        }

        return $buyer;
    }

    public static function forget(Request $request): void
    {
        DB::table('store_customer_tokens')->where('token', hash('sha256', (string) $request->header(self::HEADER)))->delete();
    }

    /** New buyer account; also added to the seller's Pelanggan list (CRM) when the phone isn't there yet. */
    public static function register(Store $store, array $data): StoreCustomer
    {
        $phone = WhatsApp::normalize($data['phone']);
        $c = new StoreCustomer(['name' => $data['name'], 'phone' => $phone, 'email' => $data['email'] ?? null, 'password' => $data['password']]);
        $c->store_id = $store->id;
        $crm = Customer::where('user_id', $store->user_id)->whereIn('phone', array_unique([$phone, $data['phone'], '0'.substr($phone, 2)]))->first();
        if (! $crm) {
            $crm = new Customer(['name' => $data['name'], 'phone' => $phone, 'email' => $data['email'] ?? null, 'source' => 'store']);
            $crm->user_id = $store->user_id;
            $crm->save();
        }
        $c->customer_id = $crm->id;
        $c->save();

        return $c;
    }

    /** A buyer's message to the store: saved for the inbox; the seller gets one notification per burst. */
    /** Snapshot of a store product a buyer asks about (kept as it was, even if the product changes later). */
    public static function productSnapshot(Store $store, ?string $slug, ?string $variant = null): ?array
    {
        if (! $slug) {
            return null;
        }
        $p = \App\Models\Product::where('user_id', $store->user_id)->where('slug', $slug)->where('status', 'active')->first();
        if (! $p) {
            return null;
        }
        $v = collect($p->variants ?? [])->firstWhere('name', $variant);

        return ['id' => $p->id, 'slug' => $p->slug, 'name' => $p->name, 'variant' => $v ? $v['name'] : null,
            'price' => $p->unitPrice($v ? $v['name'] : null, 1), 'image' => ($v['image'] ?? null) ?: ($p->images[0] ?? null)];
    }

    public static function incoming(Store $store, StoreCustomer $c, string $text, ?string $image = null, ?array $product = null): StoreMessage
    {
        $quiet = ! StoreMessage::where('store_customer_id', $c->id)->where('direction', 'in')->where('created_at', '>', now()->subMinutes(10))->exists();
        $m = StoreMessage::create(['user_id' => $store->user_id, 'store_id' => $store->id, 'store_customer_id' => $c->id, 'direction' => 'in',
            'text' => $text !== '' ? $text : null, 'image' => $image, 'product' => $product]);
        if ($quiet) {
            Notifier::send($store->user_id, 'chat', "Chat baru dari {$c->name} (Toko Online)", $text !== '' ? Str::limit($text, 120) : '[Gambar]', '/chat?channel=store');
        }

        return $m;
    }

    /** Inbox rows for channel "store": one conversation per buyer. */
    public static function inbox(\App\Models\User $user, ?string $source = null): array
    {
        $store = Store::where('user_id', $user->id)->first();
        if (! $store || ($source && (string) $source !== (string) $store->id)) {
            return [];
        }
        $rows = StoreMessage::where('store_id', $store->id)->orderByDesc('id')->limit(3000)->get()->groupBy('store_customer_id');
        $buyers = StoreCustomer::whereIn('id', $rows->keys())->get()->keyBy('id');

        return $rows->map(function ($msgs, $cid) use ($store, $buyers) {
            $last = $msgs->first();
            $b = $buyers[$cid] ?? null;

            return [
                'channel' => 'store', 'source_id' => $store->id, 'source_name' => $store->name,
                'id' => (string) $cid, 'to_id' => (string) $cid, 'name' => $b?->name ?? 'Pembeli', 'avatar' => null,
                'unread' => $msgs->where('direction', 'in')->where('read', false)->count(), 'pinned' => false,
                'last_text' => $last->text ? Str::limit($last->text, 120) : ($last->product ? '[Produk] '.$last->product['name'] : '[Gambar]'), 'last_from_me' => $last->direction === 'out', 'last_message_id' => (string) $last->id,
                'at' => $last->created_at?->toIso8601String(), 'phone' => $b?->phone,
            ];
        })->values()->all();
    }

    public static function message(StoreMessage $m, bool $buyerSide = false): array
    {
        return [
            'id' => (string) $m->id, 'from_me' => $buyerSide ? $m->direction === 'in' : $m->direction === 'out', 'type' => $m->image ? 'image' : 'text',
            'text' => (string) $m->text, 'image' => $m->image ? asset('storage/'.$m->image) : null,
            'product' => $m->product ? $m->product + ['url' => rtrim(config('app.frontend_url'), '/').'/toko/'.(self::$slugs[$m->store_id] ??= (string) Store::whereKey($m->store_id)->value('slug')).'/p/'.$m->product['slug']] : null, 'at' => $m->created_at?->toIso8601String(), 'read' => $m->read, 'author' => $buyerSide ? null : $m->author,
        ];
    }
}
