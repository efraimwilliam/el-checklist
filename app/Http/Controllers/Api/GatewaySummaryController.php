<?php

namespace App\Http\Controllers\Api;

use App\Checklists\ChecklistService;
use App\Checklists\DashboardService;
use App\Http\Controllers\Controller;
use App\Models\Checklist;
use App\Models\Department;
use App\Models\GuestRequest;
use App\Models\Position;
use App\Models\RoomIssue;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Ringkasan HARI INI untuk HOD / GM / HR / Administrator di aplikasi mobile: angka yang sama dengan Dashboard web
 * (progres checklist per departemen) ditambah jumlah kendala dan permintaan tamu yang masih terbuka. Staff ditolak (403).
 * Cakupan departemen mengikuti hak akses akunnya (HOD hanya departemennya).
 */
class GatewaySummaryController extends Controller
{
    public function __invoke(Request $request, DashboardService $dashboard): JsonResponse
    {
        abort_unless(Gate::allows('view-checklists'), 403);
        $user = $request->user();
        $today = CarbonImmutable::today();
        $board = $dashboard->build($user, $today, $today);

        $issues = RoomIssue::visibleTo($user)->openWork()->selectRaw('status, priority, count(*) as total')->groupBy('status', 'priority')->get();
        $requests = GuestRequest::visibleTo($user)->where('status', '!=', GuestRequest::STATUS_DONE)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json([
            'date' => $today->toDateString(),
            'analytics' => $user->role->seesAllDepartments(),
            'checklist' => $board['kpi'],
            'departments' => collect($board['departments'])->map(fn (array $d) => [
                'id' => $d['id'],
                'name' => $d['name'],
                'positions_total' => $d['positions_total'],
                'positions_checked' => $d['positions_checked'],
                'state' => $d['state'],
                'score' => $d['score'],
                'pending' => $d['pending'],
            ])->values(),
            'top_pending' => array_slice($board['topPending'], 0, 5),
            'issues' => [
                'new' => (int) $issues->where('status', RoomIssue::STATUS_NEW)->sum('total'),
                'working' => (int) $issues->where('status', RoomIssue::STATUS_WORKING)->sum('total'),
                'pending' => (int) $issues->where('status', RoomIssue::STATUS_PENDING)->sum('total'),
                'urgent' => (int) $issues->where('priority', 'mendesak')->sum('total'),
            ],
            'requests' => [
                'new' => (int) ($requests[GuestRequest::STATUS_NEW] ?? 0),
                'claimed' => (int) ($requests[GuestRequest::STATUS_CLAIMED] ?? 0),
            ],
        ]);
    }

    /**
     * Rincian satu departemen hari ini: tiap jabatan yang punya tugas, dengan tugasnya dan statusnya (null = belum diisi).
     * Hanya melihat; departemen di luar hak akses ditolak (403).
     */
    public function department(Request $request, Department $department, ChecklistService $service): JsonResponse
    {
        abort_unless(Gate::allows('view-checklists') && $request->user()->canAccessDepartment($department->id), 403);
        $today = CarbonImmutable::today();
        $checklists = Checklist::with('items')->whereNull('employee_id')->where('department_id', $department->id)->whereDate('date', $today)->get()->keyBy('position_id');

        $positions = Position::where('department_id', $department->id)->where('is_active', true)->whereHas('tasks', fn ($q) => $q->where('is_active', true))
            ->orderBy('sort')->orderBy('name')->get()->map(function (Position $position) use ($checklists, $service) {
                $checklist = $checklists->get($position->id);
                $tasks = $checklist
                    ? $checklist->items->sortBy('sort')->map(fn ($i) => ['title' => $i->title, 'status' => $i->status?->value, 'note' => $i->note])->values()
                    : $service->positionTasks($position)->map(fn ($t) => ['title' => $t->title, 'status' => null, 'note' => null])->values();

                return [
                    'name' => $position->name,
                    'started' => (bool) $checklist,
                    'total' => $tasks->count(),
                    'done' => $tasks->where('status', 'done')->count(),
                    'tasks' => $tasks,
                ];
            })->values();

        return response()->json(['date' => $today->toDateString(), 'department' => ['id' => $department->id, 'name' => $department->name], 'positions' => $positions]);
    }
}
