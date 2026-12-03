<?php

namespace App\Console\Commands;

use App\Models\WhatsAppMessage;
use Illuminate\Console\Command;

/** Menghapus pesan grup WhatsApp dari rekap: bawaan hanya hasil impor manual (ID "impor-..."), --semua juga hasil tarikan Aizen. */
class WhatsAppPurge extends Command
{
    protected $signature = 'whatsapp:hapus {--semua : Hapus juga hasil tarikan Aizen} {--ya : Tanpa konfirmasi}';

    protected $description = 'Hapus pesan grup WhatsApp hasil impor manual (atau semuanya) dari rekap';

    public function handle(): int
    {
        $query = WhatsAppMessage::query()->when(! $this->option('semua'), fn ($q) => $q->where('message_id', 'like', 'impor-%'));
        $count = $query->count();
        if ($count === 0) {
            $this->line('Tidak ada pesan yang cocok.');

            return self::SUCCESS;
        }
        if (! $this->option('ya') && ! $this->confirm("Hapus {$count} pesan".($this->option('semua') ? ' (SEMUA, termasuk tarikan Aizen)' : ' hasil impor manual').'? Tidak bisa dibatalkan.')) {
            return self::FAILURE;
        }
        $query->delete();
        $this->info("{$count} pesan dihapus.");

        return self::SUCCESS;
    }
}
