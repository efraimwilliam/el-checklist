<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kolom `a` dari Aizen: ID lain yang dirujuk balasan (mis. ID induk album foto), supaya "Done" pada album tetap terpasang ke tugasnya.
        Schema::table('whatsapp_messages', fn (Blueprint $table) => $table->json('aliases')->nullable()->after('reply_to'));
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', fn (Blueprint $table) => $table->dropColumn('aliases'));
    }
};
