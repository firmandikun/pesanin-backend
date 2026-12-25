<?php

namespace App\Support\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Sales copy for a product (Shopee Video captions, feed texts) written by Claude through the Anthropic Messages API.
 * Server-side key (ANTHROPIC_API_KEY); the seller never sees it. Output is plain data the UI drops into its fields.
 */
class ClaudeCopywriter
{
    public static function configured(): bool
    {
        return (string) config('services.anthropic.key') !== '';
    }

    /**
     * @param  array{name: string, price?: int|null, original_price?: int|null, description?: string|null, shop_name?: string|null}  $product
     * @return array{title: string, hook: string, bullets: string[], cta: string, caption: string, badge: string}
     */
    public function forProduct(array $product, string $tone = 'santai'): array
    {
        if (! self::configured()) {
            throw new RuntimeException('Fitur teks AI belum diaktifkan (ANTHROPIC_API_KEY kosong).');
        }
        $facts = array_filter([
            'Nama produk: '.trim($product['name']),
            ! empty($product['price']) ? 'Harga jual: Rp'.number_format((int) $product['price'], 0, ',', '.') : null,
            ! empty($product['original_price']) ? 'Harga coret: Rp'.number_format((int) $product['original_price'], 0, ',', '.') : null,
            ! empty($product['shop_name']) ? 'Nama toko: '.$product['shop_name'] : null,
            ! empty($product['description']) ? "Deskripsi dari seller:\n".mb_substr(strip_tags((string) $product['description']), 0, 1500) : null,
        ]);

        $system = <<<'TXT'
Kamu copywriter jualan untuk seller Shopee Indonesia. Tulis dalam bahasa Indonesia yang natural.
Aturan:
- Hanya pakai fakta dari data produk. Jangan mengarang angka penjualan, rating, testimoni, sertifikasi (BPOM, halal, SNI) atau klaim kesehatan/medis yang tidak disebut seller.
- Hindari klaim berlebihan seperti "100%", "termurah", "terbaik se-Indonesia".
- Jangan sebut merek lain.
Balas HANYA dengan satu objek JSON tanpa teks lain, dengan kunci:
"title" (nama produk ringkas untuk gambar, maks 40 karakter),
"hook" (kalimat pembuka video yang menghentikan scroll, maks 40 karakter, boleh berupa pertanyaan masalah pembeli),
"bullets" (array 3 keunggulan, masing-masing maks 30 karakter),
"cta" (ajakan beli, maks 40 karakter),
"caption" (caption Shopee Video maks 150 karakter termasuk 2-3 hashtag),
"badge" (label pendek maks 16 karakter seperti "BEST SELLER" atau "PROMO", kosongkan jika tidak ada dasar).
TXT;

        $res = Http::withHeaders([
            'x-api-key' => (string) config('services.anthropic.key'),
            'anthropic-version' => '2023-06-01',
        ])->timeout(45)->retry(2, 800, throw: false)->post(rtrim((string) config('services.anthropic.base_url'), '/').'/v1/messages', [
            'model' => (string) config('services.anthropic.model'),
            'max_tokens' => 600,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => "Gaya bahasa: {$tone}.\n\n".implode("\n", $facts)]],
        ]);

        if (! $res->successful()) {
            $err = (string) ($res->json('error.message') ?? $res->status());
            throw new RuntimeException('Layanan AI sedang tidak bisa dipakai: '.mb_substr($err, 0, 200));
        }
        $text = collect($res->json('content') ?? [])->where('type', 'text')->pluck('text')->implode('');

        return $this->parse($text);
    }

    /** Pull the JSON object out of the reply and clamp every field to its limit. */
    public function parse(string $text): array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        $data = $start !== false && $end > $start ? json_decode(substr($text, $start, $end - $start + 1), true) : null;
        if (! is_array($data)) {
            throw new RuntimeException('Jawaban AI tidak bisa dibaca. Coba lagi.');
        }
        $s = fn ($v, int $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) (is_scalar($v) ? $v : '')) ?? ''), 0, $max);

        return [
            'title' => $s($data['title'] ?? '', 60),
            'hook' => $s($data['hook'] ?? '', 60),
            'bullets' => array_values(array_filter(array_map(fn ($b) => $s($b, 40), array_slice((array) ($data['bullets'] ?? []), 0, 4)))),
            'cta' => $s($data['cta'] ?? '', 60),
            'caption' => $s($data['caption'] ?? '', 150),
            'badge' => mb_strtoupper($s($data['badge'] ?? '', 20)),
        ];
    }
}
