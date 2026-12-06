<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Penilaian manusia atas bacaan otomatis satu pesan grup: dasar angka akurasi dan contoh berlabel (bahan kamus / pengklasifikasi).
        Schema::create('whatsapp_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_message_id')->unique()->constrained('whatsapp_messages')->cascadeOnDelete();
            $table->string('system_label', 12); // bacaan sistem saat dinilai
            $table->string('correct_label', 12); // jawaban benar menurut penilai
            $table->boolean('is_correct');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('system_label');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_reviews');
    }
};
