<?php

namespace App\Console\Commands;

use App\Models\GuestRequest;
use App\Models\RoomIssue;
use Illuminate\Console\Command;

/**
 * Menutup Permintaan / Kendala dari grup WhatsApp yang sudah diambil tapi tidak pernah dikabarkan selesai (AUTO_CLOSE_HOURS sesudah diambil).
 * Ditandai completion = auto ("Selesai otomatis (sistem)"), jamnya tidak dihitung di durasi. Kendala Pending dan yang belum diambil tidak disentuh.
 */
class WhatsAppAutoClose extends Command
{
    protected $signature = 'whatsapp:tutup-otomatis';

    protected $description = 'Tutup permintaan / kendala WhatsApp yang sudah diambil lama tanpa kabar selesai';

    public function handle(): int
    {
        $closed = 0;
        foreach ([GuestRequest::class, RoomIssue::class] as $model) {
            $model::where('source', 'whatsapp')->where('status', $model::CLAIMED_STATUS)->whereNotNull('claimed_at')
                ->where('claimed_at', '<=', now()->subHours($model::AUTO_CLOSE_HOURS))
                ->each(function ($record) use ($model, &$closed) {
                    $record->forceFill(['status' => $model::STATUS_DONE, 'completion' => 'auto', 'completer_name' => null, 'completed_by' => null,
                        'completed_at' => $record->claimed_at->copy()->addHours($model::AUTO_CLOSE_HOURS)])->save();
                    $closed++;
                });
        }
        $this->info("{$closed} permintaan / kendala ditutup otomatis.");

        return self::SUCCESS;
    }
}
