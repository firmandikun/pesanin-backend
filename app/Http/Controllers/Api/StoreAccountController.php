<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Store;
use App\Models\StoreCustomer;
use App\Models\StoreMessage;
use App\Support\StoreBuyer;
use App\Support\StorePasswordReset;
use App\Support\WhatsApp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Buyer side of Toko Online accounts (/public/stores/{slug}/account/...): sign up, sign in, order history and chat.
 * Seller side (/chat/store/...): read and answer the chats from the Pesanin inbox.
 */
class StoreAccountController extends Controller
{
    private const PHONE = ['required', 'string', 'max:30', 'regex:/^(\+?62|0)8[0-9]{7,12}$/'];

    private const MESSAGES = ['phone.regex' => 'Nomor WhatsApp tidak valid (contoh: 081234567890).', 'password.min' => 'Kata sandi minimal 6 karakter.'];

    public function register(Request $request, string $slug)
    {
        $store = $this->store($slug);
        $this->cleanPhone($request);
        $data = $request->validate(['name' => 'required|string|max:120', 'phone' => self::PHONE, 'email' => 'nullable|email|max:150', 'password' => 'required|string|min:6|max:100'], self::MESSAGES);
        if (StoreCustomer::where('store_id', $store->id)->where('phone', WhatsApp::normalize($data['phone']))->exists()) {
            throw ValidationException::withMessages(['phone' => 'Nomor ini sudah terdaftar. Silakan masuk.']);
        }
        $c = StoreBuyer::register($store, $data);

        return response()->json(['token' => StoreBuyer::issue($c), 'buyer' => $this->profile($c)], 201);
    }

    public function login(Request $request, string $slug)
    {
        $store = $this->store($slug);
        $this->cleanPhone($request);
        $data = $request->validate(['phone' => self::PHONE, 'password' => 'required|string|max:100'], self::MESSAGES);
        $c = StoreCustomer::where('store_id', $store->id)->where('phone', WhatsApp::normalize($data['phone']))->first();
        if (! $c || ! Hash::check($data['password'], $c->password)) {
            throw ValidationException::withMessages(['phone' => 'Nomor atau kata sandi salah.']);
        }

        return ['token' => StoreBuyer::issue($c), 'buyer' => $this->profile($c)];
    }

    public function logout(Request $request, string $slug)
    {
        StoreBuyer::forget($request);

        return response()->noContent();
    }

    public function me(Request $request, string $slug)
    {
        [, $c] = $this->buyer($request, $slug);

        return ['buyer' => $this->profile($c), 'unread' => StoreMessage::where('store_customer_id', $c->id)->where('direction', 'out')->where('read', false)->count()];
    }

    public function update(Request $request, string $slug)
    {
        [, $c] = $this->buyer($request, $slug);
        $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'nullable|email|max:150', 'password' => 'nullable|string|min:6|max:100'], self::MESSAGES);
        $c->fill(array_filter($data, fn ($v, $k) => $k !== 'password' || filled($v), ARRAY_FILTER_USE_BOTH))->save();

        return ['buyer' => $this->profile($c)];
    }

    /** Orders placed while signed in to this account. */
    public function orders(Request $request, string $slug)
    {
        [, $c] = $this->buyer($request, $slug);

        return ['orders' => Order::where('store_customer_id', $c->id)->where('is_abandoned', false)->latest('id')->limit(50)->get()->map(fn (Order $o) => [
            'code' => $o->code, 'created_at' => $o->created_at?->toIso8601String(), 'status' => $o->status, 'payment_status' => $o->payment_status,
            'payment_method' => $o->payment_method, 'shipping_status' => $o->shipping_status, 'courier' => trim("{$o->courier} {$o->courier_service}") ?: null,
            'tracking_number' => $o->tracking_number, 'items' => $o->lines(), 'subtotal' => (int) $o->subtotal, 'shipping_cost' => (int) $o->shipping_cost,
            'discount' => (int) $o->discount, 'cod_fee' => (int) $o->cod_fee, 'total' => (int) $o->total,
            'payment_url' => $o->payment_status !== 'paid' && $o->status === 'pending' ? $o->payment_url : null,
        ])];
    }

    public function messages(Request $request, string $slug)
    {
        [, $c] = $this->buyer($request, $slug);
        $rows = StoreMessage::where('store_customer_id', $c->id)->orderByDesc('id')->limit(200)->get()->reverse()->values();
        StoreMessage::where('store_customer_id', $c->id)->where('direction', 'out')->where('read', false)->update(['read' => true]);

        return ['messages' => $rows->map(fn ($m) => StoreBuyer::message($m, true))];
    }

    public function send(Request $request, string $slug)
    {
        [$store, $c] = $this->buyer($request, $slug);
        $data = $request->validate(['text' => 'required|string|max:2000', 'product' => 'nullable|string|max:191', 'variant' => 'nullable|string|max:120']);
        $product = StoreBuyer::productSnapshot($store, $data['product'] ?? null, $data['variant'] ?? null);

        return response()->json(['message' => StoreBuyer::message(StoreBuyer::incoming($store, $c, trim($data['text']), null, $product), true)], 201);
    }

    /** Buyer sends a photo (product question, proof of transfer, damaged parcel…). */
    public function sendImage(Request $request, string $slug)
    {
        [$store, $c] = $this->buyer($request, $slug);
        $request->validate(['image' => 'required|image|max:5120', 'text' => 'nullable|string|max:2000']);
        $path = $request->file('image')->store("store-chat/{$store->id}", 'public');

        return response()->json(['message' => StoreBuyer::message(StoreBuyer::incoming($store, $c, trim((string) $request->input('text')), $path), true)], 201);
    }

    /* ── Lupa kata sandi ─────────────────────────────────────────────────────── */

    public function forgotOptions(Request $request, string $slug)
    {
        $store = $this->store($slug);
        $this->cleanPhone($request);
        $data = $request->validate(['phone' => self::PHONE], self::MESSAGES);

        return StorePasswordReset::options($store, $data['phone']);
    }

    public function forgot(Request $request, string $slug)
    {
        $store = $this->store($slug);
        $this->cleanPhone($request);
        $data = $request->validate(['phone' => self::PHONE, 'channel' => 'required|in:email,whatsapp'], self::MESSAGES);

        return StorePasswordReset::start($store, $data['phone'], $data['channel']);
    }

    public function forgotVerify(Request $request, string $slug)
    {
        $this->store($slug);
        $data = $request->validate(['secret' => 'required|string|size:40', 'code' => 'required|string|max:10']);
        StorePasswordReset::verify($data['secret'], $data['code']);

        return ['verified' => true];
    }

    /** WhatsApp path: the page asks until the buyer's message has arrived at the store's WhatsApp. */
    public function forgotStatus(Request $request, string $slug)
    {
        $this->store($slug);
        $data = $request->validate(['secret' => 'required|string|size:40']);

        return ['verified' => StorePasswordReset::verified($data['secret'])];
    }

    public function forgotReset(Request $request, string $slug)
    {
        $this->store($slug);
        $data = $request->validate(['secret' => 'required|string|size:40', 'password' => 'required|string|min:6|max:100'], self::MESSAGES);
        $c = StorePasswordReset::reset($data['secret'], $data['password']);

        return ['token' => StoreBuyer::issue($c), 'buyer' => $this->profile($c)];
    }

    /* ── Seller inbox ─────────────────────────────────────────────────────────── */

    public function inboxMessages(Request $request, string $store, string $customer)
    {
        $s = Store::where('user_id', $request->user()->id)->findOrFail($store);
        $c = StoreCustomer::where('store_id', $s->id)->findOrFail($customer);
        $rows = StoreMessage::where('store_customer_id', $c->id)->orderByDesc('id')->limit(300)->get()->reverse()->values();
        StoreMessage::where('store_customer_id', $c->id)->where('direction', 'in')->where('read', false)->update(['read' => true]);

        return ['messages' => $rows->map(fn ($m) => StoreBuyer::message($m)), 'buyer' => $this->profile($c) + [
            'orders' => Order::where('store_customer_id', $c->id)->where('is_abandoned', false)->count(),
        ]];
    }

    public function inboxSend(Request $request, string $store)
    {
        $s = Store::where('user_id', $request->user()->id)->findOrFail($store);
        $data = $request->validate(['to_id' => 'required', 'text' => 'required|string|max:2000']);
        $c = StoreCustomer::where('store_id', $s->id)->findOrFail($data['to_id']);
        $m = StoreMessage::create(['user_id' => $s->user_id, 'store_id' => $s->id, 'store_customer_id' => $c->id, 'direction' => 'out',
            'text' => trim($data['text']), 'author' => \App\Support\Member::actorName($request), 'read' => false]);

        return ['message' => StoreBuyer::message($m)];
    }

    /** "0812-3456-7890" and "0812 3456 7890" are typed often: keep digits and a leading +. */
    private function cleanPhone(Request $request): void
    {
        if (is_string($request->input('phone'))) {
            $request->merge(['phone' => preg_replace('/[^\d+]/', '', $request->input('phone'))]);
        }
    }

    /** Seller sends a photo to the buyer from the inbox. */
    public function inboxImage(Request $request, string $store)
    {
        $s = Store::where('user_id', $request->user()->id)->findOrFail($store);
        $data = $request->validate(['to_id' => 'required', 'file' => 'required|image|max:5120']);
        $c = StoreCustomer::where('store_id', $s->id)->findOrFail($data['to_id']);
        $m = StoreMessage::create(['user_id' => $s->user_id, 'store_id' => $s->id, 'store_customer_id' => $c->id, 'direction' => 'out',
            'text' => null, 'image' => $request->file('file')->store("store-chat/{$s->id}", 'public'), 'author' => \App\Support\Member::actorName($request)]);

        return ['message' => StoreBuyer::message($m)];
    }

    private function store(string $slug): Store
    {
        return Store::where('slug', $slug)->where('is_published', true)->firstOrFail();
    }

    /** @return array{0: Store, 1: StoreCustomer} */
    private function buyer(Request $request, string $slug): array
    {
        $store = $this->store($slug);
        $c = StoreBuyer::resolve($request, $store);
        abort_unless($c, 401, 'Silakan masuk ke akunmu dulu.');

        return [$store, $c];
    }

    private function profile(StoreCustomer $c): array
    {
        return ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'email' => $c->email, 'since' => $c->created_at?->toIso8601String()];
    }
}
