<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Foto dari grup WhatsApp (lihat App\Reports\WhatsAppPhotos). Berkas privat; dilayani lewat rute ber-otorisasi. */
class WhatsAppPhoto extends Model
{
    protected $table = 'whatsapp_photos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date', 'sent_at' => 'datetime', 'attached_at' => 'datetime'];
    }
}
