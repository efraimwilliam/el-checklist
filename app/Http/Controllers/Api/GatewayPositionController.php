<?php

namespace App\Http\Controllers\Api;

use App\Checklists\ChecklistService;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Checklist;
use App\Models\Department;
use App\Models\Position;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Checklist PER JABATAN untuk aplikasi mobile (HOD / supervisor / HR / Administrator), sama dengan papan "Checklist hari ini" di web.
 * Staff memakai checklist miliknya sendiri lewat /checklists, jadi di sini ditolak (403). Mengisi tugasnya memakai rute checklist yang sudah ada.
 */
class GatewayPositionController extends Controller
{
    public function __construct(private ChecklistService $service) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(Gate::allows('fill-checklists') && $user->role !== Role::Staff, 403);

        $today = CarbonImmutable::today();
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('date', '')) ? CarbonImmutable::parse($request->query('date')) : $today;
        $allowed = $user->accessibleDepartmentIds();
        $departments = Department::where('is_active', true)->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))
            ->whereHas('positions', fn ($q) => $q->where('is_active', true)->whereHas('tasks', fn ($t) => $t->where('is_active', true)))
            ->orderBy('sort')->orderBy('name')->get();
        $department = $departments->firstWhere('id', (int) $request->query('department'))
            ?? $departments->firstWhere('id', $user->employee?->department_id)
            ?? $departments->first();

        $cards = collect();
        if ($department) {
            $positions = Position::where('department_id', $department->id)->where('is_active', true)
                ->withCount(['tasks as active_tasks_count' => fn ($q) => $q->where('is_active', true)])
                ->orderBy('sort')->orderBy('name')->get()->filter(fn (Position $p) => $p->active_tasks_count > 0);
            $existing = Checklist::with('items')->whereNull('employee_id')->where('department_id', $department->id)
                ->whereDate('date', $day)->get()->keyBy('position_id');
            $cards = $positions->map(function (Position $position) use ($existing) {
                $checklist = $existing->get($position->id);

                return [
                    'position_id' => $position->id,
                    'name' => $position->name,
                    'checklist_id' => $checklist?->id,
                    'total' => $checklist?->items->count() ?? $position->active_tasks_count,
                    'filled' => $checklist?->answeredCount() ?? 0,
                    'complete' => (bool) $checklist?->isComplete(),
                ];
            })->values();
        }

        return response()->json([
            'date' => $day->toDateString(),
            'can_start' => $day->lte($today),
            'departments' => $departments->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values(),
            'department' => $department?->id,
            'cards' => $cards,
        ]);
    }

    /** Membuka (atau membuat) checklist jabatan + tanggal itu; tugasnya lalu dimuat lewat /checklists/{id}. */
    public function start(Request $request): JsonResponse
    {
        $data = $request->validate([
            'position' => ['required', 'integer', 'exists:positions,id'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::today()->toDateString()],
        ], ['date.before_or_equal' => __('Checklist hari yang akan datang belum bisa dibuka.')]);
        $position = Position::findOrFail($data['position']);
        Gate::authorize('fillPosition', [Checklist::class, $position]);

        $checklist = $this->service->startForPosition($position, CarbonImmutable::parse($data['date']), $request->user());

        return response()->json(['id' => $checklist->id, 'position' => $checklist->position_name, 'date' => $checklist->date->toDateString()]);
    }
}
