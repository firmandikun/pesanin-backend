<?php

namespace App\Support;

use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Toko Online templates. Built from the same blocks the seller uses in the builder (the patterns buyers know from
 * the big marketplaces: banner slider, category icons, flash sale with countdown, dense product grid, vouchers),
 * so a template is only a starting point: every block can be edited, moved, hidden, or added.
 *
 * Sample testimonials and vouchers start hidden: a store must never show made-up reviews or codes that don't work.
 */
class StoreTemplates
{
    public const SECTION_TYPES = ['announcement', 'slider', 'hero', 'banners', 'categories', 'flash_sale', 'products', 'vouchers', 'usp',
        'image_text', 'text', 'video', 'testimonials', 'about', 'faq', 'contact'];

    /** Design styles: each changes the header, product cards, section headings, buttons and footer. */
    public const STYLES = ['marketplace', 'butik', 'modern', 'bold'];

    public const FONTS = ['Inter', 'Poppins', 'Plus Jakarta Sans', 'DM Sans', 'Manrope', 'Playfair Display', 'Lora', 'Nunito', 'Montserrat', 'Outfit'];

    /** @return array<string, array{name: string, description: string, theme: array, sections: array}> */
    public static function all(): array
    {
        return [
            'umum' => [
                'name' => 'Marketplace',
                'description' => 'Padat dan cepat seperti aplikasi belanja besar: slider promo, kategori ikon, flash sale, grid produk rapat.',
                'theme' => self::theme('#ee4d2d', '#ffb800', '#f5f5f5', '#ffffff', '#222222', 'Inter', 'Inter', 'md', 'flat', 5),
                'sections' => [
                    self::announcement('Gratis ongkir & bisa COD ke seluruh Indonesia'),
                    self::slider([['Promo Spesial Bulan Ini', 'Diskon sampai 50% untuk produk pilihan', '#ee4d2d', '#ff7337', 'shop-1'], ['Belanja Hemat, Bayar di Tempat', 'Pesan sekarang, bayar saat paket sampai', '#f53d2d', '#ff9a3c', 'shop-2'], ['Produk Original & Bergaransi', 'Langsung dari penjual, tanpa perantara', '#d0011b', '#ee4d2d', 'shop-3']]),
                    self::usp([['truck', 'Gratis Ongkir', 'S&K berlaku'], ['shield', 'Bisa COD', 'Bayar di tempat'], ['star', '100% Original', 'Garansi uang kembali'], ['chat', 'CS Responsif', 'Dibantu via WhatsApp']]),
                    ['type' => 'categories', 'title' => 'Kategori', 'style' => 'icons'],
                    ['type' => 'flash_sale', 'title' => 'Flash Sale', 'limit' => 10],
                    self::vouchers(),
                    ['type' => 'products', 'title' => 'Terlaris', 'source' => 'bestseller', 'limit' => 10, 'layout' => 'carousel'],
                    ['type' => 'products', 'title' => 'Rekomendasi Untukmu', 'source' => 'all', 'limit' => 30, 'show_sort' => true],
                    self::testimonials(),
                    self::faq(),
                ],
            ],
            'fashion' => [
                'name' => 'Modern Minimal',
                'description' => 'Hitam-putih, foto besar, tipografi tegas. Untuk fashion, hijab, tas, sepatu.',
                'theme' => self::theme('#111111', '#c8a165', '#ffffff', '#ffffff', '#111111', 'Manrope', 'Playfair Display', 'none', 'flat', 4, 'butik'),
                'sections' => [
                    self::announcement('Koleksi baru setiap Jumat · Tukar ukuran gratis 7 hari'),
                    ['type' => 'hero', 'title' => 'New Season Collection', 'subtitle' => 'Potongan bersih, bahan premium, nyaman dipakai seharian.', 'button' => 'Belanja Koleksi', 'layout' => 'full', 'image' => self::photo('fashion-1')],
                    ['type' => 'categories', 'title' => 'Belanja per Kategori', 'style' => 'tiles'],
                    ['type' => 'products', 'title' => 'New Arrivals', 'source' => 'newest', 'limit' => 8],
                    self::banners([['Best Seller', 'Paling banyak dicari minggu ini', '#111111', '#3a3a3a', 'shop-3'], ['Up to 40% Off', 'Harga spesial koleksi terpilih', '#c8a165', '#a8834a', 'shop-1']]),
                    ['type' => 'products', 'title' => 'Semua Produk', 'source' => 'all', 'limit' => 40, 'show_sort' => true],
                    ['type' => 'image_text', 'title' => 'Tentang Kami', 'text' => 'Kami membuat pakaian yang simpel, nyaman, dan tahan lama. Setiap produk dicek satu per satu sebelum dikirim.', 'button' => 'Lihat Produk', 'image' => self::photo('fashion-1')],
                    self::testimonials(),
                    self::faq([['Bagaimana kalau ukurannya tidak pas?', 'Tukar ukuran gratis maksimal 7 hari setelah barang diterima, selama label masih terpasang.'], ['Apakah bisa COD?', 'Bisa, bayar ke kurir saat paket sampai.'], ['Berapa lama pengiriman?', 'Pesanan sebelum jam 15.00 dikirim di hari yang sama, sampai 1–4 hari tergantung kota.']]),
                ],
            ],
            'kuliner' => [
                'name' => 'Kuliner Hangat',
                'description' => 'Warna menggugah selera dan menu yang mudah dipilih. Untuk makanan, camilan, frozen food.',
                'theme' => self::theme('#d9480f', '#fcc419', '#fff8f0', '#ffffff', '#2b1a10', 'Nunito', 'Poppins', 'lg', 'shadow', 4, 'modern'),
                'sections' => [
                    self::announcement('Order sebelum jam 14.00, dikirim hari ini juga'),
                    self::slider([['Enaknya Bikin Nagih', 'Tanpa pengawet, praktis disajikan kapan saja', '#d9480f', '#f76707', 'food-1'], ['Paket Hemat Keluarga', 'Lebih banyak, lebih hemat', '#e8590c', '#fab005', 'food-2']]),
                    self::usp([['leaf', 'Tanpa Pengawet', 'Bahan segar pilihan'], ['box', 'Kemasan Aman', 'Box + ice gel untuk frozen'], ['shield', 'Halal', 'Diproses higienis'], ['truck', 'Same Day', 'Untuk dalam kota']]),
                    ['type' => 'categories', 'title' => 'Pilih Menu', 'style' => 'chips'],
                    ['type' => 'flash_sale', 'title' => 'Promo Hari Ini', 'limit' => 8],
                    ['type' => 'products', 'title' => 'Menu Favorit', 'source' => 'all', 'limit' => 24, 'show_sort' => true],
                    self::testimonials(),
                    self::faq([['Tahan berapa lama?', 'Frozen food tahan 3 bulan di freezer, 2 hari di kulkas.'], ['Aman dikirim ke luar kota?', 'Aman, kami pakai box styrofoam dan ice gel.'], ['Bisa pesan untuk acara?', 'Bisa, hubungi kami lewat WhatsApp untuk jumlah besar.']]),
                    ['type' => 'contact', 'title' => 'Pesan Lewat WhatsApp'],
                ],
            ],
            'kecantikan' => [
                'name' => 'Beauty Elegan',
                'description' => 'Lembut, bersih, dan meyakinkan. Untuk skincare, kosmetik, perawatan diri.',
                'theme' => self::theme('#c2255c', '#f3d9e5', '#fff7fa', '#ffffff', '#3b1f2b', 'Plus Jakarta Sans', 'Lora', 'lg', 'border', 4, 'butik'),
                'sections' => [
                    self::announcement('100% original & terdaftar BPOM · Gratis sample setiap pembelian'),
                    ['type' => 'hero', 'title' => 'Kulit Sehat Bercahaya Setiap Hari', 'subtitle' => 'Diformulasikan untuk kulit tropis, aman untuk kulit sensitif.', 'button' => 'Temukan Produkmu', 'layout' => 'split', 'image' => self::photo('beauty-1')],
                    self::usp([['shield', 'BPOM & Halal', 'Terdaftar resmi'], ['leaf', 'Bahan Alami', 'Tanpa paraben'], ['chat', 'Konsultasi Gratis', 'Tanya jenis kulitmu']]),
                    ['type' => 'categories', 'title' => 'Sesuai Kebutuhan Kulit', 'style' => 'icons'],
                    ['type' => 'products', 'title' => 'Best Seller', 'source' => 'bestseller', 'limit' => 8, 'layout' => 'carousel'],
                    self::banners([['Paket Glowing', 'Rangkaian lengkap pagi & malam', '#c2255c', '#e64980', 'beauty-2'], ['Konsultasi Gratis', 'Chat beauty advisor kami', '#862e9c', '#be4bdb']]),
                    ['type' => 'products', 'title' => 'Semua Produk', 'source' => 'all', 'limit' => 24, 'show_sort' => true],
                    self::testimonials(),
                    self::faq([['Aman untuk ibu hamil?', 'Sebagian besar aman. Cek keterangan produk atau tanyakan ke CS kami.'], ['Kapan hasilnya terlihat?', 'Umumnya 2–4 minggu pemakaian rutin.'], ['Apakah produknya original?', 'Ya, 100% original. Garansi uang kembali jika tidak asli.']]),
                ],
            ],
            'herbal' => [
                'name' => 'Alami & Sehat',
                'description' => 'Hijau segar yang terpercaya. Untuk herbal, suplemen, dan produk kesehatan.',
                'theme' => self::theme('#2b8a3e', '#fab005', '#f4faf5', '#ffffff', '#14321d', 'Nunito', 'Montserrat', 'md', 'border', 4, 'modern'),
                'sections' => [
                    self::announcement('Bersertifikat BPOM & Halal · COD seluruh Indonesia'),
                    self::slider([['Sehat Alami dari Bahan Nusantara', 'Diolah modern, tanpa bahan kimia berbahaya', '#2b8a3e', '#40c057', 'herbal-2'], ['Bisa Bayar di Tempat', 'Kirim ke seluruh Indonesia', '#087f5b', '#20c997', 'herbal-1']]),
                    self::usp([['shield', 'BPOM & Halal', 'Izin edar resmi'], ['leaf', '100% Herbal', 'Bahan alami pilihan'], ['truck', 'COD', 'Bayar saat sampai']]),
                    ['type' => 'products', 'title' => 'Produk Unggulan', 'source' => 'bestseller', 'limit' => 8],
                    ['type' => 'image_text', 'title' => 'Kenapa Memilih Kami?', 'text' => 'Setiap produk diproduksi di fasilitas bersertifikat dan diuji laboratorium sebelum dipasarkan.', 'button' => 'Lihat Produk', 'image' => self::photo('herbal-2')],
                    ['type' => 'products', 'title' => 'Semua Produk', 'source' => 'all', 'limit' => 24, 'show_sort' => true],
                    self::testimonials(),
                    self::faq(),
                    ['type' => 'contact', 'title' => 'Konsultasi Gratis'],
                ],
            ],
            'gadget' => [
                'name' => 'Tech Store',
                'description' => 'Gelap, tegas, dan modern. Untuk gadget, aksesoris HP, elektronik.',
                'theme' => self::theme('#1c7ed6', '#22b8cf', '#f1f3f5', '#ffffff', '#101828', 'Outfit', 'Outfit', 'md', 'shadow', 5, 'bold'),
                'sections' => [
                    self::announcement('Garansi resmi · Packing bubble wrap + asuransi pengiriman'),
                    self::slider([['Gadget Original, Garansi Resmi', 'Harga bersaing, stok selalu update', '#0b1220', '#1c7ed6', 'tech-1'], ['Aksesoris Terlengkap', 'Charger, kabel, casing, earphone', '#101828', '#22b8cf', 'tech-3']]),
                    ['type' => 'categories', 'title' => 'Kategori', 'style' => 'icons'],
                    ['type' => 'flash_sale', 'title' => 'Flash Sale', 'limit' => 10],
                    self::vouchers(),
                    ['type' => 'products', 'title' => 'Produk Terbaru', 'source' => 'newest', 'limit' => 10, 'layout' => 'carousel'],
                    ['type' => 'products', 'title' => 'Semua Produk', 'source' => 'all', 'limit' => 30, 'show_sort' => true],
                    self::usp([['shield', 'Garansi Resmi', 'Klaim mudah'], ['box', 'Packing Aman', 'Bubble wrap + kardus'], ['truck', 'Asuransi', 'Rusak? Kami ganti']]),
                    self::faq([['Bagaimana klaim garansi?', 'Kirim foto/video kendala ke WhatsApp kami beserta nomor pesanan.'], ['Apakah barang baru?', 'Semua produk baru dan segel, bukan rekondisi.']]),
                ],
            ],
            'kosong' => [
                'name' => 'Mulai dari Kosong',
                'description' => 'Hanya header dan daftar produk. Susun sendiri blok-bloknya di builder.',
                'theme' => self::theme('#2563eb', '#f59e0b', '#f8fafc', '#ffffff', '#0f172a', 'Inter', 'Inter', 'md', 'border', 4),
                'sections' => [
                    ['type' => 'products', 'title' => 'Produk', 'source' => 'all', 'limit' => 40, 'show_sort' => true],
                ],
            ],
        ];
    }

    private static function theme(string $primary, string $accent, string $bg, string $surface, string $text, string $font, string $heading, string $radius, string $card, int $columns, string $style = 'marketplace'): array
    {
        return ['primary' => $primary, 'accent' => $accent, 'background' => $bg, 'surface' => $surface, 'text' => $text,
            'font' => $font, 'heading_font' => $heading, 'radius' => $radius, 'card' => $card, 'columns' => $columns, 'style' => $style];
    }

    private static function announcement(string $text): array
    {
        return ['type' => 'announcement', 'text' => $text];
    }

    private static function slider(array $slides): array
    {
        return ['type' => 'slider', 'items' => array_map(fn ($s) => array_filter(['title' => $s[0], 'subtitle' => $s[1], 'bg' => $s[2], 'bg2' => $s[3], 'button' => 'Belanja Sekarang', 'image' => self::photo($s[4] ?? null)]), $slides)];
    }

    private static function banners(array $items): array
    {
        return ['type' => 'banners', 'items' => array_map(fn ($s) => array_filter(['title' => $s[0], 'subtitle' => $s[1], 'bg' => $s[2], 'bg2' => $s[3], 'image' => self::photo($s[4] ?? null)]), $items)];
    }

    /** Stock banner photo shipped with Pesanin (public/store-templates, Unsplash License; see CREDITS.md there). */
    public static function photo(?string $name): ?string
    {
        return $name ? asset("store-templates/{$name}.jpg") : null;
    }

    private static function usp(array $items): array
    {
        return ['type' => 'usp', 'items' => array_map(fn ($i) => ['icon' => $i[0], 'title' => $i[1], 'text' => $i[2]], $items)];
    }

    /** Hidden until the seller puts in real codes (made in menu Kupon). */
    private static function vouchers(): array
    {
        return ['type' => 'vouchers', 'title' => 'Voucher Toko', 'enabled' => false, 'items' => [
            ['code' => 'HEMAT10', 'title' => 'Diskon 10%', 'text' => 'Min. belanja Rp100rb'],
            ['code' => 'ONGKIR', 'title' => 'Gratis Ongkir', 'text' => 'Potongan ongkir s.d. Rp20rb'],
        ]];
    }

    /** Hidden until the seller replaces the sample with real buyer reviews. */
    private static function testimonials(): array
    {
        return ['type' => 'testimonials', 'title' => 'Kata Pembeli', 'enabled' => false, 'items' => [
            ['name' => 'Nama pembeli', 'text' => 'Tulis ulasan asli dari pembelimu di sini.', 'rating' => 5],
            ['name' => 'Nama pembeli', 'text' => 'Tempel testimoni dari chat WhatsApp atau review marketplace.', 'rating' => 5],
            ['name' => 'Nama pembeli', 'text' => 'Ulasan asli lebih dipercaya daripada kata-kata promosi.', 'rating' => 5],
        ]];
    }

    private static function faq(?array $items = null): array
    {
        $items ??= [
            ['Apakah bisa bayar di tempat (COD)?', 'Bisa. Pilih COD saat checkout dan bayar ke kurir saat paket sampai.'],
            ['Berapa lama pengiriman?', 'Pesanan diproses di hari yang sama, sampai 1–5 hari kerja tergantung lokasi.'],
            ['Bagaimana cara melacak pesanan?', 'Nomor resi dikirim lewat WhatsApp setelah paket diserahkan ke kurir.'],
        ];

        return ['type' => 'faq', 'title' => 'Pertanyaan Umum', 'items' => array_map(fn ($i) => ['q' => $i[0], 'a' => $i[1]], $items)];
    }

    /** A brand-new store for the seller, from the chosen template (default: Marketplace). */
    public static function make(User $user, string $template = 'umum'): Store
    {
        $t = self::all()[$template] ?? self::all()['umum'];
        $base = Str::slug($user->store_slug ?: $user->store_name ?: $user->name) ?: 'toko';
        $slug = $base;
        for ($i = 2; Store::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        $store = new Store([
            'slug' => $slug, 'name' => $user->store_name ?: $user->name, 'template' => array_key_exists($template, self::all()) ? $template : 'umum',
            'theme' => $t['theme'], 'sections' => self::withIds($t['sections']),
            'settings' => ['tagline' => null, 'logo' => null, 'whatsapp' => $user->whatsapp, 'instagram' => null, 'tiktok' => null, 'facebook' => null,
                'address' => null, 'product_ids' => null, 'payment_methods' => ['cod', 'bank_transfer', 'epayment'], 'floating_whatsapp' => true],
        ]);
        $store->user_id = $user->id;
        $store->save();

        return $store;
    }

    /** Switch template: new look and starting blocks, keeping the store's name, contacts and products. */
    public static function apply(Store $store, string $template, bool $replaceSections = true): Store
    {
        $t = self::all()[$template] ?? null;
        abort_unless($t, 422, 'Template tidak ditemukan.');
        $store->template = $template;
        $store->theme = $t['theme'];
        if ($replaceSections) {
            $store->sections = self::withIds($t['sections']);
        }

        return $store;
    }

    public static function withIds(array $sections): array
    {
        return array_values(array_map(fn ($s) => ['id' => $s['id'] ?? Str::lower(Str::random(8)), 'enabled' => $s['enabled'] ?? true] + $s, $sections));
    }
}
