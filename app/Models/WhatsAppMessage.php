<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu pesan grup WhatsApp dari Aizen (lihat App\Reports\WhatsAppRecap). Isi pesan = data tak tepercaya. */
class WhatsAppMessage extends Model
{
    protected $table = 'whatsapp_messages';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['aliases' => 'array', 'date' => 'date', 'sent_at' => 'datetime', 'claimed_at' => 'datetime', 'done_at' => 'datetime', 'guessed' => 'boolean', 'needs_review' => 'boolean', 'dismissed_at' => 'datetime', 'ai_at' => 'datetime', 'ai_confidence' => 'float'];
    }

    public function review(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(WhatsAppReview::class, 'whatsapp_message_id');
    }
}
