<?php

use App\Health\SystemHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Data pegawai mengikuti Sistem Absensi. Server perlu menjalankan "php artisan schedule:run" setiap menit.
Schedule::command('attendance:sync')->hourly()->withoutOverlapping();

// Checklist kosong yang ditinggalkan (tanpa satu pun isian) dibersihkan tiap hari.
Schedule::command('checklist:prune-empty')->dailyAt('03:00');

// Token aplikasi Android yang sudah kedaluwarsa.
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('03:10');

// Foto bukti yang melewati masa simpan (Pengaturan) dihapus tiap hari.
Schedule::command('checklist:prune-photos')->dailyAt('03:30')->withoutOverlapping();

// Pembuatan otomatis checklist harian per departemen (jam diatur HOD / HR / Administrator di halaman Isi checklist).
Schedule::command('checklist:auto-assign')->everyFiveMinutes()->withoutOverlapping();

// Ringkasan mingguan (7 hari sampai kemarin) setiap Senin pagi, WITA. Pengiriman email menunggu alamat GM.
Schedule::command('laporan:mingguan')->weeklyOn(1, '07:00')->timezone('Asia/Makassar')->withoutOverlapping();

// Log aplikasi yang sudah lewat masa simpan (config/audit.php) dihapus setiap malam.
Schedule::command('audit:prune')->dailyAt('03:40');

// Denyut penjadwal: halaman Kesehatan sistem memastikan "schedule:run" masih berjalan tiap menit.
Schedule::call(fn () => Cache::forever(SystemHealth::SCHEDULER_CACHE, now()->toIso8601String()))->everyMinute()->name('scheduler-heartbeat');

// Ringkasan harian untuk laporan bulanan (menghitung ulang 7 hari terakhir).
Schedule::command('laporan:snapshot')->dailyAt('03:50')->withoutOverlapping();

// Pengingat permintaan tamu yang belum diambil ke grup Telegram (15 / 30 menit).
// Bot Telegram dimatikan = tanpa token: jadwalnya tidak didaftarkan sama sekali.
if (filled(config('services.telegram.token'))) {
    Schedule::command('telegram:eskalasi')->everyMinute()->withoutOverlapping();
}

// Rekap grup WhatsApp: tarik log kemarin dari Aizen (mati bila AIZEN_EXPORT_TOKEN kosong).
Schedule::command('whatsapp:tarik')->dailyAt('00:30')->timezone('Asia/Makassar')->withoutOverlapping();
// Tarikan berkala hari ini (tiap 10 menit; batas Aizen 60 per jam), jadi Kendala / Permintaan dari grup masuk tanpa menunggu 00.30. Aman diulang.
Schedule::command('whatsapp:tarik', ['--hari-ini'])->everyTenMinutes()->withoutOverlapping();
// Yang sudah diambil tanpa kabar selesai: ditutup sistem (permintaan 24 jam, kendala 48 jam sesudah diambil).
Schedule::command('whatsapp:tutup-otomatis')->hourly()->withoutOverlapping();
// Kendala tiga hari tanpa kegiatan: ditandai perlu dicek manual (tidak dihitung belum selesai).
Schedule::command('kendala:tandai-cek')->hourly()->withoutOverlapping();
