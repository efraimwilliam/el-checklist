<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Video pendek dari grup memakai tabel yang sama dengan foto (aturan keterkaitan, status, dan masa simpan sama).
        Schema::table('whatsapp_photos', function (Blueprint $table) {
            $table->string('kind', 5)->default('photo')->after('remote_id'); // photo | video
            $table->unsignedTinyInteger('seconds')->nullable()->after('bytes');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_photos', fn (Blueprint $table) => $table->dropColumn(['kind', 'seconds']));
    }
};
