<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Auto-renew: issue the next invoice 3 days before a paid plan expires.
Artisan::command('billing:renew', function () {
    $users = \App\Models\User::where('plan', '!=', 'gratis')->where('plan_auto_renew', true)
        ->whereBetween('plan_expires_at', [now(), now()->addDays(3)])
        ->whereDoesntHave('subscriptionInvoices', fn ($q) => $q->where('status', 'unpaid'))
        ->get();
    foreach ($users as $user) {
        $last = $user->subscriptionInvoices()->where('status', 'paid')->latest('id')->first();
        \App\Support\Subscriptions::createInvoice($user, $user->plan, $user->plan_billing ?? 'monthly', $last->method ?? 'va_bca');
    }
    $this->info("Tagihan perpanjangan dibuat: {$users->count()}");
})->purpose('Issue renewal invoices for plans expiring within 3 days');

\Illuminate\Support\Facades\Schedule::command('billing:renew')->dailyAt('07:00');

// Shopee: pull new orders often (push covers real-time when configured), listings and ad spend daily.
if (! function_exists('marketplaceSyncShop')) {
    function marketplaceSyncShop(\App\Models\MarketplaceShop $shop, string $what, $cmd): void
    {
        try {
            match ($what) {
                'products' => (new \App\Support\Shopee\ShopeeSync)->products($shop),
                'ads' => (new \App\Support\Shopee\ShopeeSync)->ads($shop),
                'stats' => (new \App\Support\Shopee\ShopeeProductTools)->syncStats($shop),
                'recent' => (new \App\Support\Shopee\ShopeeSync)->recent($shop),
                default => (new \App\Support\Shopee\ShopeeSync)->orders($shop),
            };
        } catch (\Throwable $e) {
            $shop->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);
            $cmd->warn("{$shop->shop_name}: {$e->getMessage()}");
        }
        // New buyer chats → notification, on its own: a failing order sync must not silence chat notifications.
        if ($what === 'recent' && config('services.shopee.chat_worker') !== 'go') {
            try {
                \App\Support\Shopee\ShopeeChatWatch::check($shop);
            } catch (\Throwable $e) {
                $cmd->warn("Chat {$shop->shop_name}: {$e->getMessage()}");
            }
        }
    }
}

// Penjaga Iklan: right after fresh ad numbers, alert (and optionally act) on ads below break-even.
if (! function_exists('marketplaceAdsGuard')) {
    function marketplaceAdsGuard(iterable $userIds, $cmd): void
    {
        foreach (collect($userIds)->unique() as $userId) {
            try {
                \App\Support\AdsGuard::check(\App\Models\User::findOrFail($userId));
            } catch (\Throwable $e) {
                $cmd->warn("Penjaga iklan user {$userId}: {$e->getMessage()}");
            }
        }
    }
}

Artisan::command('marketplace:sync {--what=orders}', function () {
    $what = $this->option('what');
    // SHOPEE_SYNC_WORKER=go: services/cmd/shopee-worker runs these per shop in parallel (marketplace:sync-shop).
    if (config('services.shopee.sync_worker') === 'go' && in_array($what, ['products', 'ads', 'stats'], true)) {
        $this->info("--what={$what} dijalankan oleh shopee-worker (Go).");

        return;
    }
    $shops = \App\Models\MarketplaceShop::where('platform', 'shopee')->where('status', 'active')->where('is_demo', false)->get();
    foreach ($shops as $shop) {
        marketplaceSyncShop($shop, $what, $this);
    }
    if ($what === 'ads') {
        marketplaceAdsGuard($shops->pluck('user_id'), $this);
    }
    $this->info("Toko disinkronkan: {$shops->count()}");
})->purpose('Sync connected Shopee shops');

// One shop (used by the Go scheduler to run shops in parallel).
Artisan::command('marketplace:sync-shop {shop} {--what=orders}', function () {
    $shop = \App\Models\MarketplaceShop::where('platform', 'shopee')->where('status', 'active')->where('is_demo', false)->find($this->argument('shop'));
    if (! $shop) {
        $this->warn('Toko tidak aktif.');

        return 1;
    }
    marketplaceSyncShop($shop, $this->option('what'), $this);
    $this->info('ok');
})->purpose('Sync one Shopee shop');

// Penjaga Iklan once per user, after the Go scheduler finished the ads sync of every shop.
Artisan::command('marketplace:ads-guard', function () {
    marketplaceAdsGuard(\App\Models\MarketplaceShop::where('platform', 'shopee')->where('status', 'active')->where('is_demo', false)->pluck('user_id'), $this);
})->purpose('Run Penjaga Iklan for every seller with a Shopee shop');

// Near real time: orders changed in the last 5 minutes, every 30s (needs `php artisan schedule:work`).
\Illuminate\Support\Facades\Schedule::command('marketplace:sync --what=recent')->everyThirtySeconds()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('marketplace:sync --what=orders')->hourly()->withoutOverlapping();
\Illuminate\Support\Facades\Schedule::command('marketplace:sync --what=products')->dailyAt('02:00');
// Statistik produk (dilihat / disukai / terjual) snapshot, twice a day for the 7-day change.
\Illuminate\Support\Facades\Schedule::command('marketplace:sync --what=stats')->twiceDaily(3, 15)->withoutOverlapping();
// Naikkan Produk otomatis: refill free boost slots (5 per shop, 4 hours each).
// Scan Out: keep the handover history 10 days.
Artisan::command('scan-out:prune', function () {
    $this->info('Sesi scan out dihapus: '.\App\Support\ScanOut::prune());
})->purpose('Delete Scan Out sessions older than 10 days');
\Illuminate\Support\Facades\Schedule::command('scan-out:prune')->dailyAt('01:30');
Artisan::command('marketplace:boost', function () {
    $this->info('Toko diproses: '.\App\Support\Shopee\ShopeeProductTools::runAllBoosts());
})->purpose('Boost Shopee products from each shop rotation list');
\Illuminate\Support\Facades\Schedule::command('marketplace:boost')->everyTenMinutes()->withoutOverlapping();
// Ad spend for today keeps changing, so refresh it through the day.
\Illuminate\Support\Facades\Schedule::command('marketplace:sync --what=ads')->everyThreeHours()->withoutOverlapping();

// Replace the demo seller's sample orders/ads with a small, readable dataset (real Shopee shops are kept).
Artisan::command('webpush:vapid', function () {
    $keys = \Minishlink\WebPush\VAPID::createVapidKeys();
    $env = base_path('.env');
    $text = file_get_contents($env);
    foreach (['VAPID_PUBLIC_KEY' => $keys['publicKey'], 'VAPID_PRIVATE_KEY' => $keys['privateKey']] as $k => $v) {
        $text = preg_match("/^{$k}=.*$/m", $text) ? preg_replace("/^{$k}=.*$/m", "{$k}={$v}", $text) : rtrim($text)."\n{$k}={$v}\n";
    }
    file_put_contents($env, $text);
    $this->info('Kunci VAPID dibuat dan disimpan ke .env');
})->purpose('Generate Web Push (VAPID) keys');

Artisan::command('demo:reset {email=demo@pesanin.test}', function (string $email) {
    $user = \App\Models\User::where('email', $email)->firstOrFail();
    $this->info(json_encode(\App\Support\DemoData::reset($user)));
})->purpose('Reset demo data to a compact sample set');

// Meta Ads: yesterday's numbers settle overnight, so re-pull the last 3 days every morning (and every 3 hours for today).
Artisan::command('meta-ads:sync {--days=3}', function () {
    foreach (\App\Models\UserIntegration::where('provider', 'meta_ads')->where('status', 'active')->get() as $i) {
        try {
            \App\Support\Meta\MetaAdsSync::run($i, (int) $this->option('days'));
        } catch (\Throwable $e) {
            $i->update(['last_error' => mb_substr($e->getMessage(), 0, 250)]);
            $this->warn("user {$i->user_id}: {$e->getMessage()}");
        }
    }
})->purpose('Sync Meta ads insights');
\Illuminate\Support\Facades\Schedule::command('meta-ads:sync --days=3')->everyThreeHours()->withoutOverlapping();

// Messenger + Instagram Direct: poll connected Pages for new buyer messages (works without a public webhook).
Artisan::command('meta-chat:watch', function () {
    foreach (\App\Models\UserIntegration::where('provider', 'meta_chat')->where('status', 'active')->with('user')->get() as $i) {
        \App\Support\Meta\MetaChatWatch::check($i);
    }
})->purpose('Notify new Meta chat messages');
\Illuminate\Support\Facades\Schedule::command('meta-chat:watch')->everyThirtySeconds()->withoutOverlapping();

// Orders: Shopee auto-arrange, automatic delivery of digital products and stock master pushes.
Artisan::command('orders:automate', function () {
    $r = \App\Support\OrderAutomation::run();
    if ($r['shipped'] || $r['delivered']) {
        $this->info("orders: {$r['shipped']} resi, {$r['delivered']} produk digital");
    }
})->purpose('Auto resi + digital product delivery');
\Illuminate\Support\Facades\Schedule::command('orders:automate')->everyThirtySeconds()->withoutOverlapping();

// Scheduled "cetak resi": at each seller's chosen times, send the unprinted Shopee AWBs to their Telegram.
Artisan::command('awb:schedule', function () {
    if ($n = \App\Support\AwbSchedule::run()) {
        $this->info("awb: {$n} resi dikirim ke Telegram");
    }
})->purpose('Send scheduled Shopee AWB PDFs to Telegram');
\Illuminate\Support\Facades\Schedule::command('awb:schedule')->everyMinute()->withoutOverlapping(30);

Artisan::command('awb:send {user} {--all : Every ready label, not only the unprinted ones}', function (int $user) {
    $u = \App\Models\User::findOrFail($user);
    try {
        $r = \App\Support\AwbSchedule::send($u, 'Kirim manual', $this->option('all') ? 'all' : 'new');
        $this->info("awb: {$r['count']} resi dikirim");
    } catch (\Throwable $e) {
        \App\Support\Notifier::send($u->id, 'order', 'Kirim resi ke Telegram gagal', mb_substr($e->getMessage(), 0, 200), '/settings/automation');
        $this->error($e->getMessage());
    }
})->purpose('Send the unprinted Shopee AWBs to Telegram now');

// WhatsApp broadcast: send due broadcasts a small batch at a time (stays under Meta's tier).
Artisan::command('broadcast:send', function () {
    $n = \App\Support\WhatsApp\BroadcastSender::run();
    if ($n) {
        $this->info("broadcast: {$n} sent");
    }
})->purpose('Send queued WhatsApp broadcasts');
\Illuminate\Support\Facades\Schedule::command('broadcast:send')->everyFifteenSeconds()->withoutOverlapping();

// php artisan pesanin:admin email@domain.com  (--revoke to remove)
// Kalau user belum ada (mis. production yang DB-nya baru), akun admin dibuat; password ditanyakan
// lewat prompt tersembunyi supaya tidak tersimpan di kode atau riwayat shell.
Artisan::command('pesanin:admin {email} {--revoke} {--name=Admin Pesanin}', function (string $email) {
    $user = \App\Models\User::where('email', $email)->first();
    if (! $user && $this->option('revoke')) {
        $this->error("User {$email} tidak ditemukan.");

        return 1;
    }
    if (! $user) {
        $password = (string) $this->secret('Password untuk akun admin baru (min. 8 karakter)');
        if (strlen($password) < 8 || $password !== (string) $this->secret('Ulangi password')) {
            $this->error('Password kosong, kurang dari 8 karakter, atau tidak sama.');

            return 1;
        }
        $slug = \Illuminate\Support\Str::slug(\Illuminate\Support\Str::before($email, '@')).'-admin';
        $user = \App\Models\User::create([
            'name' => $this->option('name'), 'store_name' => 'Pesanin Admin', 'store_slug' => $slug,
            'email' => $email, 'password' => $password,
        ]);
        $this->info("Akun {$email} dibuat.");
    }
    $user->forceFill(['is_admin' => ! $this->option('revoke'), 'suspended_at' => null])->save();
    $this->info($user->is_admin ? "{$email} sekarang admin Pesanin." : "Akses admin {$email} dicabut.");
})->purpose('Grant or revoke Pesanin platform admin access (creates the account if missing)');

// Shopee ISV application: a ready-to-review seller account for Shopee's reviewers (Pro plan, sample Shopee shop).
Artisan::command('pesanin:reviewer {email=shopee.review@pesaninn.my.id} {--reset : Set a new password}', function (string $email) {
    $user = \App\Models\User::where('email', $email)->first();
    $password = null;
    if (! $user || $this->option('reset')) {
        $password = \Illuminate\Support\Str::password(16, symbols: false);
    }
    if (! $user) {
        $user = \App\Models\User::create([
            'name' => 'Shopee Reviewer', 'store_name' => 'Toko Uji Shopee', 'store_slug' => 'toko-uji-shopee-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(4)),
            'email' => $email, 'password' => $password,
        ]);
        \App\Support\DefaultTemplates::seed($user);
    } elseif ($password) {
        $user->forceFill(['password' => $password])->save();
    }
    // Every feature open for a year, no trial lock.
    $user->forceFill(['plan' => 'pro', 'plan_billing' => 'yearly', 'plan_expires_at' => now()->addYear()->endOfDay(), 'plan_auto_renew' => false, 'suspended_at' => null, 'is_admin' => false])->save();
    // Sample products (slugs are unique across Pesanin, so they carry the user id) for the catalogue, checkout and Shopee linking.
    if (! $user->products()->exists()) {
        $sid = $user->id;
        $user->products()->create([
            'name' => 'Toner Lemon 60ml', 'slug' => "toner-lemon-{$sid}", 'category' => 'Kecantikan', 'price' => 129900, 'sale_price' => 49900,
            'cost_price' => 15000, 'sku' => 'TNR001', 'track_stock' => true, 'stock' => 500, 'weight' => 100,
            'description' => 'Toner wajah dengan ekstrak lemon untuk kulit cerah dan segar.', 'payment_methods' => ['bank_transfer', 'cod'],
        ]);
        $user->products()->create([
            'name' => 'Eyelash Serum 10ml', 'slug' => "eyelash-serum-{$sid}", 'category' => 'Kecantikan', 'price' => 159900, 'sale_price' => 129900,
            'cost_price' => 40000, 'sku' => 'SRM010', 'track_stock' => true, 'stock' => 200, 'weight' => 50,
            'description' => 'Serum penumbuh bulu mata dalam 14 hari.', 'payment_methods' => ['bank_transfer', 'cod', 'epayment'],
        ]);
        $user->products()->create([
            'name' => 'Masker Wajah Organik', 'slug' => "masker-organik-{$sid}", 'category' => 'Kecantikan', 'price' => 89000, 'sale_price' => 69000,
            'cost_price' => 22000, 'sku' => 'MSK020', 'track_stock' => true, 'stock' => 300, 'weight' => 120,
            'description' => 'Masker wajah dari bahan organik untuk kulit lembap.', 'payment_methods' => ['bank_transfer', 'cod'],
        ]);
    }
    if (! $user->marketplaceShops()->where('is_demo', true)->exists()) {
        \App\Support\Shopee\ShopeeDemo::seed($user);
    }
    $this->info('Akun uji coba untuk reviewer Shopee siap:');
    $this->line('  URL      : '.rtrim(config('services.frontend_url') ?: config('app.url'), '/').'/login');
    $this->line('  Email    : '.$email);
    $this->line('  Password : '.($password ?? '(tidak diubah; pakai --reset untuk membuat password baru)'));
    $this->line('  Paket    : Pro, aktif s/d '.$user->plan_expires_at->toDateString().' (semua fitur terbuka)');
})->purpose('Create or refresh the trial account given to Shopee for the ISV review');

// First full sync of a newly connected Shopee shop, started in the background by the OAuth callback.
Artisan::command('marketplace:initial-sync {shop}', function (int $shop) {
    $s = \App\Models\MarketplaceShop::find($shop);
    if (! $s || $s->is_demo || $s->platform !== 'shopee') {
        return;
    }
    $this->info(now()->toDateTimeString()." sinkron awal toko {$s->id} ({$s->shop_name}) dimulai");
    (new \App\Support\Shopee\ShopeeSync)->initial($s);
    $this->info(now()->toDateTimeString()." sinkron awal toko {$s->id} selesai");
})->purpose('Initial sync (profile, products, orders, ads) of a newly connected Shopee shop');

// Pull older Shopee orders for a date range a report asked for (started in the background by ShopeeBackfill).
Artisan::command('marketplace:backfill {shop} {from}', function (int $shop, string $from) {
    $s = \App\Models\MarketplaceShop::find($shop);
    if (! $s || $s->is_demo) {
        return;
    }
    try {
        $n = (new \App\Support\Shopee\ShopeeSync)->backfill($s, \Illuminate\Support\Carbon::parse($from));
        $this->info(now()->toDateTimeString()." backfill toko {$s->id} sejak {$from}: {$n} pesanan");
    } finally {
        \Illuminate\Support\Facades\Cache::forget("shopee:backfill:{$s->id}");
    }
})->purpose('Backfill older Shopee orders for a report date range');

// Ulasan Shopee: sync hourly, auto-reply good reviews (if enabled), alert on low ratings.
Artisan::command('shopee:reviews', function () {
    $users = \App\Models\User::whereHas('marketplaceShops', fn ($q) => $q->where('platform', 'shopee')->where('status', 'active')->where('is_demo', false))->get();
    $n = 0;
    foreach ($users as $user) {
        try {
            $n += \App\Support\Shopee\ShopeeReviews::run($user);
        } catch (\Throwable $e) {
            $this->warn("Ulasan user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Ulasan baru: {$n}");
})->purpose('Sync Shopee reviews, auto-reply, alert low ratings');
\Illuminate\Support\Facades\Schedule::command('shopee:reviews')->hourly()->withoutOverlapping();

// Chat Shopee otomatis: hanya MEMBALAS chat pembeli (kata kunci & pesan di luar jam kerja), tidak pernah chat duluan.
Artisan::command('shopee:chat-auto', function () {
    if (config('services.shopee.chat_worker') === 'go') {
        $this->info('Chat otomatis dijalankan oleh shopee-worker (Go).');

        return;
    }
    $users = \App\Models\User::whereHas('marketplaceShops', fn ($q) => $q->where('platform', 'shopee')->where('status', 'active')->where('is_demo', false))
        ->get()->filter(fn ($u) => ! empty($u->settings[\App\Support\Shopee\ChatAutomation::KEY]));
    $t = 0;
    foreach ($users as $user) {
        try {
            $t += \App\Support\Shopee\ChatAutomation::run($user)['replies'];
        } catch (\Throwable $e) {
            $this->warn("Chat otomatis user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Chat otomatis: {$t} balasan");
})->purpose('Shopee chat automation: auto-replies to buyer messages');
\Illuminate\Support\Facades\Schedule::command('shopee:chat-auto')->everyMinute()->withoutOverlapping(10);

// Cek Margin: every morning, tell sellers about products that newly sell at a loss or below their minimum margin.
Artisan::command('shopee:margins', function () {
    $n = 0;
    foreach (\App\Models\User::whereHas('marketplaceShops', fn ($q) => $q->where('platform', 'shopee')->where('status', 'active')->where('is_demo', false))->get() as $user) {
        try {
            $n += \App\Support\MarginCheck::notify($user);
        } catch (\Throwable $e) {
            $this->warn("Margin user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Produk margin tipis/rugi baru: {$n}");
})->purpose('Alert sellers about Shopee products with thin or negative margin');
\Illuminate\Support\Facades\Schedule::command('shopee:margins')->dailyAt('09:00')->timezone('Asia/Jakarta')->withoutOverlapping();

// Cek Dana: every morning, tell sellers about money to check / claim (shipping charged, lost parcels, returns…).
Artisan::command('shopee:money-check', function () {
    $n = 0;
    foreach (\App\Models\User::whereHas('marketplaceShops', fn ($q) => $q->where('platform', 'shopee')->where('status', 'active')->where('is_demo', false))->get() as $user) {
        try {
            $n += \App\Support\MoneyCheck::notify($user);
        } catch (\Throwable $e) {
            $this->warn("Cek dana user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Temuan dana baru: {$n}");
})->purpose('Alert sellers about Shopee money to check or claim');
\Illuminate\Support\Facades\Schedule::command('shopee:money-check')->dailyAt('08:30')->timezone('Asia/Jakarta')->withoutOverlapping();

// Batas kirim: every 30 minutes, warn before orders become late (penalty points) and when they are late.
Artisan::command('shopee:ship-deadline', function () {
    $n = 0;
    foreach (\App\Models\User::whereHas('marketplaceShops', fn ($q) => $q->where('platform', 'shopee')->where('status', 'active')->where('is_demo', false))->get() as $user) {
        try {
            $n += \App\Support\Shopee\ShipDeadline::notify($user);
        } catch (\Throwable $e) {
            $this->warn("Batas kirim user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Peringatan batas kirim: {$n}");
})->purpose('Warn sellers before Shopee orders pass the ship-by deadline');
\Illuminate\Support\Facades\Schedule::command('shopee:ship-deadline')->everyThirtyMinutes()->withoutOverlapping();

// Prediksi stok: every morning, list SKUs that ran out or will run out before new stock can arrive.
Artisan::command('stock:restock-alert', function () {
    $n = 0;
    foreach (\App\Models\User::whereIn('id', \App\Models\StockMaster::distinct()->pluck('user_id'))->get() as $user) {
        try {
            $n += \App\Support\RestockForecast::notify($user);
        } catch (\Throwable $e) {
            $this->warn("Restock user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("SKU perlu restock (baru): {$n}");
})->purpose('Alert sellers about SKUs that need restocking');
\Illuminate\Support\Facades\Schedule::command('stock:restock-alert')->dailyAt('07:30')->timezone('Asia/Jakarta')->withoutOverlapping();

// KiriminAja: register this server's webhook URL (status updates, AWB, sorting code) on Pesanin's KiriminAja account.
Artisan::command('kiriminaja:callback {url?}', function (?string $url = null) {
    $api = \App\Support\KiriminAja\KiriminAja::for(\App\Support\KiriminAja\KiriminAja::platform());
    if (! $api) {
        $this->error('KIRIMINAJA_API_KEY belum diisi.');

        return 1;
    }
    $secret = (string) config('services.kiriminaja.webhook_secret');
    $url ??= rtrim(config('app.url'), '/').'/api/kiriminaja/webhook'.($secret !== '' ? '?token='.urlencode($secret) : '');
    $api->setCallback($url);
    $this->info('Callback KiriminAja terdaftar: '.preg_replace('/token=[^&]+/', 'token=***', $url));
})->purpose('Register the KiriminAja webhook callback URL');

// KiriminAja: check one order against KiriminAja (resi, status) and link it if it was booked but not recorded.
Artisan::command('kiriminaja:check {code : Kode pesanan Pesanin, mis. FK2611261ZIMU} {--raw : Tampilkan jawaban mentah tracking KiriminAja}', function (string $code) {
    $order = \App\Models\Order::where('code', $code)->first();
    $api = \App\Support\KiriminAja\KiriminAja::for(\App\Support\KiriminAja\KiriminAja::platform());
    if (! $order || ! $api) {
        $this->error(! $order ? "Pesanan {$code} tidak ditemukan." : 'KIRIMINAJA_API_KEY belum diisi.');

        return 1;
    }
    $prefix = trim((string) config('services.kiriminaja.prefix', ''));
    $kaId = $order->shipping_ref ?: ($prefix !== '' ? "{$prefix}-{$order->code}" : $order->code);
    $this->line("Pesanin: ref=".($order->shipping_ref ?: '-')." provider=".($order->shipping_provider ?: '-')." resi=".($order->tracking_number ?: '-')." status=".$order->shipping_status);
    \Illuminate\Support\Facades\Cache::forget('kiriminaja:track:'.(config('services.kiriminaja.sandbox') ? 'sbx' : 'live').':'.$kaId);
    try {
        $t = $api->track($kaId);
    } catch (\Throwable $e) {
        $this->error("KiriminAja ({$kaId}): ".$e->getMessage());

        return 1;
    }
    if ($this->option('raw')) {
        $this->line(json_encode($t, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $d = $t['details'] ?? [];
    if (! $d) {
        $this->warn("KiriminAja tidak punya paket {$kaId}.");

        return 1;
    }
    $awb = trim((string) ($d['awb'] ?? ''));
    $status = \App\Support\KiriminAja\KiriminAja::trackStatus($t);
    $last = collect($t['histories'] ?? [])->sortByDesc('created_at')->first() ?? [];
    $this->line("KiriminAja: order={$kaId} resi=".($awb ?: '-').' kode status='.($d['status_code'] ?? $last['status_code'] ?? $t['status_code'] ?? '-')
        .(! empty($d['delivered']) ? ' (delivered)' : '').' → '.($status ?: 'belum dikirim'));
    $cf = (array) ($order->custom_fields ?? []);
    $cf['kiriminaja'] = array_merge((array) ($cf['kiriminaja'] ?? []), array_filter(['sorting_code' => $d['sorting_code'] ?? null]));
    $order->forceFill(array_filter([
        'shipping_ref' => $order->shipping_ref ?: $kaId, 'shipping_provider' => 'kiriminaja', 'auto_ship_error' => null,
        'tracking_number' => $order->tracking_number ?: ($awb ?: null), 'shipping_status' => $status, 'custom_fields' => $cf,
        'status' => $status === 'delivered' ? 'completed' : ($order->status === 'pending' ? 'processing' : null),
    ], fn ($v) => $v !== null))->save();
    $this->info('Pesanan diperbarui: resi='.($order->tracking_number ?: '-').' status='.$order->shipping_status);
})->purpose('Sync one order with KiriminAja (resi, status) and link a booking that was not recorded');

// KiriminAja: does this server accept the webhook as registered (URL + token)? Sends a harmless test event.
Artisan::command('kiriminaja:webhook-test', function () {
    $secret = (string) config('services.kiriminaja.webhook_secret');
    $url = rtrim(config('app.url'), '/').'/api/kiriminaja/webhook'.($secret !== '' ? '?token='.urlencode($secret) : '');
    $res = \Illuminate\Support\Facades\Http::timeout(15)->acceptJson()->post($url, ['method' => 'test', 'data' => []]);
    $res->successful()
        ? $this->info("OK ({$res->status()}): webhook diterima. Kalau KiriminAja masih gagal, jalankan php artisan kiriminaja:callback lagi.")
        : $this->error("Gagal ({$res->status()}): ".mb_substr($res->body(), 0, 200).($res->status() === 403 ? ' → token beda: jalankan php artisan config:cache lalu php artisan kiriminaja:callback.' : ''));
})->purpose('Check that this server accepts the KiriminAja webhook (URL + token)');

// KiriminAja: pick up AWBs issued after booking (fallback when the webhook did not arrive).
Artisan::command('kiriminaja:awb', function () {
    $this->info('Resi KiriminAja baru: '.\App\Support\KiriminAja\CourierBooking::fetchAwbs());
})->purpose('Fetch AWBs of booked KiriminAja shipments that have no resi yet');
\Illuminate\Support\Facades\Schedule::command('kiriminaja:awb')->everyTenMinutes()->withoutOverlapping();

// Kesehatan akun Shopee: every morning, alert on new penalty points, late orders or a performance drop.
Artisan::command('shopee:health', function () {
    $users = \App\Models\User::whereHas('marketplaceShops', fn ($q) => $q->where('platform', 'shopee')->where('status', 'active')->where('is_demo', false))->get();
    foreach ($users as $user) {
        try {
            \App\Support\Shopee\ShopeeHealth::check($user);
        } catch (\Throwable $e) {
            $this->warn("Kesehatan akun user {$user->id}: {$e->getMessage()}");
        }
    }
})->purpose('Check Shopee account health and alert');
\Illuminate\Support\Facades\Schedule::command('shopee:health')->dailyAt('08:00')->timezone('Asia/Jakarta');

// Tes konfigurasi SMTP (mis. Sumopod): php artisan mail:test tujuan@email.com
Artisan::command('mail:test {to}', function (string $to) {
    $cfg = config('mail.mailers.smtp');
    $this->info('Mailer: '.config('mail.default').' · host: '.($cfg['host'] ?? '-').':'.($cfg['port'] ?? '-').' · scheme: '.($cfg['scheme'] ?? 'auto').' · from: '.config('mail.from.address'));
    try {
        \Illuminate\Support\Facades\Mail::raw('Ini email tes dari Pesanin. Kalau kamu menerima ini, SMTP sudah berfungsi.',
            fn ($m) => $m->to($to)->subject('Tes SMTP Pesanin'));
        $this->info("Terkirim ke {$to}. Cek inbox/spam.");
    } catch (\Throwable $e) {
        $this->error('Gagal: '.$e->getMessage());

        return 1;
    }
})->purpose('Send a test email to verify SMTP config');

// Shopee Live Push events stored by the Go receiver (services/cmd/shopee-push) are applied here, outside php-fpm,
// so Shopee's webhook never waits on a Shopee API call. Events the Laravel controller already applied are skipped.
Artisan::command('shopee:push-process {--seconds=50}', function () {
    $push = new \App\Support\Shopee\ShopeePush;
    // Skip queued snapshots made obsolete by a newer one for the same order, and events older than a day
    // (at most once a minute across this command and the shopee:push-work workers).
    $skipped = $push->supersedeThrottled();
    if ($skipped) {
        $this->info("{$skipped} event Shopee lama dilewati (sudah ada data lebih baru).");
    }
    $done = $push->drain((int) $this->option('seconds'));
    if ($done) {
        $this->info("{$done} event Shopee diproses.");
    }
})->purpose('Apply stored Shopee Live Push events');
// The lock expires after 2 minutes (a run lasts at most ~50 s): a run killed mid-way (deploy, OOM, unreadable file)
// no longer blocks the queue for the default 24 hours, as it did on 5 Dec 2026 (36k events piled up).
\Illuminate\Support\Facades\Schedule::command('shopee:push-process')->everyFiveSeconds()->withoutOverlapping(2)->runInBackground();
// Long-running Shopee update worker. Run several at once (systemd: pesanin-push-worker@1..N, see
// deploy/systemd) so the queue keeps up with thousands of shops; the scheduled shopee:push-process above stays as
// a fallback and is harmless next to them (events are claimed atomically). Exits after --max-seconds or
// --memory MB so systemd restarts it with fresh code after a deploy and without leaked memory.
Artisan::command('shopee:push-work {--max-seconds=3600} {--memory=256}', function () {
    $push = new \App\Support\Shopee\ShopeePush;
    $until = microtime(true) + max(60, (int) $this->option('max-seconds'));
    $maxBytes = max(64, (int) $this->option('memory')) * 1024 * 1024;
    $total = 0;
    while (microtime(true) < $until && memory_get_usage(true) < $maxBytes) {
        $push->supersedeThrottled();
        $done = $push->drain(20, 500, shuffle: true);
        $total += $done;
        if ($done === 0) {
            sleep(1); // queue empty: check again in a second (Live Push latency stays ~1 s)
        }
    }
    $this->info("{$total} event Shopee diproses.");
})->purpose('Apply stored Shopee events continuously (run several in parallel)');

// Alerts the admins (bell + Telegram) when Shopee updates stop being applied (oldest waiting event > 5 min).
Artisan::command('shopee:queue-check', function () {
    $this->info(\App\Support\Shopee\PushQueueHealth::check());
})->purpose('Alert admins when the Shopee update queue is stalled');
\Illuminate\Support\Facades\Schedule::command('shopee:queue-check')->everyFiveMinutes()->withoutOverlapping(5);
// Live Push messages Shopee failed to deliver (kept 3 days): stored as events for shopee:push-process, then confirmed.
Artisan::command('shopee:push-recover', function () {
    try {
        $n = (new \App\Support\Shopee\ShopeePush)->recoverLost();
    } catch (\App\Support\Shopee\ShopeeException $e) {
        $this->warn('Push hilang Shopee: '.$e->getMessage());

        return 1;
    }
    if ($n) {
        $this->info("{$n} push Shopee yang hilang dipulihkan.");
    }
})->purpose('Recover Shopee Live Push messages that were not delivered');
\Illuminate\Support\Facades\Schedule::command('shopee:push-recover')->everyTenMinutes()->withoutOverlapping();
// "Perlu Dikirim" kept in step with Shopee's own list of parcels to arrange (v2.order.search_package_list).
Artisan::command('shopee:ship-reconcile', function () {
    foreach (\App\Models\MarketplaceShop::where('platform', 'shopee')->where('status', 'active')->where('is_demo', false)->get() as $shop) {
        try {
            $r = (new \App\Support\Shopee\ShopeeSync)->reconcileToShip($shop);
            if ($r['missing'] || $r['stale']) {
                $this->info("{$shop->shop_name}: {$r['missing']} pesanan siap kirim ditambahkan, {$r['stale']} diperbarui.");
            }
        } catch (\Throwable $e) {
            $this->warn("{$shop->shop_name}: {$e->getMessage()}");
        }
    }
})->purpose('Match Pesanin ready-to-ship Shopee orders with Shopee package list');
\Illuminate\Support\Facades\Schedule::command('shopee:ship-reconcile')->everyFifteenMinutes()->withoutOverlapping();
// Tracking numbers Shopee issues minutes after an order is arranged (mass arranges included) are fetched here for
// orders still waiting, so "Telah diproses" orders become printable without pressing "Cek semua resi".
Artisan::command('shopee:fill-tracking {--days=7 : Only orders created within this many days} {--limit=2000}', function () {
    $empty = fn ($q) => $q->whereNull('tracking_number')->orWhere('tracking_number', '');
    $orders = \App\Models\Order::where('channel', 'shopee')
        ->whereIn('external_status', ['PROCESSED', 'RETRY_SHIP'])
        ->whereNotNull('external_order_sn')
        ->where($empty)
        ->where('created_at', '>=', now()->subDays((int) $this->option('days')))
        ->orderBy('id')->limit((int) $this->option('limit'))
        ->get(['id', 'marketplace_shop_id', 'external_order_sn']);
    // Pengiriman Kilat reservations too: without this their AWB only arrived once Shopee had marked them SHIPPED.
    $bk = \App\Support\Shopee\BookingTracking::fill(\App\Support\Shopee\BookingTracking::waiting((int) $this->option('days'), (int) $this->option('limit')));
    if ($bk['filled'] || $bk['failed']) {
        $this->info("{$bk['filled']} resi Pengiriman Kilat terisi, {$bk['failed']} gagal dibaca.");
    }
    if ($orders->isEmpty()) {
        return;
    }
    $api = new \App\Support\Shopee\ShopeeClient;
    $shops = \App\Models\MarketplaceShop::whereIn('id', $orders->pluck('marketplace_shop_id')->unique())
        ->where('status', 'active')->where('is_demo', false)->get()->keyBy('id');
    $filled = 0;
    $failed = 0;
    foreach ($orders->filter(fn ($o) => $shops->has($o->marketplace_shop_id))->chunk(60) as $chunk) {
        $specs = $chunk->map(fn ($o) => [
            'key' => $o->id, 'shop' => $shops[$o->marketplace_shop_id], 'method' => 'GET',
            'path' => '/api/v2/logistics/get_tracking_number', 'data' => ['order_sn' => $o->external_order_sn],
        ])->values()->all();
        foreach ($api->poolRequests($specs, false, 6) as $id => $res) {
            $tn = $res['ok'] ? (string) ($res['data']['response']['tracking_number'] ?? '') : '';
            if ($tn === '') {
                $failed += $res['ok'] ? 0 : 1;

                continue;
            }
            $filled += \App\Models\Order::whereKey($id)->where($empty)->update(['tracking_number' => $tn]);
        }
    }
    if ($filled || $failed) {
        $this->info("{$filled} resi Shopee terisi, {$failed} gagal dibaca.");
    }
})->purpose('Fetch Shopee tracking numbers for arranged orders and Pengiriman Kilat reservations that still have none');
\Illuminate\Support\Facades\Schedule::command('shopee:fill-tracking')->everyTwoMinutes()->withoutOverlapping(10);
// Raw Shopee push log: applied/failed events older than MARKETPLACE_EVENTS_KEEP_DAYS (default 30) are deleted. Orders are untouched.
\Illuminate\Support\Facades\Schedule::command('model:prune', ['--model' => [\App\Models\MarketplaceEvent::class]])->dailyAt('03:40')->withoutOverlapping();

// Ringkasan laba harian: at 07:00 WIB, yesterday's revenue/net profit + what needs attention today (in-app, Web Push, Telegram).
Artisan::command('report:daily-summary {--user= : Only this user id}', function () {
    $users = \App\Models\User::whereNull('suspended_at')
        ->when($this->option('user'), fn ($q, $id) => $q->whereKey($id), fn ($q) => $q->where(fn ($w) => $w
            ->whereHas('marketplaceShops', fn ($s) => $s->where('status', 'active')->where('is_demo', false))
            ->orWhereHas('orders', fn ($o) => $o->where('created_at', '>=', now()->subDays(30)))));
    $n = 0;
    foreach ($users->get() as $user) {
        try {
            $n += \App\Support\DailySummary::send($user) ? 1 : 0;
        } catch (\Throwable $e) {
            $this->warn("Ringkasan user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Ringkasan harian terkirim: {$n}");
})->purpose('Send each seller yesterday\'s profit summary');
\Illuminate\Support\Facades\Schedule::command('report:daily-summary')->dailyAt('07:00')->timezone('Asia/Jakarta')->withoutOverlapping();

// Target penjualan: at 10:00 WIB, sellers whose monthly target is behind get a nudge with what to do today.
Artisan::command('report:sales-target {--user= : Only this user id}', function () {
    $users = \App\Models\User::whereNull('suspended_at')
        ->whereIn('id', \App\Models\SalesTarget::where('month', \App\Support\SalesTargets::month())->select('user_id'))
        ->when($this->option('user'), fn ($q, $id) => $q->whereKey($id));
    $n = 0;
    foreach ($users->get() as $user) {
        try {
            $n += \App\Support\SalesTargets::alert($user) ? 1 : 0;
        } catch (\Throwable $e) {
            $this->warn("Target user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Pengingat target terkirim: {$n}");
})->purpose('Nudge sellers whose monthly sales target is behind');
\Illuminate\Support\Facades\Schedule::command('report:sales-target')->dailyAt('10:00')->timezone('Asia/Jakarta')->withoutOverlapping(30);

// Pengingat HPP kosong: Monday 09:00 WIB, variants sold last week without HPP (switch: Pengaturan → Notifikasi).
Artisan::command('marketplace:hpp-reminder', function () {
    $n = 0;
    foreach (\App\Models\User::whereNull('suspended_at')->whereHas('marketplaceShops', fn ($q) => $q->where('platform', 'shopee')->where('status', 'active')->where('is_demo', false))->get() as $user) {
        try {
            $n += \App\Support\HppReminder::notify($user) ? 1 : 0;
        } catch (\Throwable $e) {
            $this->warn("HPP user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Pengingat HPP terkirim: {$n}");
})->purpose('Remind sellers about products sold without HPP');
\Illuminate\Support\Facades\Schedule::command('marketplace:hpp-reminder')->weeklyOn(1, '09:00')->timezone('Asia/Jakarta')->withoutOverlapping();

// Aktivasi: 10:00 WIB, remind sellers (1–14 days old) about the first checklist step they skipped. Once per step.
Artisan::command('activation:nudge', function () {
    $n = 0;
    foreach (\App\Models\User::where('is_admin', false)->whereNull('suspended_at')->whereBetween('created_at', [now()->subDays(14), now()->subDay()])->get() as $user) {
        try {
            $n += \App\Support\Activation::nudge($user) ? 1 : 0;
        } catch (\Throwable $e) {
            $this->warn("Aktivasi user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Pengingat langkah awal terkirim: {$n}");
})->purpose('Remind new sellers about their next activation step');
\Illuminate\Support\Facades\Schedule::command('activation:nudge')->dailyAt('10:00')->timezone('Asia/Jakarta')->withoutOverlapping();

// Waktunya beli lagi: 09:30 WIB, tell sellers about web/social buyers who newly reached their buying cycle.
Artisan::command('customers:reorder-alert', function () {
    $n = 0;
    foreach (\App\Models\User::whereNull('suspended_at')->whereHas('orders', fn ($q) => $q->where('channel', '!=', 'shopee')->where('created_at', '>=', now()->subDays(210)))->get() as $user) {
        try {
            $n += \App\Support\Reorder::notify($user);
        } catch (\Throwable $e) {
            $this->warn("Reorder user {$user->id}: {$e->getMessage()}");
        }
    }
    $this->info("Pelanggan waktunya beli lagi (baru): {$n}");
})->purpose('Tell sellers which customers are due to reorder');
\Illuminate\Support\Facades\Schedule::command('customers:reorder-alert')->dailyAt('09:30')->timezone('Asia/Jakarta')->withoutOverlapping();

// Cetak resi di latar belakang (AwbPrintJobs::start spawns this detached).
Artisan::command('awb:print-job {id}', function (int $id) {
    $job = \App\Models\AwbPrintJob::findOrFail($id);
    $r = \App\Support\AwbPrintJobs::run($job);
    $this->info("Print job {$id}: {$r->status}, {$r->done} resi, {$r->pages} halaman");
})->purpose('Download and format Shopee labels into one PDF in the background');
Artisan::command('awb:print-jobs-prune', function () {
    $this->info('Print job lama dihapus: '.\App\Support\AwbPrintJobs::prune());
})->purpose('Delete background print files older than 3 days');
\Illuminate\Support\Facades\Schedule::command('awb:print-jobs-prune')->dailyAt('04:10')->timezone('Asia/Jakarta')->withoutOverlapping();

// TikTok Shop: read-only smoke test of the official API for one connected shop (token, shop list, orders, products, warehouses).
Artisan::command('tiktok:check {shop? : marketplace_shops.id (default: latest TikTok shop)}', function (?int $shop = null) {
    $s = $shop ? \App\Models\MarketplaceShop::find($shop) : \App\Models\MarketplaceShop::where('platform', 'tiktok')->where('status', 'active')->latest('id')->first();
    if (! $s || $s->platform !== 'tiktok') {
        $this->error('Belum ada toko TikTok aktif. Hubungkan dulu dari Daftar Toko.');

        return 1;
    }
    $api = new \App\Support\TikTok\TikTokShopClient;
    $this->info("Toko {$s->id}: {$s->shop_name} (shop_id {$s->shop_id}, cipher ".($s->shop_cipher ? 'ada' : 'KOSONG').')');
    $checks = [
        'token' => fn () => 'berlaku s/d '.\Illuminate\Support\Carbon::parse($s->refresh()->access_expires_at)->toDateTimeString().' ('.strlen($api->freshToken($s)).' char)',
        'authorization/shops' => fn () => count($api->authorizedShops($api->freshToken($s))).' toko',
        'order/search (7 hari)' => fn () => ($r = $api->searchOrders($s, ['create_time_ge' => now()->subDays(7)->timestamp, 'create_time_lt' => now()->timestamp], '', 10))
            ? ($r['total_count'] ?? count($r['orders'] ?? [])).' pesanan' : '0 pesanan',
        'product/search' => fn () => ($r = $api->searchProducts($s, [], '', 10)) ? ($r['total_count'] ?? count($r['products'] ?? [])).' produk' : '0 produk',
        'logistics/warehouses' => fn () => count($api->shopCall($s, 'GET', '/logistics/202309/warehouses')['warehouses'] ?? []).' gudang',
    ];
    $fail = 0;
    foreach ($checks as $name => $run) {
        try {
            $this->line("  OK   {$name}: ".$run());
        } catch (\Throwable $e) {
            $fail++;
            $this->line("  GAGAL {$name}: {$e->getMessage()}");
        }
    }

    return $fail ? 1 : 0;
})->purpose('Smoke-test the TikTok Shop Open API for a connected shop (read-only)');

// Antrean "media" (unggah foto/video ke Shopee, Deskripsi AI dari halaman Tambah Produk): dijalankan scheduler,
// jadi tidak perlu proses worker terpisah. Worker berhenti saat antrean kosong; tiap 15 detik dicek lagi.
\Illuminate\Support\Facades\Schedule::command('queue:work --queue=media --stop-when-empty --max-time=240 --timeout=540 --tries=1 --sleep=1')
    ->everyFifteenSeconds()->withoutOverlapping(10)->runInBackground();
