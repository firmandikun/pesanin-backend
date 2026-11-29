<?php

namespace App\Support;

use App\Models\CompanySite;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Web Company templates: company-profile websites for different kinds of business, built from the same blocks the
 * seller edits in the builder. Blocks with a `nav` label show up in the site's menu and scroll to that block.
 *
 * Sample claims (testimonials) start hidden; numbers, team and client blocks carry obvious placeholders the seller
 * replaces, so a published site never shows made-up reviews.
 */
class CompanyTemplates
{
    public const SECTION_TYPES = ['hero', 'about', 'vision', 'services', 'stats', 'gallery', 'clients', 'team', 'process', 'testimonials',
        'certificates', 'cta', 'faq', 'contact', 'image_text', 'text', 'video'];

    /** Design styles: each changes the header, banner, section headings, cards, buttons, numbers band and footer. */
    public const STYLES = ['modern', 'klasik', 'minimal', 'bold', 'elegan'];

    public const FONTS = ['Inter', 'Poppins', 'Plus Jakarta Sans', 'DM Sans', 'Manrope', 'Montserrat', 'Outfit', 'Playfair Display', 'Lora', 'Nunito', 'Merriweather', 'Cormorant Garamond', 'Space Grotesk', 'Archivo'];

    public static function photo(?string $name): ?string
    {
        return $name ? asset("company-templates/{$name}.jpg") : null;
    }

    /** @return array<string, array{name: string, description: string, theme: array, sections: array}> */
    public static function all(): array
    {
        $p = fn (string $n) => self::photo($n);

        return [
            'ekspor' => [
                'name' => 'Ekspor & Manufaktur',
                'description' => 'Untuk eksportir, pabrik, dan supplier B2B: kapasitas produksi, negara tujuan, sertifikasi.',
                'theme' => self::theme('#0b3d91', '#f59f00', '#ffffff', '#f4f7fb', '#0f1e36', 'Inter', 'Montserrat', 'md'),
                'sections' => [
                    ['type' => 'hero', 'layout' => 'full', 'image' => $p('export-2'), 'subtitle' => 'Produsen & Eksportir Indonesia',
                        'title' => 'Mitra Produksi dan Ekspor yang Bisa Diandalkan', 'text' => 'Kami memproduksi dan mengirim produk berkualitas ke pembeli di berbagai negara, dengan dokumen ekspor lengkap dan kontrol mutu di setiap tahap.',
                        'button' => 'Minta Penawaran', 'button2' => 'Lihat Produk', 'link2' => '#layanan'],
                    ['type' => 'stats', 'items' => self::items([['title' => '10+', 'text' => 'Tahun pengalaman'], ['title' => '15', 'text' => 'Negara tujuan'], ['title' => '500 ton', 'text' => 'Kapasitas per bulan'], ['title' => '100%', 'text' => 'Dokumen lengkap']])],
                    ['type' => 'about', 'nav' => 'Tentang', 'subtitle' => 'Tentang Kami', 'title' => 'Dari Indonesia untuk Pasar Dunia', 'image' => $p('factory-1'),
                        'text' => "Berdiri sejak 2014, kami fokus pada produksi dan ekspor dengan standar internasional. Fasilitas produksi kami dikelola tim berpengalaman dan diawasi dengan sistem mutu yang ketat.\n\nKami melayani pesanan private label (OEM) maupun produk dengan merek kami sendiri.",
                        'items' => self::items([['title' => 'Produksi sesuai spesifikasi pembeli'], ['title' => 'Kontrol mutu sebelum pengiriman'], ['title' => 'Pengiriman FOB / CIF']])],
                    ['type' => 'services', 'nav' => 'Layanan', 'subtitle' => 'Layanan', 'title' => 'Yang Kami Kerjakan', 'items' => self::items([
                        ['icon' => 'factory', 'title' => 'Produksi OEM', 'text' => 'Produksi dengan merek pembeli, dari formulasi sampai kemasan.'],
                        ['icon' => 'globe', 'title' => 'Ekspor', 'text' => 'Pengurusan dokumen ekspor, karantina, dan sertifikat asal barang.'],
                        ['icon' => 'shield', 'title' => 'Kontrol Mutu', 'text' => 'Pemeriksaan bahan baku dan produk jadi di setiap batch.'],
                        ['icon' => 'truck', 'title' => 'Logistik', 'text' => 'Pengaturan kontainer dan jadwal kapal sampai pelabuhan tujuan.'],
                    ])],
                    ['type' => 'gallery', 'nav' => 'Fasilitas', 'subtitle' => 'Fasilitas', 'title' => 'Fasilitas Produksi', 'items' => self::items([
                        ['image' => $p('factory-1'), 'title' => 'Lini produksi'], ['image' => $p('factory-3'), 'title' => 'Otomasi & pengemasan'], ['image' => $p('factory-2'), 'title' => 'Gudang'], ['image' => $p('export-2'), 'title' => 'Pemuatan kontainer'],
                    ])],
                    ['type' => 'certificates', 'title' => 'Sertifikasi & Legalitas', 'items' => self::items([['title' => 'NIB', 'text' => 'Nomor Induk Berusaha'], ['title' => 'Halal', 'text' => 'Sertifikat halal'], ['title' => 'ISO 9001', 'text' => 'Sistem manajemen mutu'], ['title' => 'HACCP', 'text' => 'Keamanan pangan']])],
                    ['type' => 'process', 'title' => 'Alur Kerja Sama', 'items' => self::items([['title' => 'Permintaan penawaran', 'text' => 'Kirim spesifikasi, jumlah, dan negara tujuan.'], ['title' => 'Sampel & negosiasi', 'text' => 'Kami kirim sampel dan penawaran harga.'], ['title' => 'Produksi', 'text' => 'Produksi dimulai setelah kontrak dan DP.'], ['title' => 'Pengiriman', 'text' => 'Barang dikapalkan dengan dokumen lengkap.']])],
                    self::clients(),
                    self::testimonials(),
                    ['type' => 'cta', 'title' => 'Siap Bekerja Sama?', 'text' => 'Ceritakan kebutuhan Anda, tim kami membalas dalam 1×24 jam kerja.', 'button' => 'Hubungi via WhatsApp'],
                    ['type' => 'contact', 'nav' => 'Kontak', 'subtitle' => 'Kontak', 'title' => 'Hubungi Kami'],
                ],
            ],
            'jasa' => [
                'name' => 'Konsultan & Jasa',
                'description' => 'Untuk konsultan, agensi, jasa profesional: layanan, alur kerja, tim, dan klien.',
                'theme' => self::theme('#111827', '#0f766e', '#ffffff', '#f6f6f4', '#111827', 'Manrope', 'Space Grotesk', 'none', 'minimal'),
                'sections' => [
                    ['type' => 'hero', 'layout' => 'split', 'image' => $p('consult-2'), 'subtitle' => 'Konsultan Bisnis',
                        'title' => 'Bantu Bisnis Anda Tumbuh dengan Strategi yang Tepat', 'text' => 'Pendampingan strategi, keuangan, dan operasional untuk UMKM sampai perusahaan menengah.',
                        'button' => 'Konsultasi Gratis', 'button2' => 'Lihat Layanan', 'link2' => '#layanan'],
                    ['type' => 'clients', 'title' => 'Dipercaya oleh', 'items' => self::items(array_fill(0, 5, ['name' => 'Logo klien']))],
                    ['type' => 'services', 'nav' => 'Layanan', 'subtitle' => 'Layanan', 'title' => 'Solusi untuk Setiap Tahap Bisnis', 'items' => self::items([
                        ['icon' => 'chart', 'title' => 'Strategi Bisnis', 'text' => 'Riset pasar, model bisnis, dan rencana pertumbuhan.'],
                        ['icon' => 'wallet', 'title' => 'Keuangan & Pajak', 'text' => 'Laporan keuangan, perencanaan pajak, dan arus kas.'],
                        ['icon' => 'users', 'title' => 'SDM & Organisasi', 'text' => 'Struktur organisasi, SOP, dan pelatihan tim.'],
                        ['icon' => 'megaphone', 'title' => 'Pemasaran Digital', 'text' => 'Strategi konten, iklan, dan penjualan online.'],
                        ['icon' => 'file', 'title' => 'Legalitas Usaha', 'text' => 'Pendirian PT/CV, NIB, dan perizinan.'],
                        ['icon' => 'target', 'title' => 'Pendampingan', 'text' => 'Mentoring rutin sampai target tercapai.'],
                    ])],
                    ['type' => 'image_text', 'nav' => 'Tentang', 'title' => 'Kenapa Bekerja dengan Kami', 'image' => $p('consult-1'),
                        'text' => "Kami bukan hanya memberi saran, tapi ikut mengawal pelaksanaannya. Setiap klien mendapat konsultan khusus dan laporan kemajuan setiap bulan.\n\nPendekatan kami praktis, terukur, dan disesuaikan dengan kondisi bisnis Anda.", 'button' => 'Jadwalkan Pertemuan'],
                    ['type' => 'process', 'title' => 'Cara Kami Bekerja', 'items' => self::items([['title' => 'Diagnosis', 'text' => 'Kami pelajari kondisi dan tantangan bisnis Anda.'], ['title' => 'Rencana', 'text' => 'Rencana kerja dengan target yang jelas.'], ['title' => 'Eksekusi', 'text' => 'Kami dampingi pelaksanaannya bersama tim Anda.'], ['title' => 'Evaluasi', 'text' => 'Laporan hasil dan penyesuaian rutin.']])],
                    ['type' => 'stats', 'items' => self::items([['title' => '120+', 'text' => 'Klien didampingi'], ['title' => '8', 'text' => 'Tahun berdiri'], ['title' => '25', 'text' => 'Konsultan'], ['title' => '9/10', 'text' => 'Klien memperpanjang']])],
                    self::team(),
                    self::testimonials(),
                    self::faq([['Berapa biaya konsultasi?', 'Konsultasi awal gratis. Biaya pendampingan disesuaikan dengan ruang lingkup pekerjaan.'], ['Apakah bisa online?', 'Bisa, kami melayani pertemuan tatap muka maupun online.'], ['Berapa lama pendampingan?', 'Umumnya 3–12 bulan, tergantung target yang ingin dicapai.']]),
                    ['type' => 'cta', 'title' => 'Mulai dengan Konsultasi Gratis 30 Menit', 'button' => 'Hubungi Kami'],
                    ['type' => 'contact', 'nav' => 'Kontak', 'title' => 'Kontak'],
                ],
            ],
            'konstruksi' => [
                'name' => 'Konstruksi & Properti',
                'description' => 'Untuk kontraktor, developer, arsitek: proyek, layanan, legalitas, dan portofolio.',
                'theme' => self::theme('#f59f00', '#f59f00', '#ffffff', '#f4f4f2', '#111111', 'Archivo', 'Archivo', 'none', 'bold'),
                'sections' => [
                    ['type' => 'hero', 'layout' => 'full', 'image' => $p('build-2'), 'subtitle' => 'Kontraktor Umum',
                        'title' => 'Membangun dengan Tepat Waktu, Tepat Mutu', 'text' => 'Gedung komersial, gudang, rumah tinggal, dan renovasi. Dikerjakan tim bersertifikat dengan laporan progres setiap minggu.',
                        'button' => 'Minta Penawaran', 'button2' => 'Lihat Proyek', 'link2' => '#proyek'],
                    ['type' => 'stats', 'items' => self::items([['title' => '80+', 'text' => 'Proyek selesai'], ['title' => '12', 'text' => 'Tahun berpengalaman'], ['title' => '150', 'text' => 'Tenaga ahli & tukang'], ['title' => '0', 'text' => 'Kecelakaan kerja fatal']])],
                    ['type' => 'services', 'nav' => 'Layanan', 'subtitle' => 'Layanan', 'title' => 'Layanan Kami', 'items' => self::items([
                        ['icon' => 'building', 'title' => 'Bangunan Komersial', 'text' => 'Ruko, kantor, dan gedung serbaguna.'], ['icon' => 'factory', 'title' => 'Gudang & Pabrik', 'text' => 'Struktur baja dan bangunan industri.'],
                        ['icon' => 'home', 'title' => 'Rumah Tinggal', 'text' => 'Bangun baru dan renovasi rumah.'], ['icon' => 'ruler', 'title' => 'Desain & RAB', 'text' => 'Gambar kerja dan rencana anggaran biaya.'],
                    ])],
                    ['type' => 'gallery', 'nav' => 'Proyek', 'subtitle' => 'Portofolio', 'title' => 'Proyek Terbaru', 'items' => self::items([
                        ['image' => $p('build-1'), 'title' => 'Pembangunan gedung', 'text' => 'Tahap pondasi'], ['image' => $p('build-3'), 'title' => 'Pekerjaan struktur', 'text' => 'Tower crane'],
                        ['image' => $p('factory-2'), 'title' => 'Gudang industri', 'text' => 'Lantai beton & rangka baja'], ['image' => $p('build-2'), 'title' => 'Kawasan komersial', 'text' => 'Dalam pengerjaan'],
                    ])],
                    ['type' => 'image_text', 'nav' => 'Tentang', 'title' => 'Tentang Perusahaan', 'image' => $p('build-1'), 'reverse' => true,
                        'text' => "Kami adalah kontraktor umum yang berpengalaman menangani proyek swasta dan pemerintah. Setiap proyek dipimpin manajer proyek bersertifikat dengan pengawasan K3 yang ketat."],
                    ['type' => 'certificates', 'title' => 'Legalitas', 'items' => self::items([['title' => 'SBU', 'text' => 'Sertifikat Badan Usaha'], ['title' => 'NIB', 'text' => 'Nomor Induk Berusaha'], ['title' => 'SKK', 'text' => 'Tenaga ahli bersertifikat'], ['title' => 'K3', 'text' => 'Sistem keselamatan kerja']])],
                    self::clients(),
                    self::testimonials(),
                    ['type' => 'cta', 'title' => 'Punya Rencana Pembangunan?', 'text' => 'Konsultasikan gratis, kami bantu hitung RAB-nya.', 'button' => 'Konsultasi Gratis'],
                    ['type' => 'contact', 'nav' => 'Kontak', 'title' => 'Kantor Kami'],
                ],
            ],
            'resto' => [
                'name' => 'Restoran & Kafe',
                'description' => 'Untuk restoran, kafe, katering: menu andalan, suasana, jam buka, dan reservasi.',
                'theme' => self::theme('#7c2d12', '#c8a165', '#fbf7f1', '#f3ebe0', '#2a1a10', 'Lora', 'Cormorant Garamond', 'full', 'elegan'),
                'sections' => [
                    ['type' => 'hero', 'layout' => 'full', 'image' => $p('resto-1'), 'subtitle' => 'Restoran Keluarga',
                        'title' => 'Masakan Rumahan dengan Rasa yang Selalu Dirindukan', 'text' => 'Bahan segar setiap hari, dimasak dengan resep keluarga. Makan di tempat, pesan antar, atau katering acara.',
                        'button' => 'Reservasi Meja', 'button2' => 'Lihat Menu', 'link2' => '#menu'],
                    ['type' => 'services', 'nav' => 'Menu', 'subtitle' => 'Menu Andalan', 'title' => 'Favorit Pelanggan', 'items' => self::items([
                        ['image' => asset('store-templates/food-1.jpg'), 'title' => 'Paket Ayam & Ikan Bakar', 'text' => 'Dengan nasi, sambal, dan lalapan.'],
                        ['image' => asset('store-templates/food-2.jpg'), 'title' => 'Nasi Goreng Spesial', 'text' => 'Telur, ayam suwir, dan kerupuk.'],
                        ['image' => $p('resto-3'), 'title' => 'Katering Acara', 'text' => 'Prasmanan dan nasi kotak untuk acara.'],
                    ])],
                    ['type' => 'about', 'nav' => 'Tentang', 'subtitle' => 'Cerita Kami', 'title' => 'Berawal dari Dapur Keluarga', 'image' => $p('resto-3'),
                        'text' => 'Kami mulai dari warung kecil dengan resep turun-temurun. Sekarang kami melayani makan di tempat, pesan antar, dan katering, dengan rasa yang tetap sama.'],
                    ['type' => 'gallery', 'title' => 'Suasana', 'items' => self::items([['image' => $p('resto-1')], ['image' => $p('resto-3')], ['image' => asset('store-templates/food-1.jpg')], ['image' => asset('store-templates/food-2.jpg')]])],
                    self::testimonials(),
                    ['type' => 'cta', 'title' => 'Pesan Tempat untuk Acara Anda', 'text' => 'Ulang tahun, arisan, rapat kantor: kami siapkan tempat dan menunya.', 'button' => 'Reservasi via WhatsApp'],
                    ['type' => 'contact', 'nav' => 'Lokasi', 'title' => 'Lokasi & Jam Buka'],
                ],
            ],
            'klinik' => [
                'name' => 'Klinik & Kesehatan',
                'description' => 'Untuk klinik, praktik dokter, apotek: layanan, dokter, jadwal praktik, dan alur berobat.',
                'theme' => self::theme('#0369a1', '#14b8a6', '#ffffff', '#f0f7fb', '#0c2233', 'DM Sans', 'DM Sans', 'lg'),
                'sections' => [
                    ['type' => 'hero', 'layout' => 'split', 'image' => $p('clinic-1'), 'subtitle' => 'Klinik Pratama',
                        'title' => 'Layanan Kesehatan Keluarga yang Ramah dan Terpercaya', 'text' => 'Dokter umum, gigi, dan laboratorium dalam satu tempat. Daftar lebih dulu lewat WhatsApp tanpa antre lama.',
                        'button' => 'Daftar Berobat', 'button2' => 'Jadwal Dokter', 'link2' => '#dokter'],
                    ['type' => 'services', 'nav' => 'Layanan', 'subtitle' => 'Layanan', 'title' => 'Layanan Kami', 'items' => self::items([
                        ['icon' => 'stethoscope', 'title' => 'Dokter Umum', 'text' => 'Pemeriksaan dan pengobatan umum.'], ['icon' => 'smile', 'title' => 'Dokter Gigi', 'text' => 'Tambal, cabut, scaling, dan kontrol.'],
                        ['icon' => 'flask', 'title' => 'Laboratorium', 'text' => 'Cek darah, gula, kolesterol, dan lainnya.'], ['icon' => 'syringe', 'title' => 'Vaksinasi', 'text' => 'Vaksin anak dan dewasa.'],
                    ])],
                    ['type' => 'process', 'title' => 'Alur Berobat', 'items' => self::items([['title' => 'Daftar', 'text' => 'Lewat WhatsApp atau datang langsung.'], ['title' => 'Pemeriksaan', 'text' => 'Diperiksa dokter sesuai jadwal.'], ['title' => 'Obat & Tindakan', 'text' => 'Resep diambil di apotek klinik.'], ['title' => 'Kontrol', 'text' => 'Pengingat jadwal kontrol via WhatsApp.']])],
                    ['type' => 'team', 'nav' => 'Dokter', 'title' => 'Dokter Kami', 'items' => self::items([['name' => 'dr. Nama Dokter', 'title' => 'Dokter Umum · Senin–Jumat 08.00–14.00'], ['name' => 'drg. Nama Dokter', 'title' => 'Dokter Gigi · Senin–Sabtu 16.00–20.00'], ['name' => 'dr. Nama Dokter', 'title' => 'Dokter Umum · Sabtu–Minggu 08.00–14.00']])],
                    ['type' => 'image_text', 'nav' => 'Tentang', 'title' => 'Tentang Klinik', 'image' => $p('clinic-3'), 'text' => 'Klinik kami melayani pasien umum dan peserta asuransi. Ruang periksa bersih, peralatan terkalibrasi, dan tenaga kesehatan berizin.'],
                    self::faq([['Apakah menerima BPJS?', 'Ubah jawaban ini sesuai kerja sama klinik Anda.'], ['Perlu daftar dulu?', 'Disarankan daftar lewat WhatsApp agar tidak menunggu lama.'], ['Apakah ada layanan home care?', 'Ada, untuk area tertentu. Hubungi kami untuk jadwal.']]),
                    ['type' => 'contact', 'nav' => 'Kontak', 'title' => 'Lokasi & Jam Praktik'],
                ],
            ],
            'sekolah' => [
                'name' => 'Sekolah & Lembaga',
                'description' => 'Untuk sekolah, kursus, pesantren, lembaga pelatihan: program, visi-misi, fasilitas, pendaftaran.',
                'theme' => self::theme('#1e3a8a', '#b45309', '#ffffff', '#f6f4ee', '#1f2937', 'Lora', 'Merriweather', 'none', 'klasik'),
                'sections' => [
                    ['type' => 'hero', 'layout' => 'full', 'image' => $p('school-1'), 'subtitle' => 'Penerimaan Siswa Baru Dibuka',
                        'title' => 'Tempat Belajar yang Menyenangkan dan Berkarakter', 'text' => 'Kurikulum nasional dengan penguatan bahasa, teknologi, dan akhlak. Kelas kecil agar setiap anak terperhatikan.',
                        'button' => 'Daftar Sekarang', 'button2' => 'Lihat Program', 'link2' => '#program'],
                    ['type' => 'about', 'nav' => 'Profil', 'subtitle' => 'Profil', 'title' => 'Tentang Sekolah Kami', 'image' => $p('school-2'),
                        'text' => 'Kami berkomitmen mendidik siswa yang cerdas, mandiri, dan berakhlak baik, didukung guru berpengalaman dan lingkungan belajar yang aman.'],
                    ['type' => 'vision', 'title' => 'Visi & Misi', 'text' => 'Menjadi sekolah unggul yang melahirkan generasi berprestasi dan berkarakter.',
                        'items' => self::items([['text' => 'Pembelajaran aktif dan menyenangkan'], ['text' => 'Pembinaan karakter dan akhlak'], ['text' => 'Penguasaan bahasa dan teknologi'], ['text' => 'Kerja sama erat dengan orang tua']])],
                    ['type' => 'services', 'nav' => 'Program', 'subtitle' => 'Program', 'title' => 'Program Unggulan', 'items' => self::items([
                        ['icon' => 'book', 'title' => 'Kelas Reguler', 'text' => 'Kurikulum nasional dengan kelas maksimal 24 siswa.'], ['icon' => 'globe', 'title' => 'Bahasa Inggris', 'text' => 'Pembiasaan bahasa Inggris setiap hari.'],
                        ['icon' => 'cpu', 'title' => 'Coding & Robotik', 'text' => 'Ekstrakurikuler teknologi untuk semua jenjang.'], ['icon' => 'star', 'title' => 'Tahfidz', 'text' => 'Program hafalan dengan bimbingan guru.'],
                    ])],
                    ['type' => 'stats', 'items' => self::items([['title' => '600+', 'text' => 'Siswa aktif'], ['title' => '45', 'text' => 'Guru & staf'], ['title' => 'A', 'text' => 'Akreditasi'], ['title' => '20', 'text' => 'Ekstrakurikuler']])],
                    ['type' => 'gallery', 'nav' => 'Fasilitas', 'title' => 'Kegiatan & Fasilitas', 'items' => self::items([['image' => $p('school-1'), 'title' => 'Kegiatan kelas'], ['image' => $p('school-2'), 'title' => 'Ruang belajar'], ['image' => $p('school-3'), 'title' => 'Diskusi kelompok']])],
                    self::faq([['Kapan pendaftaran dibuka?', 'Ubah jawaban ini sesuai jadwal penerimaan siswa baru.'], ['Berapa biayanya?', 'Rincian biaya diberikan saat konsultasi atau kunjungan sekolah.'], ['Apakah ada beasiswa?', 'Tersedia beasiswa prestasi dan keringanan biaya untuk siswa yang memenuhi syarat.']]),
                    ['type' => 'cta', 'title' => 'Pendaftaran Siswa Baru Telah Dibuka', 'text' => 'Kuota terbatas. Jadwalkan kunjungan sekolah bersama keluarga.', 'button' => 'Daftar via WhatsApp'],
                    ['type' => 'contact', 'nav' => 'Kontak', 'title' => 'Hubungi Kami'],
                ],
            ],
            'kosong' => [
                'name' => 'Mulai dari Kosong',
                'description' => 'Hanya banner utama dan kontak. Susun sendiri blok-bloknya di builder.',
                'theme' => self::theme('#2563eb', '#f59e0b', '#ffffff', '#f8fafc', '#0f172a', 'Inter', 'Inter', 'md'),
                'sections' => [
                    ['type' => 'hero', 'layout' => 'center', 'title' => 'Nama Perusahaan Anda', 'text' => 'Satu kalimat tentang apa yang perusahaan Anda kerjakan.', 'button' => 'Hubungi Kami'],
                    ['type' => 'contact', 'nav' => 'Kontak', 'title' => 'Kontak'],
                ],
            ],
        ];
    }

    private static function theme(string $primary, string $accent, string $bg, string $soft, string $text, string $font, string $heading, string $radius, string $style = 'modern'): array
    {
        return ['primary' => $primary, 'accent' => $accent, 'background' => $bg, 'surface' => $soft, 'text' => $text, 'font' => $font, 'heading_font' => $heading, 'radius' => $radius, 'style' => $style];
    }

    private static function items(array $items): array
    {
        return array_values($items);
    }

    /** Hidden until the seller pastes real reviews. */
    private static function testimonials(): array
    {
        return ['type' => 'testimonials', 'title' => 'Apa Kata Klien', 'enabled' => false, 'items' => [
            ['name' => 'Nama klien', 'title' => 'Jabatan, Perusahaan', 'text' => 'Tempel ulasan asli dari klien Anda di sini.', 'rating' => 5],
            ['name' => 'Nama klien', 'title' => 'Jabatan, Perusahaan', 'text' => 'Ulasan asli lebih dipercaya daripada kata-kata promosi.', 'rating' => 5],
        ]];
    }

    private static function clients(): array
    {
        return ['type' => 'clients', 'title' => 'Klien & Mitra', 'items' => array_fill(0, 6, ['name' => 'Logo klien'])];
    }

    private static function team(): array
    {
        return ['type' => 'team', 'nav' => 'Tim', 'title' => 'Tim Kami', 'items' => [
            ['name' => 'Nama Lengkap', 'title' => 'Direktur'], ['name' => 'Nama Lengkap', 'title' => 'Konsultan Senior'], ['name' => 'Nama Lengkap', 'title' => 'Konsultan'], ['name' => 'Nama Lengkap', 'title' => 'Konsultan'],
        ]];
    }

    private static function faq(array $qa): array
    {
        return ['type' => 'faq', 'nav' => 'FAQ', 'title' => 'Pertanyaan Umum', 'items' => array_map(fn ($i) => ['q' => $i[0], 'a' => $i[1]], $qa)];
    }

    public static function make(User $user, string $template = 'kosong'): CompanySite
    {
        $t = self::all()[$template] ?? self::all()['kosong'];
        $base = Str::slug($user->store_slug ?: $user->store_name ?: $user->name) ?: 'perusahaan';
        $slug = $base;
        for ($i = 2; CompanySite::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }
        $site = new CompanySite([
            'slug' => $slug, 'name' => $user->store_name ?: $user->name, 'template' => array_key_exists($template, self::all()) ? $template : 'kosong',
            'theme' => $t['theme'], 'sections' => self::withIds($t['sections']),
            'settings' => ['tagline' => null, 'logo' => null, 'whatsapp' => $user->whatsapp, 'phone' => null, 'email' => $user->email, 'address' => null,
                'maps' => null, 'hours' => null, 'instagram' => null, 'facebook' => null, 'linkedin' => null, 'tiktok' => null, 'youtube' => null,
                'floating_whatsapp' => true, 'seo_description' => null],
        ]);
        $site->user_id = $user->id;
        $site->save();

        return $site;
    }

    public static function apply(CompanySite $site, string $template, bool $replaceSections = true): CompanySite
    {
        $t = self::all()[$template] ?? null;
        abort_unless($t, 422, 'Template tidak ditemukan.');
        $site->template = $template;
        $site->theme = $t['theme'];
        if ($replaceSections) {
            $site->sections = self::withIds($t['sections']);
        }

        return $site;
    }

    public static function withIds(array $sections): array
    {
        return array_values(array_map(fn ($s) => ['id' => $s['id'] ?? Str::lower(Str::random(8)), 'enabled' => $s['enabled'] ?? true] + $s, $sections));
    }
}
