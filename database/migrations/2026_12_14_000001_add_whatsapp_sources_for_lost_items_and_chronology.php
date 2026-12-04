<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pesan grup non-tugas dipilah (whatsapp_messages.category); barang tertinggal dan Chronology Report dari grup disalin ke tabel resmi
        // dengan source_ref (kunci anti-ganda, sama seperti permintaan / kendala) dan nama pelapor sebagai teks.
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('category', 12)->nullable()->after('kind');
            $table->index(['date', 'category']);
        });
        Schema::table('lost_items', function (Blueprint $table) {
            $table->string('source_ref', 60)->nullable()->unique();
            $table->string('reporter_name', 120)->nullable();
        });
        Schema::table('chronology_reports', function (Blueprint $table) {
            $table->string('source', 10)->default('form');
            $table->string('source_ref', 60)->nullable()->unique();
            $table->string('reporter_name', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('chronology_reports', fn (Blueprint $table) => $table->dropColumn(['source', 'source_ref', 'reporter_name']));
        Schema::table('lost_items', fn (Blueprint $table) => $table->dropColumn(['source_ref', 'reporter_name']));
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropIndex(['date', 'category']);
            $table->dropColumn('category');
        });
    }
};
