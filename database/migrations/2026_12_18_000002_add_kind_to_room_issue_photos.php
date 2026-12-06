<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Video pendek dari grup WhatsApp ikut riwayat kendala (berkas .mp4); foto tetap default.
        Schema::table('room_issue_photos', fn (Blueprint $table) => $table->string('kind', 5)->default('photo')->after('path'));
    }

    public function down(): void
    {
        Schema::table('room_issue_photos', fn (Blueprint $table) => $table->dropColumn('kind'));
    }
};
