<?php

namespace App\Console\Commands;

use App\Models\GuestRequest;
use App\Models\RoomIssue;
use App\Models\WhatsAppMessage;
use Illuminate\Console\Command;

/** Menghapus pesan grup WhatsApp dari rekap: bawaan hanya hasil impor manual (ID "impor-..."), --semua juga hasil tarikan Aizen. */
class WhatsAppPurge extends Command
{
    protected $signature = 'whatsapp:hapus {--semua : Hapus juga hasil tarikan Aizen} {--resmi : Hapus juga Permintaan tamu / Kendala resmi yang bersumber WhatsApp} {--ya : Tanpa konfirmasi}';

    protected $description = 'Hapus pesan grup WhatsApp hasil impor manual (atau semuanya) dari rekap';

    public function handle(): int
    {
        $query = WhatsAppMessage::query()->when(! $this->option('semua'), fn ($q) => $q->where('message_id', 'like', 'impor-%'));
        $count = $query->count();
        $official = $this->option('resmi') ? [GuestRequest::where('source', 'whatsapp'), RoomIssue::where('source', 'whatsapp')] : [];
        $officialCount = collect($official)->sum(fn ($q) => $q->count());
        if ($count + $officialCount === 0) {
            $this->line('Tidak ada pesan yang cocok.');

            return self::SUCCESS;
        }
        if (! $this->option('ya') && ! $this->confirm("Hapus {$count} pesan".($this->option('semua') ? ' (SEMUA, termasuk tarikan Aizen)' : ' hasil impor manual').($officialCount ? " dan {$officialCount} permintaan / kendala resmi bersumber WhatsApp" : '').'? Tidak bisa dibatalkan.')) {
            return self::FAILURE;
        }
        $query->delete();
        collect($official)->each->delete();
        $this->info("{$count} pesan dihapus".($officialCount ? ", {$officialCount} permintaan / kendala resmi dihapus" : '').'.');

        return self::SUCCESS;
    }
}
