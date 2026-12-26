<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Courier tracking for website/manual orders (binderbyte.com, free tier). Empty = status history only.
    // "Masuk dengan Google" (Google Identity Services ID token, verified server-side).
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    // Midtrans for Pesanin's own subscription invoices (sellers connect their own keys in Pengaturan → Integrasi).
    'midtrans' => [
        'server_key' => env('MIDTRANS_SERVER_KEY'),
        'client_key' => env('MIDTRANS_CLIENT_KEY'),
        'signature_key' => env('MIDTRANS_SIGNATURE_KEY'),
        'production' => (bool) env('MIDTRANS_PRODUCTION', false),
    ],

    // KiriminAja (developer.kiriminaja.com): region search, shipping rates, courier pickup booking, and tracking.
    'kiriminaja' => [
        'key' => env('KIRIMINAJA_API_KEY'),
        'sandbox' => (bool) env('KIRIMINAJA_SANDBOX', true),
        'delivery' => (bool) env('KIRIMINAJA_DELIVERY', true),
        'password' => env('KIRIMINAJA_PASSWORD'),
        'prefix' => env('KIRIMINAJA_PREFIX', ''),
        'webhook_secret' => env('KIRIMINAJA_WEBHOOK_SECRET', ''),
        // credit = pay shipping from KA Credit at booking; empty = account's default billing.
        'payment' => env('KIRIMINAJA_PAYMENT', ''),
        // 6-digit KA Credit PIN, only when the KiriminAja account has a payment PIN (3 wrong tries lock it).
        'pin' => env('KIRIMINAJA_PIN', ''),
    ],

    // RajaOngkir / Komerce owned by Pesanin. Two keys from collaborator.komerce.id → Developer → Settings → Api Key:
    // "Shipping Cost" (ongkir, region search, waybill tracking) and "Shipping Delivery" (courier booking + resi).
    'rajaongkir' => [
        'key' => env('RAJAONGKIR_API_KEY'),
        'delivery_key' => env('KOMERCE_DELIVERY_API_KEY'),
        'delivery' => (bool) env('KOMERCE_DELIVERY', false),
        'sandbox' => (bool) env('KOMERCE_SANDBOX', false),
        'vehicle' => env('KOMERCE_PICKUP_VEHICLE', 'Motor'),
    ],

    // Web Push (VAPID) for new-order notifications. Generate keys: php artisan webpush:vapid
    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:admin@pesanin.test'),
    ],

    // Riset Pasar keys owned by Pesanin, shared by every seller (a seller may also connect their own).
    'shopee_affiliate' => ['app_id' => env('SHOPEE_AFFILIATE_APP_ID'), 'secret' => env('SHOPEE_AFFILIATE_SECRET')],
    'serpapi' => ['key' => env('SERPAPI_KEY')],

    // WhatsApp Cloud API webhooks must reach a public HTTPS URL; set this to a tunnel or the live domain.
    // verify_token: for the app-wide webhook https://<domain>/api/whatsapp/webhook set once in the Meta app.
    'whatsapp' => ['webhook_base' => env('WHATSAPP_WEBHOOK_BASE'), 'verify_token' => env('WHATSAPP_VERIFY_TOKEN')],

    // Meta Marketing API ("Login dengan Facebook" → ads_read). App from developers.facebook.com.
    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        // Facebook Login for Business: the configuration (permissions) is chosen by config_id instead of scope.
        'config_id' => env('META_CONFIG_ID'),
        // Separate login configuration for Messenger + Instagram DM (Page & IG permissions).
        'chat_config_id' => env('META_CHAT_CONFIG_ID'),
        // Login configuration with WhatsApp Business permissions (connect WhatsApp without pasting a token).
        'wa_config_id' => env('META_WA_CONFIG_ID'),
        'graph_version' => env('META_GRAPH_VERSION', 'v27.0'),
        'redirect' => env('META_REDIRECT_URL') ?: rtrim(env('APP_URL', 'http://localhost:8000'), '/').'/api/meta/callback',
    ],

    'binderbyte' => ['key' => env('BINDERBYTE_API_KEY')],

    // Node.js for the scheduled AWB post-processing (scripts/awb). Empty = look in PATH, /usr/local/bin, /usr/bin.
    'node' => [
        'binary' => env('NODE_BINARY'),
    ],

    // Days to keep the raw marketplace webhook log (marketplace_events); orders are never affected.
    'marketplace_events_keep_days' => (int) env('MARKETPLACE_EVENTS_KEEP_DAYS', 30),

    // Shopee Video: a separate app of type "Shopee Video Management" (video.* APIs only open to that type).
    // Sellers authorise it per shop (auth_type=seller); video.* calls are signed with access_token + user_id.
    // Claude (Anthropic) for AI sales copy in Video Shopee / Foto Feed. Empty key = feature hidden.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY', ''),
        'model' => env('ANTHROPIC_MODEL', 'claude-haiku-5-5'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
        'daily_limit' => (int) env('AI_COPY_DAILY_LIMIT', 50), // per user per day
    ],

    'shopee_video' => [
        'partner_id' => (int) env('SHOPEE_VIDEO_PARTNER_ID', 0),
        'partner_key' => env('SHOPEE_VIDEO_PARTNER_KEY'),
        'live' => env('SHOPEE_VIDEO_ENV', 'sandbox') === 'live',
        'host' => env('SHOPEE_VIDEO_ENV', 'sandbox') === 'live' ? 'https://partner.shopeemobile.com' : 'https://openplatform.sandbox.test-stable.shopee.sg',
        'auth_host' => env('SHOPEE_VIDEO_ENV', 'sandbox') === 'live' ? 'https://open.shopee.com' : 'https://open.sandbox.test-stable.shopee.com',
        'redirect' => env('SHOPEE_VIDEO_REDIRECT_URL') ?: rtrim(env('APP_URL', 'http://localhost:8000'), '/').'/api/shopee-video/callback',
        'ffmpeg' => env('FFMPEG_BINARY', 'ffmpeg'),
        // Render and upload take minutes: never on the sync connection (php-fpm kills the request after 120 s).
        'queue' => 'database',
    ],

    'shopee' => [
        // Shopee Open Platform v2. Sandbox keys come from open.shopee.com → App → Test credentials.
        'partner_id' => (int) env('SHOPEE_PARTNER_ID', 0),
        'partner_key' => env('SHOPEE_PARTNER_KEY'),
        'host' => env('SHOPEE_ENV', 'sandbox') === 'live'
            ? 'https://partner.shopeemobile.com'
            : 'https://openplatform.sandbox.test-stable.shopee.sg', // Sandbox v2 (console → API Test Tool)
        // Empty .env values fall back to the defaults.
        'redirect' => env('SHOPEE_REDIRECT_URL') ?: rtrim(env('APP_URL', 'http://localhost:8000'), '/').'/api/shopee/callback',
        'push_url' => env('SHOPEE_PUSH_URL') ?: null,
        'push_key' => env('SHOPEE_PUSH_PARTNER_KEY') ?: null, // Live Push Partner Key
        // "go" = chat notifications + auto-replies run in services/cmd/shopee-worker; Laravel skips them so nothing runs twice.
        'chat_worker' => env('SHOPEE_CHAT_WORKER', 'laravel'),
        // "go" = background AWB print jobs are claimed by services/cmd/awb-print; Laravel only queues them.
        // "go" = the 30s order polling runs in services/cmd/shopee-worker (ORDERS_EVERY_SECONDS); Laravel only applies the details.
        'sync_worker' => env('SHOPEE_SYNC_WORKER', 'laravel'),
        // Queue connection for the "Sinkronkan pesanan" button's job (worked by pesanin-queue@N, queue shopee-sync).
        'sync_queue' => env('SHOPEE_SYNC_QUEUE', 'database'),
        'awb_print_worker' => env('AWB_PRINT_WORKER', 'laravel'),
    ],

    // TikTok Shop Open API (also serves Tokopedia shops). App from partner.tiktokshop.com → App & Service.
    // Empty app_key/app_secret/service_id = "belum dikonfigurasi" in Daftar Toko.
    'tiktok' => [
        // Feature flag: hidden from sellers while the integration is in development (TIKTOK_ENABLED=true to show).
        'enabled' => (bool) env('TIKTOK_ENABLED', false),
        'app_key' => env('TIKTOK_APP_KEY') ?: null,
        'app_secret' => env('TIKTOK_APP_SECRET') ?: null,
        'service_id' => env('TIKTOK_SERVICE_ID') ?: null,
        'api_host' => env('TIKTOK_API_HOST') ?: 'https://open-api.tiktokglobalshop.com',
        'auth_host' => env('TIKTOK_AUTH_HOST') ?: 'https://auth.tiktok-shops.com',
        'authorize_url' => env('TIKTOK_AUTHORIZE_URL') ?: 'https://services.tiktokshop.com/open/authorize',
        'redirect' => env('TIKTOK_REDIRECT_URL') ?: rtrim(env('APP_URL', 'http://localhost:8000'), '/').'/api/tiktok/callback',
    ],

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

    // Rahasia bersama service Go ↔ Laravel (endpoint /api/internal/*). Sama dengan INTERNAL_SECRET di collect.env.
    'internal' => ['secret' => env('INTERNAL_SECRET')],

];
