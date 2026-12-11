<?php

namespace App\Checklists;

use App\Models\Position;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Membuatkan checklist kosong sekaligus: satu per jabatan per hari (diisi HOD / supervisor / Administrator, bukan staff).
 * Aman dijalankan berulang: yang sudah ada tidak dibuat ganda. Checklist yang dibuatkan ditandai (assigned_at) dan tidak dibersihkan walau kosong.
 */
class BulkAssignService
{
    public function __construct(private ChecklistService $checklists) {}

    /**
     * Checklist per jabatan: satu checklist untuk setiap jabatan aktif yang punya tugas di departemen itu. Tidak membaca Absensi.
     *
     * @param  list<int>  $departmentIds
     * @return array{date: string, created: int, existing: int}
     */
    public function run(array $departmentIds, CarbonImmutable $date, ?User $by): array
    {
        $summary = ['date' => $date->toDateString(), 'created' => 0, 'existing' => 0];
        $positions = Position::whereIn('department_id', $departmentIds)->where('is_active', true)
            ->whereHas('tasks', fn ($q) => $q->where('is_active', true))->orderBy('sort')->orderBy('name')->get();
        foreach ($positions as $position) {
            if ($this->checklists->findForPosition($position, $date)) {
                $summary['existing']++;
            } else {
                $this->checklists->startForPosition($position, $date, $by);
                $summary['created']++;
            }
        }

        return $summary;
    }
}
