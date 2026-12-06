<?php

namespace App\Models;

use App\Reports\WhatsAppClassifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Penilaian manusia atas bacaan otomatis satu pesan grup WhatsApp (Laporan > Grup WhatsApp > Akurasi pembacaan pesan). */
class WhatsAppReview extends Model
{
    protected $table = 'whatsapp_reviews';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_correct' => 'boolean'];
    }

    /** Penilaian satu ketukan (correct_label): benar, bukan_tugas (data resmi dihapus), salah_jenis (mis. kendala tercatat sebagai permintaan). */
    public static function verdicts(): array
    {
        return ['benar' => __('Benar'), 'bukan_tugas' => __('Bukan tugas'), 'salah_jenis' => __('Salah jenis')];
    }

    /** Bacaan sistem untuk satu pesan: kendala / permintaan / kategori WhatsAppClassifier (lost, ...). */
    public static function systemLabel(WhatsAppMessage $message): string
    {
        return match (true) {
            $message->kind === 'issue' => 'kendala',
            $message->kind === 'request' => 'permintaan',
            default => $message->category ?: 'unknown',
        };
    }

    public static function labelName(string $key): string
    {
        return ['kendala' => __('Kendala'), 'permintaan' => __('Permintaan tamu')][$key] ?? self::verdicts()[$key] ?? WhatsAppClassifier::labels()[$key] ?? $key;
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'whatsapp_message_id');
    }
}
