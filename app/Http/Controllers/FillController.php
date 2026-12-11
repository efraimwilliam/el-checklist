<?php

namespace App\Http\Controllers;

use App\Attendance\AttendanceApiService;
use App\Attendance\AttendanceUnavailable;
use App\Checklists\ChecklistService;
use App\Checklists\ChecklistSettings;
use App\Checklists\TeamBoard;
use App\Enums\Role;
use App\Models\Checklist;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Throwable;

/**
 * Memulai checklist harian: pilih jabatan, tanggal (boleh mundur, tidak ke depan) dan staff dari data Absensi, lalu "Mulai checklist" membuka
 * halaman kartu / daftar tempat tiap tugas tersimpan otomatis. HOD mengisi untuk staff di departemennya; HR / Administrator untuk semua
 * departemen; staff berakun hanya untuk dirinya sendiri. Memulai staff + jabatan + tanggal yang sudah ada membuka yang lama (tidak ganda).
 */
class FillController extends Controller
{
    public function __construct(private ChecklistService $service) {}

    public function today(): RedirectResponse
    {
        return redirect()->route('fill.create');
    }

    /** Menu "Isi checklist": HOD / HR / Administrator mengisi checklist harian yang sudah dibuat. Staff melihat checklistnya sendiri. */
    public function create(Request $request, AttendanceApiService $attendance): View
    {
        return $request->user()->role === Role::Staff ? $this->board($request, $attendance, 'fill') : $this->positionBoard($request);
    }

    /** Menu lama "Atur checklist": checklist kini per jabatan dan dibuat sendiri, jadi cukup satu papan Isi checklist. */
    public function assign(Request $request): RedirectResponse
    {
        return redirect()->route('fill.create', $request->only('date', 'department'));
    }

    /**
     * Papan "Checklist hari ini" (HOD / supervisor / HR / Administrator): satu kartu per jabatan aktif yang punya tugas di departemen itu.
     * Kartu yang checklistnya belum dibuat (jam otomatis belum tiba) dibuatkan saat diketuk.
     */
    private function positionBoard(Request $request): View
    {
        Gate::authorize('fill-checklists');
        $user = $request->user();
        $today = CarbonImmutable::today();
        $date = $this->date($request->query('date')) ?? $today;
        if ($date->gt($today)) {
            $date = $today;
        }
        $allowedIds = $user->accessibleDepartmentIds();
        $departments = Department::where('is_active', true)->when($allowedIds !== null, fn ($q) => $q->whereIn('id', $allowedIds))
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
            $day = Checklist::with('items.parameters', 'items.photos', 'filler.employee')->whereNull('employee_id')
                ->where('department_id', $department->id)->whereDate('date', $date)->get()->keyBy('position_id');
            $cards = $positions->map(function (Position $position) use ($day) {
                $checklist = $day->get($position->id);
                $total = $checklist?->items->count() ?? $position->active_tasks_count;
                $filled = $checklist?->answeredCount() ?? 0;

                return [
                    'position' => $position,
                    'checklist' => $checklist,
                    'total' => $total,
                    'filled' => $filled,
                    'state' => match (true) {
                        ! $checklist || $filled === 0 => 'empty',
                        $checklist->isComplete() => 'complete',
                        default => 'partial',
                    },
                ];
            })->values();
        }

        return view('checklists.positions', compact('departments', 'department', 'cards', 'date', 'today'));
    }

    /** Membuka (atau membuat) checklist jabatan + tanggal itu, lalu langsung ke halaman isi. */
    public function startPosition(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'position' => ['required', 'integer', 'exists:positions,id'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::today()->toDateString()],
        ]);
        $position = Position::findOrFail($data['position']);
        Gate::authorize('fillPosition', [Checklist::class, $position]);

        $checklist = $this->service->startForPosition($position, CarbonImmutable::parse($data['date']), $request->user());

        return redirect()->route('checklists.fill', $checklist);
    }

    private function board(Request $request, AttendanceApiService $attendance, string $menu): View
    {
        Gate::authorize('fill-checklists');
        $user = $request->user();
        $today = CarbonImmutable::today();
        $date = $this->date($request->query('date')) ?? $today;
        $staffMode = $user->role === Role::Staff;
        $mode = $staffMode ? 'fill' : $menu;
        $allowedIds = $staffMode ? [] : $user->accessibleDepartmentIds();

        if ($staffMode) {
            $employee = $user->employee;
            $position = $employee->checklistPosition ?? $user->position;
            $departments = collect();
            $department = $employee->department;
            $positions = collect();
            $employees = collect();
        } else {
            $departments = Department::where('is_active', true)->when($allowedIds !== null, fn ($q) => $q->whereIn('id', $allowedIds))->orderBy('sort')->orderBy('name')->get();
            $department = $departments->firstWhere('id', (int) $request->query('department'))
                ?? $departments->firstWhere('id', $user->employee?->department_id)
                ?? $departments->first();
            $positions = $department
                ? Position::where('department_id', $department->id)->where('is_active', true)
                    ->withCount(['tasks as active_tasks_count' => fn ($q) => $q->where('is_active', true)])
                    ->orderBy('sort')->orderBy('name')->get()->filter(fn (Position $p) => $p->active_tasks_count > 0)->values()
                : collect();
            $employees = $department ? Employee::where('department_id', $department->id)->where('is_active', true)->orderBy('name')->get() : collect();
            $position = $positions->firstWhere('id', (int) $request->query('position'));
            $employee = $employees->firstWhere('id', (int) $request->query('employee'));
        }

        $problem = $staffMode && ! Gate::allows('fill', [Checklist::class, $employee, $position ?? new Position])
            ? __('Jabatan checklist Anda belum diatur atau tidak sesuai departemen Anda, jadi daftar tugas belum bisa dibuat. Hubungi HR atau Administrator.')
            : null;

        // Papan tim (HOD / HR / Administrator): setiap staff aktif departemen ini pada tanggal terpilih beserta checklistnya,
        // supaya atasan cukup mengetuk nama staff untuk mulai / melanjutkan.
        // Jadwal Absensi untuk tanggal ini: staff tanpa jadwal (kosong / belum diisi) tidak bisa dibuatkan checklist, jadi ditandai.
        // Gagal membaca Absensi = tidak ada yang ditandai (dan pesannya ditampilkan), supaya tidak salah menonaktifkan staff.
        $schedules = null;
        $scheduleProblem = null;
        if (! $staffMode && $department) {
            try {
                $schedules = $attendance->schedules($date);
            } catch (AttendanceUnavailable $unavailable) {
                $scheduleProblem = $unavailable->getMessage();
            }
        }

        $board = ! $staffMode && $department ? app(TeamBoard::class)->rows($user, $employees, $department, $date, $schedules) : collect();

        // Checklist yang belum lengkap (dibuatkan sekaligus atau tersimpan setengah jalan) supaya mudah dilanjutkan:
        // staff melihat miliknya, HOD / HR / Administrator melihat milik departemen yang boleh mereka akses
        // (yang sudah tampil di papan tim, yaitu departemen + tanggal terpilih, tidak diulang).
        $resume = ($mode === 'assign' ? collect() : Checklist::with(['items', 'employee'])->where('status', 'saved')->whereDate('date', '>=', $today->subDays(7))
            ->when($staffMode, fn ($q) => $q->where('employee_id', $user->employee_id), fn ($q) => $q->when($allowedIds !== null, fn ($q) => $q->whereIn('department_id', $allowedIds)))
            ->latest('date')->latest('id')->limit(60)->get()->reject(fn (Checklist $c) => $c->isComplete())
            ->reject(fn (Checklist $c) => ! $staffMode && $c->department_id === $department?->id && $c->date->isSameDay($date))->take(30));

        // Popup "Assign": tugas bawaan pegawai (Atur tugas) dan jabatan lain di departemen yang sama.
        $planData = [];
        if ($mode === 'assign' && $department) {
            $deptPositions = Position::where('department_id', $department->id)->where('is_active', true)
                ->with(['tasks' => fn ($q) => $q->where('is_active', true)->orderBy('sort')->orderBy('id')])
                ->orderBy('sort')->orderBy('name')->get()->filter(fn (Position $p) => $p->tasks->isNotEmpty())->values();
            foreach ($board as $row) {
                $e = $row['employee'];
                if ($row['state'] !== 'none' || ! $row['canStart'] || ! $e->checklistPosition) {
                    continue;
                }
                $own = $e->checklistPosition;
                $defaults = $this->service->tasksFor($e, $own)->pluck('id')->all();
                $planData[$e->id] = [
                    'name' => $e->name,
                    'date' => $date->translatedFormat('l, d M Y'),
                    'position' => $own->id,
                    'positions' => $deptPositions->map(fn (Position $p) => [
                        'id' => $p->id,
                        'name' => $p->name,
                        'tasks' => $p->tasks->map(fn ($task) => [
                            'id' => $task->id,
                            'title' => $task->title,
                            'section' => $task->section,
                            'default' => in_array($task->id, $defaults, true),
                            'checked' => $p->id === $own->id ? in_array($task->id, $defaults, true) : true,
                        ])->values(),
                    ])->values(),
                ];
            }
        }

        // Rencana tugas hari berikutnya untuk staff: hanya catatan (belum tentu fix), tidak mengubah apa pun.
        $upcoming = $staffMode
            ? Checklist::with('items')->where('employee_id', $user->employee_id)->whereDate('date', '>', $today)->orderBy('date')->orderBy('id')->limit(40)->get()
            : collect();

        return view('checklists.fill', [
            'staffMode' => $staffMode,
            'upcoming' => $upcoming,
            'futureFill' => app(ChecklistSettings::class)->futureFillAllowed(),
            'mode' => $mode,
            'indexRoute' => $mode === 'assign' ? 'fill.assign' : 'fill.create',
            'departments' => $departments,
            'department' => $department,
            'positions' => $positions,
            'employees' => $employees,
            'employee' => $employee,
            'position' => $position,
            'date' => $date,
            'today' => $today,
            'problem' => $problem,
            'resume' => $resume,
            'board' => $board,
            'removableTotal' => $board->sum(fn (array $row) => count($row['removable_ids'])),
            'planData' => $planData,
            'scheduleProblem' => $scheduleProblem,
            'summary' => session('assign_summary'),
        ]);
    }

    public function start(Request $request): RedirectResponse|JsonResponse
    {
        Gate::authorize('fill-checklists');
        $data = $request->validate([
            'position' => ['required', 'integer', 'exists:positions,id'],
            'employee' => ['required', 'integer', 'exists:employees,id'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::today()->addDays(ChecklistSettings::MAX_DAYS_AHEAD)->toDateString()],
        ], ['date.before_or_equal' => __('Tanggal terlalu jauh ke depan (maksimal :n hari).', ['n' => ChecklistSettings::MAX_DAYS_AHEAD])]);
        $employee = Employee::findOrFail($data['employee']);
        $position = Position::findOrFail($data['position']);
        Gate::authorize('fill', [Checklist::class, $employee, $position]);

        $date = CarbonImmutable::parse($data['date']);
        $existing = $this->service->find($employee, $position, $date);
        if ($existing && ! Gate::allows('update', $existing)) {
            if ($request->is('api/*')) {
                return response()->json(['id' => $existing->id, 'message' => __('Checklist ini sudah direview dan terkunci. Perubahan hanya lewat HR.')], 409);
            }

            return redirect()->route('checklists.show', $existing)->with('status', __('Checklist ini sudah direview dan terkunci. Perubahan hanya lewat HR.'));
        }

        $checklist = $existing ?? $this->service->start($employee, $position, $date, $request->user(), $request->user()->role === Role::Staff ? null : $request->user()->name());

        // Aplikasi Android: id checklist untuk dibuka di layar isi.
        return $request->is('api/*') ? response()->json(['id' => $checklist->id]) : redirect()->route('checklists.fill', $checklist);
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? CarbonImmutable::createFromFormat('Y-m-d', $value)->startOfDay() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
