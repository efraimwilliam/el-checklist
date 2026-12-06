<?php

namespace App\Console\Commands;

use App\Models\ChronologyReport;
use App\Models\GuestRequest;
use App\Models\LostItem;
use App\Models\RoomIssuePhoto;
use App\Models\RoomIssue;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppPhoto;
use Illuminate\Support\Facades\Storage;
use Illuminate\Console\Command;

/** Menghapus pesan grup WhatsApp dari rekap: bawaan hanya hasil impor manual (ID "impor-..."), --semua juga hasil tarikan Aizen. */
class WhatsAppPurge extends Command
{
    protected $signature = 'whatsapp:hapus {--semua : Hapus juga hasil tarikan Aizen} {--resmi : Hapus juga Permintaan tamu / Kendala / Barang tertinggal / draft Chronology resmi yang bersumber WhatsApp, beserta foto grupnya} {--ya : Tanpa konfirmasi}';

    protected $description = 'Hapus pesan grup WhatsApp hasil impor manual (atau semuanya) dari rekap';

    public function handle(): int
    {
        $query = WhatsAppMessage::query()->when(! $this->option('semua'), fn ($q) => $q->where('message_id', 'like', 'impor-%'));
        $count = $query->count();
        $official = $this->option('resmi') ? [GuestRequest::where('source', 'whatsapp'), RoomIssue::where('source', 'whatsapp'), LostItem::where('source', 'whatsapp'), ChronologyReport::where('source', 'whatsapp')] : [];
        $officialCount = collect($official)->sum(fn ($q) => $q->count());
        if ($count + $officialCount === 0) {
            $this->line('Tidak ada pesan yang cocok.');

            return self::SUCCESS;
        }
        if (! $this->option('ya') && ! $this->confirm("Hapus {$count} pesan".($this->option('semua') ? ' (SEMUA, termasuk tarikan Aizen)' : ' hasil impor manual').($officialCount ? " dan {$officialCount} permintaan / kendala resmi bersumber WhatsApp" : '').'? Tidak bisa dibatalkan.')) {
            return self::FAILURE;
        }
        if ($this->option('resmi')) {
            // Berkas foto ikut dihapus (baris basis data hilang lewat cascade, berkasnya tidak); foto grup diunduh ulang dari Aizen saat tarik ulang.
            $disk = Storage::disk(config('checklist.photos.disk'));
            RoomIssuePhoto::whereIn('room_issue_update_id', \App\Models\RoomIssueUpdate::whereIn('room_issue_id', RoomIssue::where('source', 'whatsapp')->select('id'))->select('id'))->pluck('path')->each(fn ($path) => $disk->delete($path));
            LostItem::where('source', 'whatsapp')->whereNotNull('photo_path')->pluck('photo_path')->each(fn ($path) => $disk->delete($path));
            WhatsAppPhoto::whereNotNull('path')->pluck('path')->each(fn ($path) => $disk->delete($path));
            WhatsAppPhoto::query()->delete();
        }
        $query->delete();
        collect($official)->each->delete();
        $this->info("{$count} pesan dihapus".($officialCount ? ", {$officialCount} permintaan / kendala resmi dihapus" : '').'.');

        return self::SUCCESS;
    }
}
