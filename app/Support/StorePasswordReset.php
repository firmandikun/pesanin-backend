<?php

namespace App\Support;

use App\Http\Controllers\Api\WhatsAppChatController;
use App\Models\Store;
use App\Models\StoreCustomer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Lupa kata sandi" for Toko Online buyers, two ways:
 *  - email: a 6-digit code goes to the account's email;
 *  - whatsapp: the buyer sends a code from their own WhatsApp to the store's WhatsApp Business number. The webhook
 *    sees it come from the registered number, which proves the number is theirs (free: no template needed).
 * The browser keeps a random secret; only its hash is stored. Codes expire after 15 minutes, 5 tries for email.
 */
class StorePasswordReset
{
    public const TTL_MIN = 15;

    public static function storeWhatsApp(Store $store): ?string
    {
        $i = WhatsAppChatController::integration($store->user);

        return $i ? ($i->settings['display_phone'] ?? null) : null;
    }

    /** Ways this buyer can recover the account. */
    public static function options(Store $store, string $phone): array
    {
        $c = StoreCustomer::where('store_id', $store->id)->where('phone', WhatsApp::normalize($phone))->first();

        return [
            'email' => $c?->email ? self::mask($c->email) : null,
            'whatsapp' => (bool) self::storeWhatsApp($store),
        ];
    }

    /** @return array{secret: string, channel: string, code?: string, wa_url?: string, email?: string} */
    public static function start(Store $store, string $phone, string $channel): array
    {
        $c = StoreCustomer::where('store_id', $store->id)->where('phone', WhatsApp::normalize($phone))->first();
        $secret = Str::random(40);
        $code = (string) random_int(100000, 999999);

        if ($channel === 'email') {
            if (! $c?->email) {
                throw ValidationException::withMessages(['phone' => 'Akun ini belum punya email. Pakai cara WhatsApp.']);
            }
            self::save($c, $secret, 'email', $code);
            try {
                Mail::raw("Halo {$c->name},\n\nKode untuk mengatur ulang kata sandi akunmu di {$store->name}:\n\n{$code}\n\nKode berlaku ".self::TTL_MIN." menit. Abaikan email ini kalau kamu tidak memintanya.\n\nSalam,\n{$store->name}",
                    fn ($m) => $m->to($c->email, $c->name)->from(config('mail.from.address'), $store->name)->subject("Kode atur ulang kata sandi – {$store->name}"));
            } catch (\Throwable $e) {
                Log::warning("Store reset email {$c->id}: {$e->getMessage()}");
                throw ValidationException::withMessages(['phone' => 'Email gagal dikirim. Coba lagi sebentar lagi atau pakai cara WhatsApp.']);
            }

            return ['secret' => $secret, 'channel' => 'email', 'email' => self::mask($c->email)];
        }

        $wa = self::storeWhatsApp($store);
        if (! $wa) {
            throw ValidationException::withMessages(['phone' => 'Toko ini belum menghubungkan WhatsApp. Hubungi penjual untuk bantuan.']);
        }
        // No account for this number: same answer (no hint whether it exists); it simply never verifies.
        if ($c) {
            self::save($c, $secret, 'whatsapp', $code);
        }

        return ['secret' => $secret, 'channel' => 'whatsapp', 'code' => $code,
            'wa_url' => WhatsApp::link($wa, "Kode atur ulang kata sandi {$store->name}: {$code}")];
    }

    /** WhatsApp webhook: a buyer sent the code from their registered number. */
    public static function whatsappReply(int $userId, string $waId, string $text): bool
    {
        if (! preg_match('/\b(\d{6})\b/', $text, $m)) {
            return false;
        }
        $store = Store::where('user_id', $userId)->first();
        $c = $store ? StoreCustomer::where('store_id', $store->id)->where('phone', WhatsApp::normalize($waId))->first() : null;
        if (! $c) {
            return false;
        }

        return (bool) DB::table('store_password_resets')->where('store_customer_id', $c->id)->where('channel', 'whatsapp')
            ->where('code', hash('sha256', $m[1]))->whereNull('verified_at')->whereNull('used_at')->where('expires_at', '>', now())
            ->update(['verified_at' => now(), 'updated_at' => now()]);
    }

    /** Email path: the buyer types the code. */
    public static function verify(string $secret, string $code): void
    {
        $r = self::find($secret);
        if (! $r || $r->channel !== 'email') {
            throw ValidationException::withMessages(['code' => 'Permintaan tidak ditemukan atau sudah kedaluwarsa. Minta kode baru.']);
        }
        if ($r->attempts >= 5) {
            throw ValidationException::withMessages(['code' => 'Terlalu banyak percobaan. Minta kode baru.']);
        }
        if (! hash_equals($r->code, hash('sha256', trim($code)))) {
            DB::table('store_password_resets')->where('id', $r->id)->increment('attempts');
            throw ValidationException::withMessages(['code' => 'Kode salah.']);
        }
        DB::table('store_password_resets')->where('id', $r->id)->update(['verified_at' => now(), 'updated_at' => now()]);
    }

    public static function verified(string $secret): bool
    {
        return (bool) self::find($secret)?->verified_at;
    }

    /** New password once verified; every other session of the account is signed out. Returns a fresh login token. */
    public static function reset(string $secret, string $password): StoreCustomer
    {
        $r = self::find($secret);
        if (! $r?->verified_at) {
            throw ValidationException::withMessages(['password' => 'Verifikasi belum selesai atau sudah kedaluwarsa.']);
        }
        $c = StoreCustomer::findOrFail($r->store_customer_id);
        $c->forceFill(['password' => $password])->save();
        DB::table('store_customer_tokens')->where('store_customer_id', $c->id)->delete();
        DB::table('store_password_resets')->where('store_customer_id', $c->id)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);

        return $c;
    }

    private static function save(StoreCustomer $c, string $secret, string $channel, string $code): void
    {
        DB::table('store_password_resets')->where('store_customer_id', $c->id)->whereNull('used_at')->update(['used_at' => now()]);
        DB::table('store_password_resets')->insert([
            'store_customer_id' => $c->id, 'request_key' => hash('sha256', $secret), 'channel' => $channel, 'code' => hash('sha256', $code),
            'expires_at' => now()->addMinutes(self::TTL_MIN), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private static function find(string $secret): ?object
    {
        return DB::table('store_password_resets')->where('request_key', hash('sha256', $secret))->whereNull('used_at')->where('expires_at', '>', now())->first();
    }

    private static function mask(string $email): string
    {
        [$u, $d] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($u, 0, 1).str_repeat('•', max(2, min(6, mb_strlen($u) - 1))).'@'.$d;
    }
}
