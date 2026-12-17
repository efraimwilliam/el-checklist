<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Usulan AI (Aizen /api/ekspor/pilah) untuk pesan yang tidak yakin dibaca aturan; hanya usulan sampai dinilai manusia (ai_verdict).
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('ai_kind', 20)->nullable()->after('needs_review');
            $table->string('ai_category', 60)->nullable()->after('ai_kind');
            $table->string('ai_room', 20)->nullable()->after('ai_category');
            $table->decimal('ai_confidence', 3, 2)->nullable()->after('ai_room');
            $table->string('ai_reason', 160)->nullable()->after('ai_confidence');
            $table->timestamp('ai_at')->nullable()->after('ai_reason');
            $table->string('ai_verdict', 10)->nullable()->after('ai_at');
            $table->foreignId('ai_reviewed_by')->nullable()->after('ai_verdict')->constrained('users')->nullOnDelete();
            $table->index(['ai_at', 'ai_verdict']);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_reviewed_by');
            $table->dropIndex(['ai_at', 'ai_verdict']);
            $table->dropColumn(['ai_kind', 'ai_category', 'ai_room', 'ai_confidence', 'ai_reason', 'ai_at', 'ai_verdict']);
        });
    }
};
