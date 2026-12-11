<?php

namespace App\Console\Commands;

use App\Checklists\BulkAssignService;
use App\Models\Department;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Pembuatan otomatis checklist harian. Dijalankan tiap 5 menit; tiap departemen yang jam otomatisnya (WITA) sudah lewat dan belum
 * dijalankan hari ini dibuatkan checklistnya. Satu checklist per jabatan aktif yang punya tugas.
 */
class AutoAssignChecklists extends Command
{
    protected $signature = 'checklist:auto-assign';

    protected $description = 'Buatkan checklist hari ini untuk departemen yang jam otomatisnya sudah tiba';

    public function handle(BulkAssignService $service): int
    {
        $today = CarbonImmutable::today();
        $now = now()->format('H:i');

        $due = Department::where('is_active', true)->whereNotNull('auto_assign_at')
            ->where(fn ($q) => $q->whereNull('auto_assigned_on')->orWhereDate('auto_assigned_on', '<', $today))
            ->get()->filter(fn (Department $department) => substr((string) $department->auto_assign_at, 0, 5) <= $now);

        foreach ($due as $department) {
            $summary = $service->run([$department->id], $today, null);
            $department->update(['auto_assigned_on' => $today]);
            $this->info("{$department->name}: {$summary['created']} dibuat, {$summary['existing']} sudah ada.");
        }

        return self::SUCCESS;
    }
}
