<?php

namespace App\Console\Commands;

use App\Models\RoomIssue;
use Illuminate\Console\Command;

/**
 * Kendala belum selesai yang tiga hari tanpa kegiatan (tidak ada catatan dan tidak ada perubahan) ditandai "perlu dicek manual".
 * Tanda hilang otomatis saat ada kegiatan lagi (catatan, status, atau pengambilan), lihat RoomIssue::booted dan RoomIssueUpdate::booted.
 */
class MarkStaleRoomIssues extends Command
{
    protected $signature = 'kendala:tandai-cek';

    protected $description = 'Tandai kendala yang tiga hari tanpa kegiatan sebagai perlu dicek manual';

    public function handle(): int
    {
        $cut = now()->subDays(RoomIssue::STALE_DAYS);
        $count = RoomIssue::where('status', '!=', RoomIssue::STATUS_DONE)->whereNull('needs_check_at')
            ->where('updated_at', '<', $cut)
            ->whereDoesntHave('updates', fn ($q) => $q->where('created_at', '>=', $cut))
            ->update(['needs_check_at' => now()]);

        $this->info($count.' kendala ditandai perlu dicek manual.');

        return self::SUCCESS;
    }
}
