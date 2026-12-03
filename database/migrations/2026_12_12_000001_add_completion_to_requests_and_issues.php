<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cara selesai bila BUKAN dikonfirmasi pelakunya: 'manual' = ditandai atasan tanpa konfirmasi grup, 'auto' = ditutup sistem
        // karena sudah diambil lama tanpa kabar. Kosong = selesai biasa (dikonfirmasi). Jamnya tidak dipakai di perhitungan durasi.
        foreach (['guest_requests', 'room_issues'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->string('completion', 10)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['guest_requests', 'room_issues'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('completion'));
        }
    }
};
