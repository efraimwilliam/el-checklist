<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Baris yang dibuat dari grup WhatsApp: pelaku hanya dikenal lewat nama di pesan (bukan akun), dan source_ref menjaga agar tarik / impor ulang tidak menggandakan.
        foreach (['guest_requests', 'room_issues'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('source_ref', 60)->nullable()->unique();
                $table->string('reporter_name', 120)->nullable();
                $table->string('claimer_name', 120)->nullable();
                $table->string('completer_name', 120)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['guest_requests', 'room_issues'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['source_ref', 'reporter_name', 'claimer_name', 'completer_name']);
            });
        }
    }
};
