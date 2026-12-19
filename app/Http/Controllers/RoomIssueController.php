<?php

namespace App\Http\Controllers;

use App\Audit\AuditLogger;
use App\Chat\ChatPoster;
use App\Models\ChatThread;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GuestRequest;
use App\Models\IssueCategory;
use App\Models\Position;
use App\Models\Room;
use App\Models\RoomIssue;
use App\Models\RoomIssuePhoto;
use App\Models\RoomIssueUpdate;
use App\Models\User;
use App\Rooms\RoomIssuePhotoService;
use App\Support\PhotoReencoder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Kendala di kamar atau lokasi lain: dicatat (biasanya Front Office), diteruskan ke departemen / jabatan / pegawai, lalu yang menangani mencatat pekerjaannya sampai selesai. */
class RoomIssueController extends Controller
{
    private const PER_PAGE = 20;

    /** Kolom daftar yang bisa diurutkan (?urut=&arah=). */
    private const SORTS = ['lokasi', 'kategori', 'dicatat', 'diteruskan', 'status'];

    public function __construct(private RoomIssuePhotoService $photos) {}

    public function index(Request $request): View|JsonResponse
    {
        Gate::authorize('room-issues');
        $user = $request->user();

        $status = (string) $request->query('status', 'open');
        $status = in_array($status, ['open', 'all', 'perlu_cek', ...RoomIssue::STATUSES], true) ? $status : 'open';
        $departmentId = $request->filled('department_id') ? (int) $request->query('department_id') : null;
        $categoryId = $request->filled('category_id') ? (int) $request->query('category_id') : null;
        $search = trim((string) $request->query('q', '')) ?: null;
        $sort = in_array($request->query('urut'), self::SORTS, true) ? (string) $request->query('urut') : null;
        $dir = in_array($request->query('arah'), ['asc', 'desc'], true) ? (string) $request->query('arah') : ($sort === 'dicatat' ? 'desc' : 'asc');

        // Penyaring departemen / kategori / lokasi (tanpa status): dipakai daftar dan hitungan per status di chip.
        $filtered = fn () => RoomIssue::browsableBy($user)
            ->when($departmentId, fn ($q, $id) => $q->where('assigned_department_id', $id))
            ->when($categoryId, fn ($q, $id) => $q->where('category_id', $id))
            ->when($search, function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->whereHas('room', fn ($r) => $r->where('number', 'like', $like))->orWhere('location', 'like', $like));
            });
        $byStatus = $filtered()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $counts = collect(RoomIssue::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($byStatus[$s] ?? 0)])->all();
        $counts['open'] = $filtered()->openWork()->count();
        $counts['perlu_cek'] = $filtered()->where('status', '!=', RoomIssue::STATUS_DONE)->whereNotNull('needs_check_at')->count();
        $counts['all'] = array_sum($byStatus->all());

        $issues = $filtered()->with(['room', 'category', 'department', 'assignedPosition', 'assignedEmployee', 'claimer.employee', 'reporter.employee'])
            ->when($status === 'open', fn ($q) => $q->openWork())
            ->when($status === 'perlu_cek', fn ($q) => $q->where('status', '!=', RoomIssue::STATUS_DONE)->whereNotNull('needs_check_at'))
            ->when(in_array($status, RoomIssue::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->when($sort === null, fn ($q) => $q->orderByRaw("case when status = 'selesai' then 1 else 0 end")->orderByRaw("case when priority = 'mendesak' then 0 else 1 end"))
            ->when($sort === 'lokasi', fn ($q) => $q->orderByRaw('room_id is null')->orderByRaw("(select cast(number as unsigned) from rooms where rooms.id = room_issues.room_id) $dir")->orderByRaw("(select number from rooms where rooms.id = room_issues.room_id) $dir")->orderBy('location', $dir))
            ->when($sort === 'kategori', fn ($q) => $q->orderByRaw('(select name from issue_categories where issue_categories.id = room_issues.category_id) is null')->orderByRaw("(select name from issue_categories where issue_categories.id = room_issues.category_id) $dir"))
            ->when($sort === 'dicatat', fn ($q) => $q->orderBy('created_at', $dir))
            ->when($sort === 'diteruskan', fn ($q) => $q->orderByRaw("(select name from departments where departments.id = room_issues.assigned_department_id) $dir"))
            ->when($sort === 'status', fn ($q) => $q->orderByRaw("field(status, 'baru', 'dikerjakan', 'tertunda', 'selesai') $dir"))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(self::PER_PAGE)->withQueryString();

        if ($request->ajax()) {
            // Ganti filter / urutan / halaman tanpa memuat ulang: tabel + paginasi (html) dan jumlah per status untuk chip.
            return response()->json([
                'html' => view('rooms.issues.partials.list', ['issues' => $issues, 'status' => $status, 'departmentId' => $departmentId, 'categoryId' => $categoryId, 'search' => $search, 'sort' => $sort, 'dir' => $dir])->render(),
                'counts' => $counts,
            ]);
        }

        return view('rooms.issues.index', [
            'issues' => $issues,
            'sort' => $sort,
            'dir' => $dir,
            'counts' => $counts,
            'status' => $status,
            'departmentId' => $departmentId,
            'categoryId' => $categoryId,
            'search' => $search,
            'departments' => Department::where('is_active', true)->orderBy('sort')->orderBy('name')->get(),
            'categories' => IssueCategory::where('is_active', true)->orderBy('sort')->orderBy('name')->get(),
            'rooms' => Room::where('is_active', true)->orderBy('floor')->orderBy('sort')->orderBy('number')->get(),
            'locations' => $this->locationSuggestions(),
            'positions' => Position::where('is_active', true)->whereHas('department', fn ($q) => $q->where('is_active', true))->with('department')->orderBy('name')->get()->sortBy(fn (Position $p) => $p->department->name.'|'.$p->name)->values(),
            'employees' => Employee::where('is_active', true)->whereNotNull('department_id')->whereHas('user', fn ($q) => $q->where('is_active', true))->with('department')->orderBy('name')->get()->sortBy(fn (Employee $e) => $e->department->name.'|'.$e->name)->values(),
            'sources' => RoomIssue::sourceLabels(),
            'newForMe' => $user->newRoomIssueCount(),
        ]);
    }

    /**
     * JSON untuk dialog "Catat kendala": ada kendala serupa (kamar dan kategori sama) yang belum selesai?
     * Hanya ringkasan seperlunya, supaya pelapor (mis. Front Office) tahu sebelum membuat kendala ganda.
     */
    public function duplicate(Request $request): JsonResponse
    {
        Gate::authorize('room-issues');
        $data = $request->validate(['room_id' => ['nullable', 'integer'], 'location' => ['nullable', 'string', 'max:120'], 'category_id' => ['required', 'integer']]);
        if (empty($data['room_id']) && blank($data['location'] ?? null)) {
            return response()->json(['found' => false]);
        }
        $issue = RoomIssue::openDuplicate($data['room_id'] ?? null, $data['location'] ?? null, $data['category_id']);
        if (! $issue) {
            return response()->json(['found' => false]);
        }
        $issue->loadMissing(['category', 'claimer.employee', 'room']);

        return response()->json([
            'found' => true,
            'id' => $issue->id,
            'room' => $issue->placeName(),
            'category' => $issue->category?->name,
            'status' => RoomIssue::statusLabels()[$issue->status],
            'claimer' => $issue->claimer?->name(),
            'since' => $issue->created_at->diffForHumans(),
            'description' => Str::limit($issue->description, 140),
        ]);
    }

    public function store(Request $request, ChatPoster $poster): RedirectResponse|JsonResponse
    {
        Gate::authorize('room-issues');
        $data = $request->validate([
            'place_type' => ['nullable', Rule::in(['room', 'location'])],
            'room_id' => ['nullable', 'integer', Rule::exists('rooms', 'id')->where('is_active', true)],
            'location' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', Rule::exists('issue_categories', 'id')->where('is_active', true)],
            'source' => ['required', Rule::in(RoomIssue::SOURCES)],
            'priority' => ['required', Rule::in(RoomIssue::PRIORITIES)],
            'target_type' => ['nullable', Rule::in(['department', 'position', 'employee'])],
            'assigned_department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')->where('is_active', true)],
            'assigned_position_id' => ['nullable', 'integer', Rule::exists('positions', 'id')->where('is_active', true)],
            'assigned_employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('is_active', true)],
            'description' => ['required', 'string', 'max:2000'],
            'merge_into' => ['nullable', 'integer', 'exists:room_issues,id'],
            'force_new' => ['nullable', 'boolean'],
        ], [
            'room_id.exists' => __('Kamar tidak ditemukan atau sudah nonaktif.'),
            'description.required' => __('Tulis kendalanya dulu.'),
            'source.required' => __('Pilih sumber laporan.'),
            'assigned_position_id.exists' => __('Jabatan tidak ditemukan atau sudah nonaktif.'),
            'assigned_employee_id.exists' => __('Pegawai tidak ditemukan atau sudah nonaktif.'),
        ]);

        // Lokasi: kamar (dipilih) atau tempat lain (diketik); tepat salah satu.
        $placeType = $data['place_type'] ?? (blank($data['room_id'] ?? null) && filled($data['location'] ?? null) ? 'location' : 'room');
        if ($placeType === 'room') {
            $roomId = (int) ($data['room_id'] ?? 0) ?: throw ValidationException::withMessages(['room_id' => __('Pilih kamarnya.')]);
            $location = null;
        } else {
            $roomId = null;
            $location = trim((string) ($data['location'] ?? '')) ?: throw ValidationException::withMessages(['location' => __('Tulis lokasinya.')]);
        }

        $categoryId = $data['category_id'] ?? null;
        $duplicate = RoomIssue::openDuplicate($roomId, $location, $categoryId);

        // Laporan tambahan untuk kendala yang sama: masuk ke riwayatnya, bukan kendala baru.
        if (! empty($data['merge_into'])) {
            $target = RoomIssue::find($data['merge_into']);
            if (! $target || $target->isDone() || ! $target->isAtPlace($roomId, $location) || $target->category_id !== $categoryId) {
                if ($this->api($request)) {
                    throw ValidationException::withMessages(['merge_into' => __('Kendala yang dipilih sudah tidak cocok. Periksa lagi lokasi dan kategorinya.')]);
                }

                return back()->withInput()->withErrors(['merge_into' => __('Kendala yang dipilih sudah tidak cocok. Periksa lagi lokasi dan kategorinya.')]);
            }
            DB::transaction(function () use ($request, $target, $data) {
                $this->log($request, $target, __('Laporan lagi (:source): :text', ['source' => RoomIssue::sourceLabels()[$data['source']], 'text' => trim($data['description'])]), 'laporan');
                if ($data['priority'] === 'mendesak' && $target->priority !== 'mendesak') {
                    $target->update(['priority' => 'mendesak']);
                } else {
                    $target->touch();
                }
            });
            $message = __('Laporan ditambahkan ke kendala yang sudah ada.');
            if ($this->api($request)) {
                return response()->json(['id' => $target->id, 'message' => $message, 'can_view' => $request->user()->can('view', $target)]);
            }
            if ($thread = $poster->target($request)) {
                $poster->card($thread, $request->user(), ['room_issue_id' => $target->id]);

                return $poster->done($thread);
            }

            return $request->user()->can('view', $target)
                ? redirect()->route('kamar.issues.show', $target)->with('status', $message)
                : redirect()->route('kamar.issues.index')->with('status', $message);
        }

        // Ada kendala serupa yang belum selesai dan pelapor belum memilih: minta memilih dulu (dialog menampilkan pilihannya).
        if ($duplicate && ! $request->boolean('force_new')) {
            if ($this->api($request)) {
                $duplicate->loadMissing(['room', 'category', 'claimer.employee']);

                return response()->json([
                    'message' => __(':place sudah punya kendala :category yang belum selesai.', ['place' => $duplicate->placeTitle(), 'category' => $duplicate->category?->name]),
                    'duplicate' => ['id' => $duplicate->id, 'status' => RoomIssue::statusLabels()[$duplicate->status], 'claimer' => $duplicate->claimer?->name(), 'description' => Str::limit($duplicate->description, 140)],
                ], 409);
            }

            return back()->withInput()->withErrors(['duplicate' => __(':place sudah punya kendala :category yang belum selesai. Tambahkan laporan ke kendala itu, atau pilih buat kendala baru.', ['place' => $duplicate->loadMissing('room')->placeTitle(), 'category' => $duplicate->category?->name])]);
        }

        [$departmentId, $positionId, $employeeId] = $this->resolveTarget($data, $categoryId);

        $issue = RoomIssue::create([
            'room_id' => $roomId,
            'location' => $location,
            'category_id' => $categoryId,
            'source' => $data['source'],
            'priority' => $data['priority'],
            'recurrence' => RoomIssue::nextRecurrence($roomId, $location, $categoryId),
            'description' => trim($data['description']),
            'reported_by' => $request->user()->id,
            'assigned_department_id' => $departmentId,
            'assigned_position_id' => $positionId,
            'assigned_employee_id' => $employeeId,
            'status' => RoomIssue::STATUS_NEW,
        ]);

        // Kendala lama yang serupa ikut mencatat bahwa masalahnya muncul lagi (dengan tautan ke kendala baru).
        if ($issue->recurrence > 1) {
            $previous = RoomIssue::atPlace($roomId, $location)->where('category_id', $categoryId)->whereKeyNot($issue->id)->orderByDesc('created_at')->first();
            $previous?->updates()->create([
                'body' => __('Muncul lagi sebagai kendala #:id (Berulang ke-:n).', ['id' => $issue->id, 'n' => $issue->recurrence]),
                'kind' => 'berulang',
                'related_issue_id' => $issue->id,
            ]);
        }

        // Dicatat dari obrolan: kartu kendala dikirim ke percakapan itu.
        if ($thread = $poster->target($request)) {
            $poster->card($thread, $request->user(), ['room_issue_id' => $issue->id]);

            return $poster->done($thread);
        }

        if ($this->api($request)) {
            return response()->json(['id' => $issue->id, 'message' => __('Kendala dicatat.'), 'can_view' => true]);
        }

        return redirect()->route('kamar.issues.show', $issue)->with('status', __('Kendala dicatat.'));
    }

    /**
     * Tujuan kendala: departemen (pilihan, atau bawaan kategori), satu jabatan, atau satu pegawai. Departemennya selalu terisi.
     *
     * @return array{0: ?int, 1: ?int, 2: ?int} departemen, jabatan, pegawai
     */
    private function resolveTarget(array $data, ?int $categoryId): array
    {
        $type = $data['target_type'] ?? 'department';

        if ($type === 'position') {
            $position = Position::find($data['assigned_position_id'] ?? null) ?? throw ValidationException::withMessages(['assigned_position_id' => __('Pilih jabatannya.')]);

            return [$position->department_id, $position->id, null];
        }

        if ($type === 'employee') {
            $employee = Employee::find($data['assigned_employee_id'] ?? null) ?? throw ValidationException::withMessages(['assigned_employee_id' => __('Pilih pegawainya.')]);
            if (! User::where('employee_id', $employee->id)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['assigned_employee_id' => __(':name belum punya akses ke aplikasi ini, jadi tidak bisa menerima kendala.', ['name' => $employee->name])]);
            }

            return [$employee->department_id, null, $employee->id];
        }

        return [$data['assigned_department_id'] ?? ($categoryId ? IssueCategory::find($categoryId)?->department_id : null), null, null];
    }

    /** Saran lokasi selain kamar: yang pernah dipakai, ditambah daftar bawaan. @return list<string> */
    private function locationSuggestions(): array
    {
        $used = RoomIssue::whereNotNull('location')->distinct()->orderBy('location')->pluck('location')->all();

        return collect([...RoomIssue::SUGGESTED_LOCATIONS, ...$used])->unique(fn ($name) => mb_strtolower($name))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    public function show(RoomIssue $issue): View
    {
        Gate::authorize('view', $issue);
        $issue->load(['room', 'category', 'department', 'assignedPosition', 'assignedEmployee', 'claimer.employee', 'reporter.employee', 'updates.user.employee', 'updates.department', 'updates.photos']);

        $related = RoomIssue::whereIn('id', $issue->updates->pluck('related_issue_id')->filter())->get()->keyBy('id');

        // Kendala dari grup WhatsApp: percakapan di grup tentang kamar itu (hanya untuk yang boleh melihat laporan Grup WhatsApp, bukan Staff).
        return view('rooms.issues.show', [
            'waContext' => $this->waContext($issue),
            'issue' => $issue,
            'record' => $this->trackRecord($issue, request()->user()),
            'related' => $related,
            'departments' => Department::where('is_active', true)->orderBy('sort')->orderBy('name')->get(),
            'sources' => RoomIssue::sourceLabels(),
        ] + ChatThread::shareTargets(request()->user()));
    }

    /** Percakapan grup WhatsApp tentang kamar kendala ini (3 jam sebelum dicatat sampai 3 jam sesudah selesai), atau null bila tidak berlaku. */
    private function waContext(RoomIssue $issue): ?array
    {
        return $issue->source === 'whatsapp' && $issue->room && Gate::allows('view-checklists') && \App\Reports\WhatsAppRecap::enabled()
            ? \App\Reports\WhatsAppContext::forRoom($issue->room->number, $issue->created_at->copy()->subHours(3), ($issue->completed_at ?? now())->copy()->addHours(3))
            : null;
    }

    /** Potongan HTML ringkasan satu kendala untuk panel samping di daftar Kendala (dimuat saat baris diketuk). */
    public function panel(RoomIssue $issue): View
    {
        Gate::authorize('view', $issue);
        $issue->load(['room', 'category', 'department', 'claimer.employee', 'completer.employee', 'reporter.employee', 'updates.user.employee', 'updates.photos']);

        return view('rooms.issues.panel', ['issue' => $issue, 'waContext' => $this->waContext($issue), 'categories' => IssueCategory::where('is_active', true)->orderBy('sort')->orderBy('name')->get()] + ChatThread::shareTargets(request()->user()));
    }

    /**
     * Isi status pekerjaan setelah kendala diambil: Done (selesai), Ongoing (sedang dikerjakan), atau Pending (tertunda, wajib beralasan),
     * dengan catatan pekerjaan yang sudah dilakukan.
     */
    public function progress(Request $request, RoomIssue $issue): RedirectResponse|JsonResponse
    {
        Gate::authorize('work', $issue);
        $data = $request->validate([
            'status' => ['required', Rule::in(['done', 'ongoing', 'pending'])],
            'body' => ['nullable', 'string', 'max:2000', 'required_if:status,pending'],
            'photos' => ['nullable', 'array', 'max:'.RoomIssuePhotoService::MAX_PER_UPDATE],
            'photos.*' => ['file', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ], [
            'status.required' => __('Pilih statusnya.'), 'status.in' => __('Pilih statusnya.'), 'body.required_if' => __('Tulis alasan Pending.'),
            'photos.max' => __('Maksimal :n foto.', ['n' => RoomIssuePhotoService::MAX_PER_UPDATE]),
            'photos.*.max' => __('Foto terlalu besar (maksimal 8 MB).'), 'photos.*.mimes' => __('Gunakan foto JPG, PNG, atau WebP.'), 'photos.*.file' => __('Foto tidak bisa diunggah. Coba lagi.'),
        ]);
        $body = trim((string) ($data['body'] ?? ''));
        $files = array_values($request->file('photos', []));

        // Foto diperiksa dulu: yang bukan gambar sungguhan menggagalkan simpan sebelum status berubah.
        foreach ($files as $file) {
            PhotoReencoder::jpeg($file, 'photos');
        }

        $update = DB::transaction(function () use ($request, $issue, $data, $body) {
            if ($data['status'] === 'done') {
                $update = $this->log($request, $issue, $body ?: __('Selesai.'), 'selesai');
                $issue->update(['status' => RoomIssue::STATUS_DONE, 'completed_at' => now(), 'completed_by' => $request->user()->id]);
            } elseif ($data['status'] === 'pending') {
                $update = $this->log($request, $issue, $body, 'tunda');
                $issue->update(['status' => RoomIssue::STATUS_PENDING]);
            } else {
                $update = $this->log($request, $issue, $body ?: __('Sedang dikerjakan.'), 'catatan');
                $issue->update(['status' => RoomIssue::STATUS_WORKING]);
            }

            return $update;
        });
        foreach ($files as $file) {
            $this->photos->store($update, $file, $request->user());
        }

        $message = match ($data['status']) {
            'done' => __('Kendala ditandai Done.'),
            'pending' => __('Kendala ditandai Pending.'),
            default => __('Status Ongoing disimpan.'),
        };

        return $this->api($request) ? response()->json(['message' => $message]) : redirect()->route('kamar.issues.show', $issue)->with('status', $message);
    }

    /** Tandai Done langsung (HR / Administrator / HOD tujuan), tanpa harus mengambil dulu; pelaku tercatat di riwayat dan `completed_by`. */
    public function finish(Request $request, RoomIssue $issue): RedirectResponse
    {
        Gate::authorize('finish', $issue);
        $body = trim((string) $request->validate(['body' => ['nullable', 'string', 'max:2000']])['body'] ?? '');
        DB::transaction(function () use ($request, $issue, $body) {
            $this->log($request, $issue, $body ?: __('Ditandai selesai oleh :name.', ['name' => $request->user()->name()]), 'selesai');
            $issue->update(['status' => RoomIssue::STATUS_DONE, 'completed_at' => now(), 'completed_by' => $request->user()->id]);
        });

        return back()->with('status', __('Kendala ditandai Done.'));
    }

    /**
     * Laporan kronologi satu kendala, siap dicetak / disimpan PDF: ringkasan, lalu urutan waktu dari dicatat sampai selesai
     * (diambil, tiap pekerjaan beserta foto, laporan tambahan) dengan selang waktu antar kejadian dan waktu respons / penanganan.
     */
    public function chronology(Request $request, RoomIssue $issue): View
    {
        Gate::authorize('view', $issue);
        $issue->load(['room', 'category', 'department', 'assignedPosition', 'assignedEmployee', 'reporter.employee', 'claimer.employee', 'completer.employee', 'updates.user.employee', 'updates.department', 'updates.photos']);

        $events = collect([[
            'at' => $issue->created_at,
            'kind' => 'dicatat',
            'actor' => $issue->reporter?->name(),
            'department' => $issue->reporter?->employee?->department?->name,
            'body' => $issue->description,
            'photos' => collect(),
        ]])->concat($issue->updates->map(fn ($u) => [
            'at' => $u->created_at,
            'kind' => $u->kind,
            'actor' => $u->user?->name(),
            'department' => $u->department?->name,
            'body' => $u->body,
            'photos' => $u->photos,
        ]))->sortBy('at')->values();

        $firstClaim = $events->firstWhere('kind', 'ambil');
        $done = $issue->completed_at;

        return view('rooms.issues.chronology', [
            'issue' => $issue,
            'events' => $events,
            'sources' => RoomIssue::sourceLabels(),
            'respondedAfter' => $firstClaim ? $issue->created_at->diffInMinutes($firstClaim['at']) : null,
            'handledAfter' => $firstClaim && $done ? (int) $firstClaim['at']->diffInMinutes($done) : null,
            'totalMinutes' => (int) $issue->created_at->diffInMinutes($done ?? now()),
            'printedBy' => $request->user()->name(),
        ]);
    }

    /** Foto bukti pekerjaan. Terbuka untuk semua pengguna kendala kamar (track record kamar juga terbuka untuk mereka). */
    public function photo(RoomIssue $issue, RoomIssuePhoto $photo): \Symfony\Component\HttpFoundation\Response
    {
        Gate::authorize('room-issues');
        abort_unless($photo->entry?->room_issue_id === $issue->id, 404);
        $headers = ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff'];
        if ($photo->kind === 'video') {
            // Berkas, bukan isi di memori: mendukung permintaan Range (iPhone menolak memutar video tanpa itu).
            $disk = \Illuminate\Support\Facades\Storage::disk(config('checklist.photos.disk'));
            abort_unless($disk->exists($photo->path), 404);

            return response()->file($disk->path($photo->path), $headers + ['Content-Type' => 'video/mp4']);
        }
        $bytes = $this->photos->contents($photo);
        abort_if($bytes === null, 404);

        return response($bytes, 200, $headers + ['Content-Type' => 'image/jpeg']);
    }

    /**
     * Track record kamar untuk halaman detail, dipisah supaya tidak tercampur: kendala sejenis (kategori sama, departemen mana pun),
     * pekerjaan departemen pengguna di kategori lain, dan kendala departemen lain.
     *
     * Setelah diambil, yang tampil hanya `department`: kendala di kamar itu yang ditangani departemen kendala ini (mis. Engineering).
     *
     * @return array{same: Collection, ownDepartment: Collection, others: Collection, department: Collection}
     */
    private function trackRecord(RoomIssue $issue, User $user): array
    {
        $past = RoomIssue::atPlace($issue->room_id, $issue->location)->whereKeyNot($issue->id)
            ->with(['category', 'department', 'claimer.employee', 'updates.user.employee', 'updates.department', 'updates.photos'])
            ->orderByDesc('created_at')->limit(40)->get();
        $mine = $user->issueDepartmentIds();

        $same = $past->filter(fn (RoomIssue $p) => $p->category_id !== null && $p->category_id === $issue->category_id)->take(10)->values();
        $rest = $past->reject(fn (RoomIssue $p) => $same->contains('id', $p->id));

        return [
            'same' => $same,
            'ownDepartment' => $rest->filter(fn (RoomIssue $p) => in_array($p->assigned_department_id, $mine, true))->values(),
            'others' => $rest->reject(fn (RoomIssue $p) => in_array($p->assigned_department_id, $mine, true))->values(),
            'department' => $past->filter(fn (RoomIssue $p) => $issue->assigned_department_id !== null && $p->assigned_department_id === $issue->assigned_department_id)->values(),
        ];
    }

    /** Track record satu kamar: semua kendala beserta pekerjaan yang dicatat, bisa disaring kategori dan departemen. Terbuka untuk semua pengguna kendala. */
    public function room(Request $request, Room $room): View
    {
        Gate::authorize('room-issues');

        return $this->recordView($request, $room, null);
    }

    /** Track record satu lokasi selain kamar (teks lokasi yang sama): halaman yang sama dengan track record kamar. */
    public function place(Request $request): View
    {
        Gate::authorize('room-issues');
        $name = trim((string) $request->query('nama', ''));
        abort_if($name === '', 404);

        return $this->recordView($request, null, $name);
    }

    private function recordView(Request $request, ?Room $room, ?string $location): View
    {
        $categoryId = $request->filled('category_id') ? (int) $request->query('category_id') : null;
        $departmentId = $request->filled('department_id') ? (int) $request->query('department_id') : null;

        $issues = RoomIssue::atPlace($room?->id, $location)
            ->when($categoryId, fn ($q, $id) => $q->where('category_id', $id))
            ->when($departmentId, fn ($q, $id) => $q->where('assigned_department_id', $id))
            ->with(['category', 'department', 'claimer.employee', 'updates.user.employee', 'updates.department', 'updates.photos'])
            ->orderByDesc('created_at')->limit(100)->get();

        return view('rooms.show', [
            'room' => $room,
            'placeName' => $room?->number ?? $location,
            'issues' => $issues,
            'categoryId' => $categoryId,
            'departmentId' => $departmentId,
            'categories' => IssueCategory::where('is_active', true)->orderBy('sort')->orderBy('name')->get(),
            'departments' => Department::where('is_active', true)->orderBy('sort')->orderBy('name')->get(),
        ]);
    }

    /** "Saya ambil": satu orang per kendala. Diperiksa atomik di database supaya dua orang yang menekan bersamaan tidak sama-sama berhasil. */
    public function claim(Request $request, RoomIssue $issue): RedirectResponse|JsonResponse
    {
        Gate::authorize('claim', $issue);
        $user = $request->user();

        $taken = DB::transaction(function () use ($request, $issue, $user) {
            $updated = RoomIssue::whereKey($issue->id)->whereNull('claimed_by')->where('status', '!=', RoomIssue::STATUS_DONE)
                ->update(['claimed_by' => $user->id, 'claimed_at' => now(), 'status' => RoomIssue::STATUS_WORKING]);
            if ($updated) {
                $this->log($request, $issue, __(':name mengambil kendala ini.', ['name' => $user->name()]), 'ambil');
            }

            return $updated === 1;
        });

        if (! $taken) {
            $by = $issue->refresh()->claimer?->name();
            if ($this->api($request)) {
                return response()->json(['message' => $by ? __('Kendala ini sudah diambil oleh :name.', ['name' => $by]) : __('Kendala ini tidak bisa diambil lagi.')], 409);
            }

            return redirect()->route('kamar.issues.show', $issue)->withErrors(['claim' => $by ? __('Kendala ini sudah diambil oleh :name.', ['name' => $by]) : __('Kendala ini tidak bisa diambil lagi.')]);
        }

        return $this->api($request) ? response()->json(['message' => __('Anda mengambil kendala ini.')]) : redirect()->route('kamar.issues.show', $issue)->with('status', __('Anda mengambil kendala ini.'));
    }

    /** Melepas pengambilan supaya rekan lain bisa mengambilnya; status kembali Baru bila belum ada pekerjaan yang dicatat. */
    public function release(Request $request, RoomIssue $issue): RedirectResponse|JsonResponse
    {
        Gate::authorize('release', $issue);
        $name = $issue->claimer?->name() ?? '—';

        DB::transaction(function () use ($request, $issue, $name) {
            $issue->update(['claimed_by' => null, 'claimed_at' => null]);
            $this->log($request, $issue, __('Pengambilan oleh :name dilepas.', ['name' => $name]), 'lepas');
            if (! $issue->updates()->whereIn('kind', ['catatan', 'tunda'])->exists()) {
                $issue->update(['status' => RoomIssue::STATUS_NEW]);
            }
        });

        return $this->api($request) ? response()->json(['message' => __('Pengambilan dilepas.')]) : redirect()->route('kamar.issues.show', $issue)->with('status', __('Pengambilan dilepas.'));
    }

    /**
     * Hapus kendala (hanya Administrator). Catatan pekerjaan dan fotonya ikut terhapus (berkas foto juga dihapus dari disk).
     * Kartu kendala di obrolan menjadi "Kendala ini sudah dihapus", obrolan khusus kendala itu tetap ada dengan judul yang jelas,
     * dan kaitan Chronology Report dilepas. Semuanya tercatat lengkap di Log aplikasi, termasuk isi catatan yang hilang.
     */
    public function destroy(Request $request, RoomIssue $issue): RedirectResponse
    {
        Gate::authorize('delete', $issue);
        $title = $this->purge($issue);

        // Kembali ke daftar yang sama (halaman, urutan, filter) bila dihapus dari daftar; dari halaman lain, ke daftar biasa.
        $from = parse_url((string) $request->header('Referer'));
        $back = route('kamar.issues.index');
        if (($from['host'] ?? null) === $request->getHost() && ($from['path'] ?? null) === parse_url($back, PHP_URL_PATH)) {
            $back = $back.(isset($from['query']) ? '?'.$from['query'] : '');
        }

        return redirect()->to($back)->with('status', __('Kendala #:id (:place) dihapus.', ['id' => $issue->id, 'place' => $title]));
    }

    /**
     * Kendala yang sebenarnya Permintaan tamu: dibuat permintaannya (kamar, prioritas, pencatat, waktu catat, dan pengambil dipertahankan),
     * lalu kendalanya dihapus (catatan pekerjaan dan fotonya ikut; tercatat di Log aplikasi). Hak: lihat RoomIssuePolicy::convert.
     */
    public function convertToRequest(Request $request, RoomIssue $issue): RedirectResponse
    {
        Gate::authorize('convert', $issue);
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in(GuestRequest::kinds()->active()->keys()->all())],
            'qty' => ['nullable', 'integer', 'min:1', 'max:20'],
            'item_name' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['kind.required' => __('Pilih jenis permintaannya.'), 'kind.in' => __('Pilih jenis permintaannya.')]);

        $kind = $data['kind'];
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        $claimed = $issue->claimed_by !== null || $issue->claimer_name !== null;
        $guestRequest = (new GuestRequest)->forceFill([
            'room_id' => $issue->room_id, 'kind' => $kind,
            'item_name' => $kind === 'other' ? (trim((string) ($data['item_name'] ?? '')) ?: Str::limit((string) $issue->description, 80, '')) : null,
            'quantity' => GuestRequest::kinds()->hasQuantity($kind) ? (int) ($data['qty'] ?? 1) : 1,
            'note' => $note, 'priority' => $issue->priority, 'requested_by' => $issue->reported_by ?? $request->user()->id, 'reporter_name' => $issue->reporter_name,
            'assigned_department_id' => GuestRequest::kinds()->departmentFor($kind) ?? $issue->assigned_department_id,
            'status' => $claimed ? GuestRequest::STATUS_CLAIMED : GuestRequest::STATUS_NEW,
            'claimed_by' => $claimed ? $issue->claimed_by : null, 'claimer_name' => $claimed ? $issue->claimer_name : null, 'claimed_at' => $claimed ? ($issue->claimed_at ?? now()) : null,
            'created_at' => $issue->created_at,
        ]);
        if ($issue->source_ref) { // dari WhatsApp: kunci sama dengan hasil bacaan permintaan, supaya tarikan ulang tidak membuat kendalanya lagi
            $guestRequest->forceFill(['source' => $issue->source, 'source_ref' => $issue->source_ref.'#0']);
        }

        $title = $issue->placeTitle();
        DB::transaction(function () use ($guestRequest, $issue, $title, $kind) {
            $guestRequest->save(); // diamati AuditObserver: guest_request.created
            AuditLogger::record('room_issue.converted', 'RoomIssue', $issue->id, 'Kendala #'.$issue->id.' ('.$title.') dipindah jadi permintaan tamu #'.$guestRequest->id.' ('.(GuestRequest::kindLabels()[$kind] ?? $kind).')', ['uraian' => [(string) $issue->description, null]]);
            $this->purge($issue);
        });

        return redirect()->route('permintaan.index')->with('status', __('Kendala #:id (:place) dipindah jadi permintaan tamu.', ['id' => $issue->id, 'place' => $title]));
    }

    /**
     * Hapus kendala beserta turunannya. Catatan pekerjaan dan fotonya ikut terhapus (berkas foto juga dihapus dari disk).
     * Kartu kendala di obrolan menjadi "Kendala ini sudah dihapus", obrolan khusus kendala itu tetap ada dengan judul yang jelas,
     * dan kaitan Chronology Report dilepas. Semuanya tercatat lengkap di Log aplikasi, termasuk isi catatan yang hilang.
     *
     * @return string judul tempat kendala (untuk pesan)
     */
    private function purge(RoomIssue $issue): string
    {
        $issue->load(['room', 'category', 'updates.user.employee', 'updates.photos']);

        $title = $issue->placeTitle();
        $photos = $issue->updates->flatMap->photos;
        $paths = $photos->pluck('path')->filter()->all();

        // Isi catatan pekerjaan yang ikut hilang masuk log (baris dihapus lewat cascade basis data, tanpa peristiwa Eloquent sendiri).
        if ($issue->updates->isNotEmpty()) {
            AuditLogger::record('room_issue_update.deleted', 'RoomIssue', $issue->id, $issue->updates->count().' catatan pekerjaan, '.$photos->count().' foto ikut terhapus bersama kendala #'.$issue->id.' ('.$title.')',
                $issue->updates->mapWithKeys(fn ($update, $index) => [
                    '#'.($index + 1).' '.$update->kind.' · '.($update->user?->name() ?? '—').' · '.$update->created_at?->format('d M Y H:i') => [(string) $update->body, null],
                ])->all());
        }

        DB::transaction(function () use ($issue, $title) {
            // Obrolan yang menempel pada kendala ini tetap ada; beri judul supaya tidak kehilangan konteks.
            ChatThread::where('room_issue_id', $issue->id)->update(['subject' => mb_substr(__('Kendala').' #'.$issue->id.' · '.$title.' ('.__('dihapus').')', 0, 120)]);
            $issue->delete(); // diamati AuditObserver: room_issue.deleted
        });

        if ($paths !== []) {
            Storage::disk(config('checklist.photos.disk'))->delete($paths);
        }

        return $title;
    }

    /**
     * Selesaikan (Done) atau hapus banyak kendala sekaligus dari daftar. Hak dicek per kendala (finish / delete); yang tidak boleh atau
     * sudah selesai dilewati dan dihitung. Kembali ke daftar yang sama (halaman, urutan, filter) lewat back().
     */
    public function bulk(Request $request, string $aksi): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']], ['ids.required' => __('Pilih kendalanya dulu.'), 'ids.min' => __('Pilih kendalanya dulu.'), 'ids.max' => __('Maksimal 200 kendala sekali pilih.')])['ids'];
        $done = 0;
        $skipped = 0;
        foreach (RoomIssue::whereIn('id', $ids)->get() as $issue) {
            if ($aksi === 'hapus' ? Gate::allows('delete', $issue) : Gate::allows('finish', $issue)) {
                if ($aksi === 'hapus') {
                    $this->purge($issue);
                } else {
                    DB::transaction(function () use ($request, $issue) {
                        $this->log($request, $issue, __('Ditandai selesai oleh :name.', ['name' => $request->user()->name()]), 'selesai');
                        $issue->update(['status' => RoomIssue::STATUS_DONE, 'completed_at' => now(), 'completed_by' => $request->user()->id]);
                    });
                }
                $done++;
            } else {
                $skipped++;
            }
        }

        $text = $aksi === 'hapus' ? __(':n kendala dihapus.', ['n' => $done]) : __(':n kendala ditandai Done.', ['n' => $done]);

        return back()->with('status', $skipped ? $text.' '.__(':n dilewati (tidak punya hak atau sudah selesai).', ['n' => $skipped]) : $text);
    }

    /** Ubah kategori kendala yang sudah dicatat (dari panel samping). Departemen penanggung jawab tidak ikut berpindah; tercatat di riwayat. */
    public function changeCategory(Request $request, RoomIssue $issue): RedirectResponse
    {
        Gate::authorize('changeCategory', $issue);
        $data = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('issue_categories', 'id')->where('is_active', true)],
        ], ['category_id.required' => __('Pilih kategorinya.'), 'category_id.exists' => __('Pilih kategorinya.')]);

        $old = $issue->category?->name ?? __('Tanpa kategori');
        $new = IssueCategory::find($data['category_id']);
        if ($new && $new->id !== $issue->category_id) {
            DB::transaction(function () use ($request, $issue, $new, $old) {
                $issue->update(['category_id' => $new->id]);
                $this->log($request, $issue, __('Kategori diubah dari :old ke :new.', ['old' => $old, 'new' => $new->name]), 'catatan');
            });
        }

        return back()->with('status', __('Kategori kendala diubah.'));
    }

    public function reopen(Request $request, RoomIssue $issue): RedirectResponse
    {
        Gate::authorize('reopen', $issue);

        DB::transaction(function () use ($request, $issue) {
            $this->log($request, $issue, __('Dibuka kembali.'), 'catatan');
            $issue->update(['status' => RoomIssue::STATUS_WORKING, 'completed_at' => null, 'completed_by' => null, 'completion' => null]);
        });

        return redirect()->route('kamar.issues.show', $issue)->with('status', __('Kendala dibuka kembali.'));
    }

    /** Dipanggil aplikasi Android (`/api/v1/app`): jawab JSON, tanpa sesi / redirect. */
    private function api(Request $request): bool
    {
        return $request->is('api/*');
    }

    private function log(Request $request, RoomIssue $issue, string $body, string $kind): RoomIssueUpdate
    {
        return RoomIssueUpdate::create([
            'room_issue_id' => $issue->id,
            'user_id' => $request->user()->id,
            'department_id' => $request->user()->checklistDepartmentId(),
            'body' => $body,
            'kind' => $kind,
        ]);
    }
}
