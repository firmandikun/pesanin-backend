<?php

namespace App\Support\Shopee;

use App\Models\MarketplaceShop;
use App\Models\User;
use App\Support\Ai\Gemini;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pekerjaan lama untuk halaman Tambah/Terbitkan produk Shopee (unduh+unggah foto, video, Deskripsi AI)
 * dijalankan di antrean "media", bukan di dalam request web. Worker PHP-FPM tidak tertahan menunggu
 * Shopee/Gemini, jadi halaman lain (notifikasi, sidebar, dashboard) tidak ikut antre.
 * Halaman memulai job lalu menanyakan statusnya tiap beberapa detik.
 */
class MediaJobs
{
    public const QUEUE = 'media';

    /** Job yang masih "running" selama ini dianggap mati bersama prosesnya. */
    public const STALE_SECONDS = 600;

    public static function start(User $user, string $kind, array $payload): array
    {
        $id = (string) Str::uuid();
        $state = ['id' => $id, 'kind' => $kind, 'status' => 'queued', 'user_id' => $user->id, 'started_at' => now()->toIso8601String()];
        Cache::put(self::key($id), $state, now()->addHours(2));
        $userId = $user->id;
        dispatch(function () use ($id, $kind, $payload, $userId) {
            \App\Support\Shopee\MediaJobs::run($id, $kind, $payload, $userId);
        })->onQueue(self::QUEUE);

        return self::public($state);
    }

    public static function status(User $user, string $id): ?array
    {
        $s = Cache::get(self::key($id));
        if (! $s || ($s['user_id'] ?? null) !== $user->id) {
            return null;
        }
        if (in_array($s['status'], ['queued', 'running'], true) && now()->diffInSeconds($s['started_at'], true) > self::STALE_SECONDS) {
            $s = ['status' => 'failed', 'error' => 'Proses terlalu lama dan dihentikan. Coba lagi.'] + $s;
        }

        return self::public($s);
    }

    /** Dijalankan oleh worker antrean. */
    public static function run(string $id, string $kind, array $payload, int $userId): void
    {
        @set_time_limit(540);
        $put = fn (array $patch) => Cache::put(self::key($id), array_merge(Cache::get(self::key($id), []), $patch), now()->addHours(2));
        $put(['status' => 'running']);
        try {
            $user = User::findOrFail($userId);
            $result = match ($kind) {
                'images' => self::images($payload['urls'] ?? [], fn ($done, $total) => $put(['progress' => [$done, $total]])),
                'video' => self::video($user, (string) $payload['url'], $payload['shop_id'] ?? null),
                'ai' => self::ai($user, $payload),
            };
            $put(['status' => 'done', 'result' => $result, 'finished_at' => now()->toIso8601String()]);
        } catch (Throwable $e) {
            $msg = $e instanceof ShopeeException ? 'Upload ke Shopee gagal: '.$e->getMessage() : ($kind === 'ai' ? Gemini::friendly($e->getMessage()) : $e->getMessage());
            $put(['status' => 'failed', 'error' => mb_substr($msg, 0, 400)]);
        }
    }

    /** Link foto → image_id Shopee (urutannya tetap). */
    private static function images(array $urls, callable $progress): array
    {
        $api = new ShopeeClient;
        $out = [];
        foreach (array_values($urls) as $i => $url) {
            $bytes = self::localFile($url);
            if ($bytes === null) {
                $res = Http::timeout(30)->retry(2, 500)->get($url);
                throw_unless($res->successful(), new \RuntimeException("Foto tidak bisa diambil: {$url}"));
                $bytes = $res->body();
            }
            $name = basename((string) parse_url($url, PHP_URL_PATH)) ?: 'image.jpg';
            $imgId = $api->uploadImage($bytes, $name);
            $out[] = ['id' => $imgId, 'name' => $name, 'url' => "https://cf.shopee.co.id/file/{$imgId}"];
            $progress($i + 1, count($urls));
        }

        return $out;
    }

    private static function video(User $user, string $url, ?int $shopId): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        throw_unless(str_starts_with($url, 'https://') && preg_match('/(^|\.)(susercontent\.com|shopee\.[a-z.]+|shopeemobile\.com|shopee\.tv)$/i', $host), new \RuntimeException('Sumber video tidak didukung.'));
        $shop = $user->marketplaceShops()->where('platform', 'shopee')->where('status', 'active')->where('is_demo', false)
            ->when($shopId, fn ($q, $id) => $q->whereKey($id))->first();
        throw_unless($shop instanceof MarketplaceShop, new \RuntimeException('Hubungkan toko Shopee aktif terlebih dahulu untuk upload video.'));
        $res = Http::timeout(120)->get($url);
        throw_unless($res->successful(), new \RuntimeException('Video sumber tidak bisa diambil.'));
        throw_if(strlen($res->body()) > 30 * 1024 * 1024, new \RuntimeException('Video sumber lebih dari 30 MB.'));

        return ['video_upload_id' => (new ShopeeClient)->uploadVideo($res->body(), 'video-produk.mp4', $shop), 'name' => 'video-produk.mp4', 'size' => strlen($res->body())];
    }

    private static function ai(User $user, array $d): array
    {
        $key = Gemini::key($user);
        throw_unless($key, new \RuntimeException('API Key Gemini belum terhubung. Atur di Pengaturan → Integrasi.'));
        $prompt = "Kamu copywriter marketplace Shopee Indonesia. Tulis deskripsi produk dalam Bahasa Indonesia yang jelas, jujur, dan mudah dibaca di HP.\n"
            ."Aturan: 400–1500 karakter, teks polos tanpa markdown/emoji berlebihan/HTML, tanpa link, tanpa nomor HP, tanpa menyebut toko/marketplace lain, jangan mengarang klaim (garansi, sertifikat, bahan) yang tidak ada di data. "
            ."Struktur: 1–2 kalimat pembuka manfaat, lalu daftar keunggulan dengan tanda '-', lalu Spesifikasi, Variasi (jika ada), Isi Paket, dan catatan singkat (warna bisa sedikit berbeda karena layar).\n"
            ."Nama produk: {$d['name']}\nKategori: ".($d['category'] ?? '-')."\nSpesifikasi: ".($d['specs'] ?? '-')."\nVariasi: ".($d['variants'] ?? '-')."\nDeskripsi lama (boleh ditulis ulang, ambil faktanya saja):\n".mb_substr($d['description'] ?? '', 0, 3000)
            ."\n\nBalas JSON: {\"description\": \"...\"}";
        $out = Gemini::json($key, $prompt, ['description'], 0.6);

        return ['description' => mb_substr(trim((string) $out['description']), 0, 3000)];
    }

    /** File milik Pesanin sendiri (/storage/...) dibaca dari disk, bukan lewat HTTP ke server sendiri. */
    private static function localFile(string $url): ?string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $host = parse_url($url, PHP_URL_HOST);
        if (! str_starts_with($path, '/storage/') || str_contains($path, '..') || ! in_array($host, [parse_url(config('app.url'), PHP_URL_HOST), 'localhost', '127.0.0.1'], true)) {
            return null;
        }
        $rel = rawurldecode(substr($path, strlen('/storage/')));

        return Storage::disk('public')->exists($rel) ? Storage::disk('public')->get($rel) : null;
    }

    private static function key(string $id): string
    {
        return "media_job:{$id}";
    }

    private static function public(array $s): array
    {
        return collect($s)->only(['id', 'kind', 'status', 'progress', 'result', 'error'])->all();
    }
}
