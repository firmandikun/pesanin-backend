# Pesanin untuk ribuan seller

Catatan teknis: apa yang membatasi Pesanin saat jumlah toko Shopee bertambah, apa yang sudah disiapkan di kode, dan apa yang perlu dilakukan di server. Ditulis 5 Des 2026, setelah antrean update Shopee macet berjam-jam (36 ribu event tertahan karena kunci scheduler tidak lepas).

## Alur update Shopee (ringkas)

```
Shopee Live Push ─► pesanin-shopee-push (Go) ─┐
Worker Go: cek tiap 30 dtk + sinkron per jam ─┼─► tabel marketplace_events ─► shopee:push-work ×N (PHP) ─► orders
                                               │                              (+ shopee:push-process tiap 5 dtk, cadangan)
Tombol "Sinkronkan pesanan" ─► job SyncShopeeShopOrders (queue shopee-sync, pesanin-queue@N) ─► orders (langsung)
```

Semua update otomatis masuk ke satu antrean. Kalau antrean berhenti, tidak ada yang ter-update, jadi antrean ini yang paling penting dijaga.

## 1. Antrean update: jalankan beberapa worker (sudah di kode)

- `php artisan shopee:push-work` hidup terus, memproses antrean, dan keluar sendiri tiap 1 jam atau saat memori 256 MB, lalu dinyalakan ulang systemd dengan kode terbaru.
- Aman dijalankan paralel:
  - Setiap event diklaim secara atomik, jadi tidak ada yang diproses dua kali.
  - `upsertOrder()` mengabaikan data pesanan yang lebih lama (`update_time` Shopee) dari yang sudah diterapkan, jadi status tidak mundur.
  - Snapshot basi dilewati sekali per menit (`supersedeThrottled`).
- Satu worker sekitar 8 event/detik. Patokan awal:

| Toko aktif | Worker `pesanin-push-worker@` |
|---|---|
| < 100 | 2 |
| 100–1.000 | 4 |
| 1.000–5.000 | 8 (pantau CPU & MySQL) |

- Pasang:
  ```bash
  sudo cp /var/www/pesanin/backend/deploy/systemd/pesanin-push-worker@.service /etc/systemd/system/
  sudo systemctl daemon-reload && sudo systemctl enable --now pesanin-push-worker@{1..4}
  ```
- Pantau: `shopee:queue-check` (tiap 5 menit) mengirim notifikasi ke admin kalau event tertua menunggu > 5 menit. Halaman Pesanan Shopee menampilkan "Data Shopee diperbarui … lalu".

## 2. Tombol "Sinkronkan pesanan": di latar belakang (sudah di kode)

- Klik tombol hanya mengantrekan job per toko (`SyncShopeeShopOrders`, queue `shopee-sync`), lalu halaman memantau `GET /api/marketplace/shops/sync-status`. Request web selesai dalam milidetik, jadi PHP-FPM tidak habis walaupun ratusan seller mengklik bersamaan.
- Satu toko hanya punya satu job sekaligus. Klik berulang tidak menambah antrean.
- **Wajib ada worker antrean**, kalau tidak, tombol akan melaporkan "Antrean sinkron tidak berjalan" setelah 3 menit:
  ```bash
  sudo cp /var/www/pesanin/backend/deploy/systemd/pesanin-queue@.service /etc/systemd/system/
  sudo systemctl daemon-reload && sudo systemctl enable --now pesanin-queue@{1..3}
  ```
  Jumlah instance = jumlah toko yang disinkron bersamaan. Mulai 3, naikkan kalau antrean `shopee-sync` sering menunggu.
- Setelah deploy: `sudo systemctl restart 'pesanin-queue@*' 'pesanin-push-worker@*'`.

## 3. Job per toko (produk, iklan, statistik): cukup atur paralelnya

Worker Go menjalankan `php artisan marketplace:sync-shop {id} --what=...` per toko, hanya beberapa kali sehari (produk 1×, statistik 2×, iklan tiap 3 jam). Menyalakan PHP hanya sepersekian detik per toko, sedangkan yang lama adalah menunggu API Shopee. Jadi yang perlu diatur adalah `JOBS_CONCURRENCY` di `services/shopee-worker.env`:

- Perkiraan: `waktu satu putaran ≈ jumlah toko × detik per toko ÷ JOBS_CONCURRENCY`. Iklan harus selesai < 3 jam. Lihat `took_ms` di `curl 127.0.0.1:8102/health`.
- Naikkan bertahap (6 → 12 → 20), lalu pantau CPU dan error API Shopee.

## 4. Memisahkan server (bertahap, sesuai beban)

Sekarang web, MySQL, Redis, worker Go, scheduler, dan pembuat PDF resi ada di satu VM. Urutan yang disarankan:

1. **MySQL ke server sendiri** (atau managed DB) lebih dulu. Database yang paling menderita kalau CPU atau RAM berebut. Ganti `DB_HOST` di `backend/.env` dan env Go (`services/*.env`).
2. **Redis** bisa ikut server DB atau managed Redis. Ganti `REDIS_HOST`.
3. **Server worker**: `pesanin-push-worker@`, `pesanin-queue@`, `pesanin-awb-print`, `pesanin-shopee-worker`, scheduler. Server web hanya Nginx + PHP-FPM + Next.js.
   - Scheduler Laravel cukup jalan di **satu** server. Jangan dobel: sekarang ada cron `schedule:run` **dan** `pesanin-scheduler.service`, pilih salah satu.
   - File PDF resi (`storage/app/awb-print`) harus bisa dibaca server web: pakai storage bersama (NFS/S3) atau tetap jalankan awb-print di server web.
4. Tanda waktunya pindah: CPU rata-rata > 70%, load > jumlah core, atau `shopee:queue-check` sering memberi peringatan walaupun worker sudah ditambah.

## 5. Batas API Shopee

Shopee membatasi jumlah panggilan API per aplikasi, dan saat ini **belum ada penanganan khusus** untuk penolakan karena batas itu, baik di `ShopeeClient.php` maupun `services/internal/shopee/client.go`. Sebelum menambahkan coba-ulang otomatis, pastikan dulu bentuk error aslinya dari log:

```bash
grep -hoiE '"error":"[a-z_.]+"|error_[a-z_]+' /var/www/pesanin/backend/storage/logs/laravel.log | sort | uniq -c | sort -rn | head
sudo journalctl -u pesanin-shopee-worker --since today | grep -iE 'limit|too many|429' | tail
```

Cara menghemat kuota:
- **Live Push** tidak memakai kuota. Pastikan push order status (kode 3) dan tracking number (kode 4) aktif di Shopee Open Platform → Push Mechanism.
- Worker Go hanya mengambil detail pesanan yang `update_time`-nya berubah (sudah). Jangan turunkan `ORDERS_EVERY_SECONDS` di bawah 30.
- `JOBS_CONCURRENCY` yang terlalu tinggi bisa menghabiskan kuota saat jam produk atau iklan. Naikkan bertahap.

## Prosedur deploy backend (supaya kejadian 5 Des tidak terulang)

```bash
cd /var/www/pesanin/backend && git pull
sudo find /var/www/pesanin/backend -path '*/vendor' -prune -o -type f ! -perm -o=r ! -name '.env*' -exec chmod o+r {} +
sudo -u www-data php artisan migrate --force
sudo systemctl reload php8.3-fpm
sudo systemctl restart 'pesanin-push-worker@*' 'pesanin-queue@*'
sudo -u www-data HOME=/tmp php artisan shopee:queue-check   # harus: ok
```
