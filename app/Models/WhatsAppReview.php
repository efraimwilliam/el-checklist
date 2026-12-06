<?php

namespace App\Models;

use App\Reports\WhatsAppClassifier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Penilaian manusia atas bacaan otomatis satu pesan grup WhatsApp (Laporan > Grup WhatsApp > Akurasi). */
class WhatsAppReview extends Model
{
    protected $table = 'whatsapp_reviews';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_correct' => 'boolean'];
    }

    /** Pilihan jawaban benar (tanpa "unknown": penilai selalu memutuskan). 'chat' = bukan tugas / obrolan biasa. */
    public static function labels(): array
    {
        return ['kendala' => __('Kendala'), 'permintaan' => __('Permintaan tamu'), 'lost' => __('Barang tertinggal'), 'chronology' => __('Chronology Report'),
            'reply' => __('Balasan copy / done'), 'checkout' => __('Check-out'), 'info' => __('Info operasional'), 'chat' => __('Bukan tugas / obrolan biasa')];
    }

    /** Bacaan sistem untuk satu pesan, dalam kosakata labels() (+ 'unknown' = belum terbaca). */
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
        return self::labels()[$key] ?? WhatsAppClassifier::labels()[$key] ?? $key;
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WhatsAppMessage::class, 'whatsapp_message_id');
    }
}
