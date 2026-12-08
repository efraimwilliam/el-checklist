<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kendala yang tiga hari tanpa kegiatan: ditandai "perlu dicek manual" dan tidak dihitung belum selesai (sampai ada kegiatan lagi).
        Schema::table('room_issues', fn (Blueprint $table) => $table->timestamp('needs_check_at')->nullable()->after('completed_by'));
    }

    public function down(): void
    {
        Schema::table('room_issues', fn (Blueprint $table) => $table->dropColumn('needs_check_at'));
    }
};
