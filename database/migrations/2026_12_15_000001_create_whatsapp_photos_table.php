<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Jenis media pesan dari Aizen (kolom `u`: foto, video, ...), hanya untuk dihitung.
        Schema::table('whatsapp_messages', fn (Blueprint $table) => $table->string('media', 10)->nullable()->after('body'));

        // Foto grup WhatsApp (kontrak AIZEN-Ekspor-Foto-Checklist.md): satu baris per foto di daftar `f`; diunduh hanya bila terkait tugas
        // (status new -> pending / ignored -> ok / failed / skipped). target_message_id = pesan tugas / barang tertinggal tempat foto dipasang.
        Schema::create('whatsapp_photos', function (Blueprint $table) {
            $table->id();
            $table->string('group_id', 100);
            $table->string('message_id', 100);
            $table->string('remote_id', 32);
            $table->date('date');
            $table->dateTime('sent_at');
            $table->unsignedInteger('bytes')->default(0);
            $table->string('role', 8)->nullable(); // task | reply | lost
            $table->unsignedBigInteger('target_message_id')->nullable();
            $table->string('status', 8)->default('new');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('error', 120)->nullable();
            $table->string('path')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->timestamp('attached_at')->nullable();
            $table->timestamps();
            $table->unique(['group_id', 'remote_id']);
            $table->index(['status', 'sent_at']);
            $table->index('target_message_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_photos');
        Schema::table('whatsapp_messages', fn (Blueprint $table) => $table->dropColumn('media'));
    }
};
