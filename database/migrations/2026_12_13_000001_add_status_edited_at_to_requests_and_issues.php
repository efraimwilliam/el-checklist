<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Status diubah tangan (Laporan > Grup WhatsApp > Ubah status): sinkron ulang dari grup tidak boleh menimpanya.
        foreach (['guest_requests', 'room_issues'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->timestamp('status_edited_at')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['guest_requests', 'room_issues'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('status_edited_at'));
        }
    }
};
