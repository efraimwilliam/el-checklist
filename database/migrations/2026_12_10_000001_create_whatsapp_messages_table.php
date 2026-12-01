<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Log grup WhatsApp yang ditarik dari Aizen (whatsapp:tarik) + hasil bacaannya. Sengaja terpisah dari guest_requests /
        // room_issues: hook `created` di sana mengirim kartu Telegram dan push HP.
        Schema::create('whatsapp_messages', function (Blueprint $t) {
            $t->id();
            $t->string('group_id', 100);
            $t->string('group_label', 120)->nullable();
            $t->string('message_id', 100);
            $t->string('reply_to', 100)->nullable();
            $t->date('date');
            $t->dateTime('sent_at');
            $t->string('sender', 120)->nullable();
            $t->text('body');
            // Hasil bacaan (dihitung ulang tiap tarikan): request | issue, kamar, ringkasan.
            $t->string('kind', 10)->nullable();
            $t->string('room', 10)->nullable();
            $t->string('summary', 200)->nullable();
            $t->string('claimed_by', 120)->nullable();
            $t->dateTime('claimed_at')->nullable();
            $t->string('done_by', 120)->nullable();
            $t->dateTime('done_at')->nullable();
            $t->boolean('guessed')->default(false); // ambil / selesai dicocokkan dari nomor kamar, bukan dari reply
            $t->timestamps();
            $t->unique(['group_id', 'message_id']);
            $t->index(['date', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
    }
};
