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

    // Portal SSO (login sekali untuk semua sistem). Mati selama SSO_CLIENT_ID kosong: login username + PIN tetap dipakai.
    // Notifikasi aplikasi Android (Firebase Cloud Messaging). Berkas service account rahasia, di luar Git.
    'fcm' => [
        'credentials' => env('FCM_CREDENTIALS', storage_path('app/private/firebase/service-account.json')),
    ],

    // Bot Telegram (antarmuka tambahan untuk permintaan / kendala; lihat App\Telegram). Kosong = mati.
    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'secret' => env('TELEGRAM_WEBHOOK_SECRET'), // dikirim Telegram di header X-Telegram-Bot-Api-Secret-Token
        'username' => env('TELEGRAM_BOT_USERNAME'),
        'chat_id' => env('TELEGRAM_CHAT_ID'), // grup tujuan kartu permintaan / kendala baru; kosong = tanpa kartu otomatis
    ],

    // Rekap harian grup WhatsApp: log grup DITARIK dari Aizen (whatsapp:tarik). Token kosong = fitur mati.
    'aizen' => [
        'url' => rtrim((string) env('AIZEN_URL'), '/'),
        'token' => env('AIZEN_EXPORT_TOKEN'),
        // Arah sebaliknya (AIZEN membaca Checklist): rahasia HMAC untuk /api/v1/aizen/* (>= 32 huruf; kosong = mati).
        'secret' => env('AIZEN_API_SECRET'),
        // Pesan grup WhatsApp baru masuk ke Kendala / Permintaan resmi mulai tanggal ini (Y-m-d).
        'sync_from' => env('AIZEN_SYNC_FROM', '2026-11-01'),
        // Usulan AI untuk pesan yang aturan kata tidak yakin (Aizen /api/ekspor/pilah); bawaan mati.
        'ai' => (bool) env('AIZEN_AI_ENABLED', false),
    ],

    // Gateway mobile di Portal memanggil /api/v1/gateway/* atas nama pegawai (HMAC; >= 32 huruf; kosong = mati).
    'portal_gateway' => [
        'secret' => env('PORTAL_GATEWAY_SECRET'),
        // Alamat Portal untuk meminta push ke aplikasi HP (kosong = tidak dikirim). Rahasia sama dengan di atas.
        'url' => rtrim((string) env('PORTAL_NOTIFY_URL'), '/'),
    ],

    'sso' => [
        'enabled' => (bool) env('SSO_ENABLED', true),
        'portal_url' => rtrim((string) env('SSO_PORTAL_URL'), '/'),
        'client_id' => env('SSO_CLIENT_ID'),
        'client_secret' => env('SSO_CLIENT_SECRET'),
        // Seberapa sering (menit) sesi dicek ulang ke portal: akun nonaktif / akses dicabut / keluar dari portal.
        'check_minutes' => (int) env('SSO_CHECK_MINUTES', 5),
        // Username akun sistem di Portal (bukan pegawai absensi) yang boleh masuk lewat SSO, dipisah koma. Kosong = tidak ada.
        'system_accounts' => array_values(array_filter(array_map('trim', explode(',', mb_strtolower((string) env('SSO_SYSTEM_ACCOUNTS', '')))))),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
