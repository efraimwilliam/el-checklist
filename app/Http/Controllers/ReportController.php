<?php

namespace App\Http\Controllers;

use App\Models\Checklist;
use App\Models\ChecklistItem;
use App\Reports\ExcelReport;
use App\Models\Department;
use App\Models\IssueFollowup;
use App\Models\ReportNote;
use App\Reports\DataExplorer;
use App\Reports\IssueService;
use App\Reports\MonthlyReport;
use App\Reports\ParameterReport;
use App\Reports\RoomReport;
use App\Reports\RequestReport;
use App\Models\IssueCategory;
use App\Models\Room;
use App\Models\RoomIssue;
use App\Reports\ReportService;
use App\Support\DateRange;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Laporan per rentang tanggal, dengan catatan tindak lanjut yang ditambahkan pengguna (HOD / HR / GM / Administrator). */
class ReportController extends Controller
{
    public function __construct(private ReportService $reports, private IssueService $issues, private DataExplorer $explorer, private MonthlyReport $monthly, private ParameterReport $parameters, private RoomReport $rooms, private RequestReport $requests) {}

    public function index(Request $request): View
    {
        Gate::authorize('view-checklists');
        $user = $request->user();
        [$from, $to] = DateRange::fromRequest($request, 1, 92);
        $allowed = $user->accessibleDepartmentIds();

        $notes = ReportNote::with(['department', 'author'])
            ->where('period_from', '<=', $to->toDateString())->where('period_to', '>=', $from->toDateString())
            ->when($allowed !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('department_id')->orWhereIn('department_id', $allowed)))
            ->latest('id')->limit(100)->get();

        $report = $this->reports->build($user, $from, $to);

        return view('laporan.index', $report + [
            'from' => $from,
            'to' => $to,
            'days' => (int) $from->diffInDays($to) + 1,
            'today' => CarbonImmutable::today(),
            'notes' => $notes,
            'noteDepartments' => Department::where('is_active', true)->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))->orderBy('sort')->orderBy('name')->get(),
            'canChooseAll' => $allowed === null,
            'exportUrl' => route('laporan.export', ['from' => $from->toDateString(), 'to' => $to->toDateString()]),
            'userId' => $user->id,
            'canOverride' => $user->role->overridesReview(),
        ]);
    }

    /** Tab Masalah & Pending: peringkat tugas bermasalah, Pending berulang, peta panas, alasan Pending. */
    /**
     * Kendala (kamar / lokasi lain) yang belum Done, tertua dulu, untuk Masalah & Pending. Tidak dibatasi rentang tanggal:
     * yang masih terbuka tetap tampil. Null bila fitur Kendala mati / tidak boleh. Hak lihat sama dengan menu Kendala.
     */
    private function openRoomIssues($user, array $ids, ?int $departmentId, ?string $search)
    {
        if (! Gate::allows('room-issues')) {
            return null;
        }
        $like = $search ? '%'.addcslashes($search, '%_\\').'%' : null;

        return RoomIssue::visibleTo($user)->openWork()
            ->whereIn('assigned_department_id', $departmentId ? [$departmentId] : $ids)
            ->when($like, fn ($q) => $q->where(fn ($w) => $w->where('description', 'like', $like)->orWhere('location', 'like', $like)
                ->orWhereHas('room', fn ($r) => $r->where('number', 'like', $like))->orWhereHas('category', fn ($c) => $c->where('name', 'like', $like))))
            ->with(['room', 'category', 'department', 'claimer.employee', 'updates' => fn ($u) => $u->where('kind', 'tunda')->latest('id')])
            ->orderByRaw("priority = 'mendesak' desc")->oldest()->limit(100)->get();
    }

    public function issues(Request $request): View
    {
        Gate::authorize('view-checklists');
        $user = $request->user();
        [$from, $to] = DateRange::fromRequest($request, 14, 92);
        $range = [$from->toDateString(), $to->toDateString()];
        $ids = $this->reports->departmentIds($user);
        $departmentId = $this->departmentFilter($request, $ids);
        $search = trim((string) $request->query('q', '')) ?: null;

        return view('laporan.issues', [
            'from' => $from,
            'to' => $to,
            'today' => CarbonImmutable::today(),
            'departments' => Department::whereIn('id', $ids)->orderBy('sort')->orderBy('name')->get(),
            'departmentId' => $departmentId,
            'search' => $search,
            'open' => $this->issues->open($ids, $range, $departmentId, $request->boolean('all'), search: $search),
            'showAll' => $request->boolean('all'),
            'canFollowUp' => $user->role->managesOthers(),
            'ranked' => $this->issues->ranked($ids, $range, $departmentId, search: $search),
            'chronic' => $this->issues->chronic($ids, $range, $departmentId, $search),
            'heatmap' => $this->issues->heatmap($ids, $range),
            'reasons' => $this->issues->reasons($ids, $range, $departmentId, $search),
            'roomIssues' => $this->openRoomIssues($user, $ids, $departmentId, $search),
            'streak' => IssueService::CHRONIC_STREAK,
            'count' => IssueService::CHRONIC_COUNT,
        ]);
    }

    /** Catat tindak lanjut satu isian Pending (HOD departemennya, HR, Administrator; GM hanya melihat). */
    public function followUp(Request $request, ChecklistItem $item): RedirectResponse
    {
        Gate::authorize('view-checklists');
        $user = $request->user();
        abort_unless($user->role->managesOthers() && $user->canAccessDepartment($item->checklist->department_id), 403);
        abort_unless($item->status === \App\Enums\ItemStatus::Pending, 404);
        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', IssueFollowup::STATUSES)],
            'note' => ['nullable', 'string', 'max:1000'],
        ], ['status.required' => __('Pilih statusnya.'), 'status.in' => __('Pilih statusnya.')]);

        IssueFollowup::updateOrCreate(['checklist_item_id' => $item->id], [
            'status' => $data['status'],
            'note' => ($note = trim((string) ($data['note'] ?? ''))) !== '' ? $note : null,
            'updated_by' => $user->id,
        ]);

        return back()->withFragment('terbuka')->with('status', __('Tindak lanjut disimpan.'));
    }

    /** Detail satu tugas (departemen + jabatan + judul): tren harian, staff, dan setiap kejadian. */
    public function task(Request $request): View
    {
        Gate::authorize('view-checklists');
        $user = $request->user();
        [$from, $to] = DateRange::fromRequest($request, 14, 92);
        $ids = $this->reports->departmentIds($user);
        $departmentId = (int) $request->query('department_id');
        abort_unless(in_array($departmentId, $ids, true), 404);
        $title = (string) $request->query('title');

        return view('laporan.task', [
            'from' => $from,
            'to' => $to,
            'today' => CarbonImmutable::today(),
            'department' => Department::findOrFail($departmentId),
            'title' => $title,
            'detail' => $this->issues->detail($ids, [$from->toDateString(), $to->toDateString()], $departmentId, $title),
            'query' => ['department_id' => $departmentId, 'title' => $title],
        ]);
    }

    /** Tab Data: penjelajah semua isian tugas dengan filter. */
    public function data(Request $request): View
    {
        Gate::authorize('view-checklists');
        $user = $request->user();
        [$from, $to] = DateRange::fromRequest($request, 7, 92);
        $range = [$from->toDateString(), $to->toDateString()];
        $ids = $this->reports->departmentIds($user);
        $filters = $this->explorer->filters($request);
        $filters['department_id'] = $this->departmentFilter($request, $ids);
        $rows = $this->explorer->paginate($ids, $range, $filters, max(1, (int) $request->query('page', 1)))
            ->withPath(route('laporan.data'))->appends($request->query());

        return view('laporan.data', [
            'from' => $from,
            'to' => $to,
            'today' => CarbonImmutable::today(),
            'filters' => $filters,
            'rows' => $rows,
            'departments' => Department::whereIn('id', $ids)->orderBy('sort')->orderBy('name')->get(),
            'positions' => $this->explorer->positions($ids, $range, $filters['department_id']),
            'employees' => $this->explorer->employees($ids, $range, $filters['department_id']),
            'exportUrl' => route('laporan.data.export', $request->query()),
        ]);
    }

    /** Excel (.xlsx) semua isian tugas sesuai filter Data (maksimal DataExplorer::EXPORT_LIMIT baris). */
    public function dataExport(Request $request): StreamedResponse
    {
        Gate::authorize('view-checklists');
        [$from, $to] = DateRange::fromRequest($request, 7, 92);
        $ids = $this->reports->departmentIds($request->user());
        $filters = $this->explorer->filters($request);
        $filters['department_id'] = $this->departmentFilter($request, $ids);
        $rows = $this->explorer->all($ids, [$from->toDateString(), $to->toDateString()], $filters);

        return ExcelReport::download("data-tugas-{$from->toDateString()}-sampai-{$to->toDateString()}.xlsx", [ExcelReport::itemSheet($rows)]);
    }

    /** Tab Bulanan: 12 bulan terakhir dari ringkasan harian tersimpan, dan rincian departemen untuk satu bulan. */
    public function monthly(Request $request): View
    {
        Gate::authorize('view-checklists');
        $ids = $this->reports->departmentIds($request->user());
        $departmentId = $this->departmentFilter($request, $ids);
        $months = $this->monthly->months($ids, $departmentId);
        $month = (string) $request->query('bulan');
        if (! in_array($month, array_column($months, 'month'), true)) {
            $month = $months[0]['month'] ?? '';
        }

        return view('laporan.monthly', [
            'from' => CarbonImmutable::today()->subDays(13),
            'to' => CarbonImmutable::today(),
            'departments' => Department::whereIn('id', $ids)->orderBy('sort')->orderBy('name')->get(),
            'departmentId' => $departmentId,
            'months' => $months,
            'month' => $month,
            'byDepartment' => $month !== '' ? $this->monthly->departments($ids, $month) : [],
        ]);
    }

    /** Tab Parameter: nilai angka / stand meter, pembacaan di luar batas, dan konsumsi meter. */
    public function parameters(Request $request): View
    {
        Gate::authorize('view-checklists');
        [$from, $to] = DateRange::fromRequest($request, 14, 92);
        $range = [$from->toDateString(), $to->toDateString()];
        $ids = $this->reports->departmentIds($request->user());
        $departmentId = $this->departmentFilter($request, $ids);

        return view('laporan.parameters', [
            'from' => $from,
            'to' => $to,
            'today' => CarbonImmutable::today(),
            'departments' => Department::whereIn('id', $ids)->orderBy('sort')->orderBy('name')->get(),
            'departmentId' => $departmentId,
            'summary' => $this->parameters->summary($ids, $range, $departmentId),
            'exceptions' => $this->parameters->exceptions($ids, $range, $departmentId),
        ]);
    }

    /** Peta kamar: kendala per kamar (per lantai), kamar langganan masalah, per kategori dan departemen penanggung jawab. */
    /** Tab Permintaan tamu: beban kerja per jam / hari / jenis / petugas dan kecepatan diambil / selesai. */
    public function requests(Request $request): View
    {
        Gate::authorize('view-checklists');
        abort_unless(Gate::allows('guest-requests'), 404);
        [$from, $to] = DateRange::fromRequest($request, 7, 92);
        $ids = $request->user()->role->seesAllDepartments() ? Department::where('is_active', true)->pluck('id')->all() : $request->user()->issueDepartmentIds();
        $departmentId = $this->departmentFilter($request, $ids);

        return view('laporan.requests', [
            'from' => $from,
            'to' => $to,
            'today' => CarbonImmutable::today(),
            'departments' => Department::whereIn('id', $ids)->orderBy('sort')->orderBy('name')->get(),
            'departmentId' => $departmentId,
            'report' => $this->requests->build($request->user(), $from, $to, $departmentId),
            'target' => RequestReport::CLAIM_TARGET,
        ]);
    }

    /** Insight operasional: permintaan + kendala (terutama dari grup WhatsApp) sebagai satu cerita: kecepatan, disiplin konfirmasi, beban, kamar bermasalah. */
    public function insight(Request $request): View
    {
        Gate::authorize('view-checklists');
        $requests = Gate::allows('guest-requests');
        $issues = Gate::allows('room-issues');
        abort_unless($requests || $issues, 404);
        [$from, $to] = DateRange::fromRequest($request, 7, 92);

        return view('laporan.insight', [
            'from' => $from, 'to' => $to, 'today' => CarbonImmutable::today(),
            'report' => app(\App\Reports\InsightReport::class)->build($request->user(), $from, $to, $requests, $issues),
            'target' => \App\Reports\InsightReport::CLAIM_TARGET,
        ]);
    }

    /** Rekap satu hari pekerjaan dari grup WhatsApp (ditarik dari Aizen, App\Reports\WhatsAppRecap). */
    public function whatsapp(Request $request): View
    {
        Gate::authorize('view-checklists');
        abort_unless(\App\Reports\WhatsAppRecap::enabled(), 404);
        // ?tanggal= (tautan lama) = satu hari; selain itu rentang from / to lewat kalender emas, bawaan hari ini.
        if ($request->filled('tanggal')) {
            $request->query->add(['from' => $request->query('tanggal'), 'to' => $request->query('tanggal')]);
        }
        [$from, $to] = DateRange::fromRequest($request, 1, 92);
        $range = [$from->toDateString(), $to->toDateString()];
        $tasks = \App\Models\WhatsAppMessage::whereBetween('date', $range)->whereNotNull('kind')->orderBy('sent_at')->get();

        // Panel detail: balasan yang pasti (reply) pada tiap tugas + baris resmi hasil salinannya (kunci source_ref = sha1 grup + ID pesan).
        $replies = \App\Models\WhatsAppMessage::whereBetween('date', $range)->whereIn('reply_to', $tasks->pluck('message_id'))->orderBy('sent_at')->get()
            ->groupBy(fn ($m) => $m->group_id.'|'.$m->reply_to);
        $refs = $tasks->mapWithKeys(fn ($t) => [$t->id => sha1($t->group_id.'|'.$t->message_id)]);
        $issues = \App\Models\RoomIssue::with(['claimer.employee', 'completer.employee'])->whereIn('source_ref', $refs->values())->get()->keyBy('source_ref');
        $requests = \App\Models\GuestRequest::with(['claimer.employee', 'completer.employee'])->whereIn(\Illuminate\Support\Facades\DB::raw("SUBSTRING_INDEX(source_ref, '#', 1)"), $refs->values())->get()
            ->groupBy(fn ($r) => \Illuminate\Support\Str::before($r->source_ref, '#'));

        // Foto yang sudah terunduh, per pesan tugas / barang tertinggal tempat dipasang (tampil di panel detail).
        $photos = \App\Models\WhatsAppPhoto::whereIn('target_message_id', $tasks->pluck('id'))->where('status', 'ok')->orderBy('sent_at')->get()->groupBy('target_message_id');

        // Status resmi (termasuk yang diubah tangan) menimpa hasil bacaan grup, hanya untuk tampilan (tidak disimpan).
        foreach ($tasks as $task) {
            $record = $issues->get($refs[$task->id]) ?? $requests->get($refs[$task->id])?->first();
            if ($record && ($record->status_edited_at !== null || ! $task->guessed)) {
                $task->forceFill(['claimed_at' => $record->claimed_at, 'claimed_by' => $record->claimer?->name() ?? $record->claimer_name,
                    'done_at' => $record->isDone() ? $record->completed_at : null, 'done_by' => $record->completer?->name() ?? $record->completer_name, 'guessed' => false]);
            }
        }

        // Pesan bukan-tugas yang sudah dipilah (App\Reports\WhatsAppClassifier); daftar hanya untuk satu kategori (?kategori=).
        $others = \App\Models\WhatsAppMessage::whereBetween('date', $range)->whereNull('kind')->whereNotNull('category')->selectRaw('category, COUNT(*) as n')->groupBy('category')->pluck('n', 'category');
        $category = in_array($request->query('kategori'), \App\Reports\WhatsAppClassifier::CATEGORIES, true) ? $request->query('kategori') : null;
        $otherMessages = $category ? \App\Models\WhatsAppMessage::whereBetween('date', $range)->whereNull('kind')->where('category', $category)->orderByDesc('sent_at')->limit(200)->get() : collect();

        return view('laporan.whatsapp', [
            'photos' => $photos,
            'others' => $others, 'category' => $category, 'otherMessages' => $otherMessages,
            'replies' => $replies, 'refs' => $refs, 'issues' => $issues, 'requests' => $requests, 'canClose' => self::canCloseWhatsapp($request->user()),
            'from' => $from,
            'to' => $to,
            'today' => CarbonImmutable::today(),
            'tasks' => $tasks,
            'messages' => \App\Models\WhatsAppMessage::whereBetween('date', $range)->count(),
        ]);
    }

    /**
     * Periksa hasil catat grup WhatsApp: hanya pesan yang masuk data resmi (kendala, permintaan, barang tertinggal), "perlu dicek" dulu.
     * Tiap pesan dinilai satu ketukan (Benar / Bukan tugas / Salah jenis); angka akurasi = ketepatan data resmi, bukan obrolan.
     */
    public function whatsappAccuracy(Request $request): View
    {
        Gate::authorize('view-checklists');
        abort_unless(\App\Reports\WhatsAppRecap::enabled(), 404);
        // Hanya penilaian atas pesan yang dibaca sebagai tugas / barang tertinggal (penilaian lama atas obrolan tidak dihitung).
        $verdicts = \App\Models\WhatsAppReview::whereIn('system_label', ['kendala', 'permintaan', 'lost'])->selectRaw('correct_label, COUNT(*) as n')->groupBy('correct_label')->pluck('n', 'correct_label');
        $queue = \App\Models\WhatsAppMessage::where('date', '>=', (string) config('services.aizen.sync_from'))->whereNull('dismissed_at')
            ->where(fn ($q) => $q->whereNotNull('kind')->orWhere('category', 'lost'))->whereDoesntHave('review');

        return view('laporan.whatsapp-akurasi', [
            'verdicts' => $verdicts, 'total' => $verdicts->sum(), 'remaining' => (clone $queue)->count(),
            'queue' => $queue->orderByDesc('needs_review')->orderByDesc('sent_at')->limit(20)->get(),
            'wrong' => \App\Models\WhatsAppReview::with('message')->whereIn('system_label', ['kendala', 'permintaan', 'lost'])->where('is_correct', false)->latest('id')->limit(20)->get(),
            'canReview' => self::canCloseWhatsapp($request->user()),
            'aiOn' => \App\Reports\WhatsAppAi::enabled(),
            'aiStats' => \App\Models\WhatsAppMessage::whereNotNull('ai_verdict')->selectRaw('ai_verdict, COUNT(*) as n')->groupBy('ai_verdict')->pluck('n', 'ai_verdict'),
            'aiQueue' => $this->aiSuggestions(),
            'culprits' => $this->culpritTerms(),
            'canEditTerms' => Gate::allows('manage-access'),
        ]);
    }

    /** Usulan AI yang menyebut tugas / barang tertinggal dan belum dinilai manusia; keyakinan tertinggi dulu. */
    private function aiSuggestions(): \Illuminate\Support\Collection
    {
        return \App\Models\WhatsAppMessage::whereNotNull('ai_at')->whereNull('ai_verdict')->whereNull('dismissed_at')->whereNull('kind')
            ->whereIn('ai_kind', ['kendala', 'permintaan', 'tertinggal'])->orderByDesc('ai_confidence')->orderByDesc('sent_at')->limit(20)->get();
    }

    /**
     * Nilai usulan AI: benar / salah. Benar pada usulan kendala dengan kamar dikenal = pesan dicatat ke Kendala resmi (sumber whatsapp);
     * permintaan / barang tertinggal / tanpa kamar hanya dinilai (dicatat manual), supaya angka akurasi AI tetap terukur.
     */
    public function reviewWhatsappAi(Request $request, \App\Models\WhatsAppMessage $whatsappMessage): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        Gate::authorize('view-checklists');
        abort_unless(\App\Reports\WhatsAppRecap::enabled() && self::canCloseWhatsapp($request->user()), 404);
        abort_unless(\App\Reports\WhatsAppRecap::syncing() && $whatsappMessage->ai_at && $whatsappMessage->ai_verdict === null && $whatsappMessage->kind === null, 404);
        $verdict = $request->validate(['verdict' => ['required', 'in:benar,salah']])['verdict'];
        $whatsappMessage->forceFill(['ai_verdict' => $verdict, 'ai_reviewed_by' => $request->user()->id])->save();
        if ($verdict === 'benar') {
            app(\App\Reports\WhatsAppRecap::class)->process($whatsappMessage->date->toDateString());
        }

        return $request->wantsJson() ? response()->json(['ok' => true, 'verdict' => $verdict]) : back();
    }

    /**
     * Kata kamus yang ikut terbaca di pesan yang dinilai salah (Salah jenis / Bukan tugas), dihitung per kata: kata yang sering muncul
     * di pesan salah adalah calon untuk dihapus dari kamus. Kata yang juga ada di pesan yang dinilai Benar ditampilkan sebagai pembanding.
     *
     * @return \Illuminate\Support\Collection<int, array{term: \App\Models\QuickTerm, wrong: int, right: int, sample: ?string}>
     */
    private function culpritTerms(): \Illuminate\Support\Collection
    {
        $reviews = \App\Models\WhatsAppReview::with('message:id,body')->whereIn('system_label', ['kendala', 'permintaan', 'lost'])->latest('id')->limit(1000)->get()->filter(fn ($r) => $r->message?->body);
        $terms = \App\Models\QuickTerm::whereIn('group', ['request_word', 'item', 'issue', 'lost'])->get();
        $rows = [];
        foreach ($terms as $term) {
            $pattern = '~'.\App\Models\QuickTerm::pattern($term->term).'~iu';
            $wrong = $right = 0;
            $sample = null;
            foreach ($reviews as $r) {
                if (! preg_match($pattern, $r->message->body)) {
                    continue;
                }
                if ($r->is_correct) {
                    $right++;
                } else {
                    $wrong++;
                    $sample ??= $r->message->body;
                }
            }
            if ($wrong > 0) {
                $rows[] = ['term' => $term, 'wrong' => $wrong, 'right' => $right, 'sample' => $sample];
            }
        }

        return collect($rows)->sortBy([['wrong', 'desc'], ['right', 'asc']])->take(15)->values();
    }

    /** Satu ketukan: benar / bukan_tugas (data resmi dihapus, seperti Ubah status) / salah_jenis (bahan perbaikan kamus). HOD / HR / Administrator. */
    public function reviewWhatsapp(Request $request, \App\Models\WhatsAppMessage $whatsappMessage): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        Gate::authorize('view-checklists');
        abort_unless(\App\Reports\WhatsAppRecap::enabled() && self::canCloseWhatsapp($request->user()), 404);
        $verdict = $request->validate(['verdict' => ['required', 'in:benar,bukan_tugas,salah_jenis']])['verdict'];
        if ($verdict === 'bukan_tugas') {
            $this->dismissWhatsapp($request->user(), $whatsappMessage);
        } else {
            \App\Models\WhatsAppReview::updateOrCreate(['whatsapp_message_id' => $whatsappMessage->id], [
                'system_label' => \App\Models\WhatsAppReview::systemLabel($whatsappMessage), 'correct_label' => $verdict,
                'is_correct' => $verdict === 'benar', 'reviewed_by' => $request->user()->id,
            ]);
        }

        // Halaman Akurasi mengirim lewat fetch (tanpa memuat ulang); tanpa JavaScript tetap kembali ke halaman.
        return $request->wantsJson() ? response()->json(['ok' => true, 'verdict' => $verdict])
            : back()->with('status', $verdict === 'bukan_tugas' ? __('Ditandai bukan tugas.') : null);
    }

    /**
     * Salah tangkap (mis. kabar biasa yang menyebut kamar): baris resmi hasil salinan pesan dihapus (tercatat di Log aplikasi, foto ikut),
     * pesan ditandai bukan tugas (tidak dibaca lagi saat tarikan ulang) dan dicatat sebagai bacaan salah.
     */
    private function dismissWhatsapp(\App\Models\User $user, \App\Models\WhatsAppMessage $message): void
    {
        $ref = sha1($message->group_id.'|'.$message->message_id);
        $records = collect([RoomIssue::firstWhere('source_ref', $ref)])->filter()->merge(\App\Models\GuestRequest::where('source_ref', 'like', $ref.'#%')->get());
        abort_unless($records->every(fn ($r) => self::canCloseWhatsapp($user, $r->assigned_department_id)) && self::canCloseWhatsapp($user), 403);
        $disk = \Illuminate\Support\Facades\Storage::disk(config('checklist.photos.disk'));
        foreach ($records as $r) {
            if ($r instanceof RoomIssue) {
                foreach (\App\Models\RoomIssuePhoto::whereIn('room_issue_update_id', $r->updates()->pluck('id'))->pluck('path') as $path) {
                    $disk->delete($path);
                }
            }
            $r->delete();
        }
        if ($lost = \App\Models\LostItem::firstWhere('source_ref', $ref)) {
            $lost->photo_path && $disk->delete($lost->photo_path);
            $lost->delete();
        }
        \App\Models\WhatsAppReview::updateOrCreate(['whatsapp_message_id' => $message->id], ['system_label' => \App\Models\WhatsAppReview::systemLabel($message), 'correct_label' => 'bukan_tugas', 'is_correct' => false, 'reviewed_by' => $user->id]);
        $message->forceFill(['dismissed_at' => now(), 'kind' => null, 'category' => 'dismissed', 'needs_review' => false])->save();
    }

    /** Foto dari grup WhatsApp, dilayani setelah pemeriksaan akses (berkas privat). */
    public function whatsappPhoto(\App\Models\WhatsAppPhoto $whatsappPhoto): \Symfony\Component\HttpFoundation\Response
    {
        Gate::authorize('view-checklists');
        abort_unless(\App\Reports\WhatsAppRecap::enabled() && $whatsappPhoto->status === 'ok' && $whatsappPhoto->path, 404);
        $disk = \Illuminate\Support\Facades\Storage::disk(config('checklist.photos.disk'));
        abort_unless($disk->exists($whatsappPhoto->path), 404);
        $headers = ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff'];
        if ($whatsappPhoto->kind === 'video') {
            // Berkas, bukan isi di memori: mendukung permintaan Range (Safari / iPhone menolak memutar video tanpa itu).
            return response()->file($disk->path($whatsappPhoto->path), $headers + ['Content-Type' => 'video/mp4']);
        }

        return response($disk->get($whatsappPhoto->path), 200, $headers + ['Content-Type' => 'image/jpeg']);
    }

    /** Tarik log hari ini dari Aizen sekarang juga (tanpa menunggu tarikan terjadwal 00.30). Dibatasi satu kali per 20 detik untuk semua pengguna. */
    public function syncWhatsapp(): RedirectResponse
    {
        Gate::authorize('view-checklists');
        abort_unless(\App\Reports\WhatsAppRecap::enabled(), 404);
        if (! \App\Reports\WhatsAppRecap::syncing()) {
            return back()->withErrors(['sync' => __('Sinkronisasi WhatsApp dimatikan di Pengaturan.')]);
        }
        if (! \Illuminate\Support\Facades\Cache::add('whatsapp.sync.lock', 1, 20)) {
            return back()->withErrors(['sync' => __('Sinkron baru saja dijalankan. Tunggu beberapa detik.')]);
        }
        try {
            $count = app(\App\Reports\WhatsAppRecap::class)->pull(CarbonImmutable::today()->toDateString());
        } catch (\RuntimeException $e) {
            return back()->withErrors(['sync' => $e->getMessage()]);
        }

        return back()->with('status', __('Sinkron selesai: :n pesan hari ini diterima dari Aizen.', ['n' => $count]));
    }

    /** Siapa yang boleh "Tandai selesai" tugas dari grup: Administrator / HR semua, HOD bila departemen tujuannya ia pegang. */
    public static function canCloseWhatsapp(\App\Models\User $user, ?int $departmentId = null): bool
    {
        return in_array($user->role, [\App\Enums\Role::Admin, \App\Enums\Role::Hr], true)
            || ($user->role === \App\Enums\Role::Hod && ($departmentId === null || in_array($departmentId, $user->issueDepartmentIds(), true)));
    }

    /**
     * Ubah status baris resmi hasil salinan satu pesan grup (Baru / Diambil / Selesai) bila hasil bacaan atau kabar di grup keliru
     * atau tak ada. "Selesai" lewat sini = completion manual (jamnya tidak dihitung di durasi). Hasil edit dikunci dari sinkron ulang
     * (status_edited_at) dan tercatat di Log aplikasi lewat AuditObserver.
     */
    public function statusWhatsapp(Request $request, \App\Models\WhatsAppMessage $whatsappMessage): RedirectResponse
    {
        Gate::authorize('view-checklists');
        $data = $request->validate([
            'status' => ['required', 'in:baru,diambil,selesai,bukan_tugas'],
            'claimer' => ['nullable', 'string', 'max:120'],
            'completer' => ['nullable', 'string', 'max:120'],
        ]);
        $ref = sha1($whatsappMessage->group_id.'|'.$whatsappMessage->message_id);
        $records = collect([RoomIssue::firstWhere('source_ref', $ref)])->filter()->merge(\App\Models\GuestRequest::where('source_ref', 'like', $ref.'#%')->get());
        abort_unless($records->every(fn ($r) => self::canCloseWhatsapp($request->user(), $r->assigned_department_id)) && self::canCloseWhatsapp($request->user()), 403);
        if ($data['status'] === 'bukan_tugas') {
            $this->dismissWhatsapp($request->user(), $whatsappMessage);

            return back()->with('status', __('Ditandai bukan tugas.'));
        }
        abort_if($records->isEmpty(), 404);

        $claimer = trim((string) ($data['claimer'] ?? '')) ?: null;
        $completer = trim((string) ($data['completer'] ?? '')) ?: null;
        $now = now();
        foreach ($records as $r) {
            $base = ['status_edited_at' => $now, 'claimed_by' => null, 'completed_by' => null];
            $r->forceFill(array_merge($base, match ($data['status']) {
                'baru' => ['status' => 'baru', 'claimed_at' => null, 'claimer_name' => null, 'completed_at' => null, 'completer_name' => null, 'completion' => null],
                'diambil' => ['status' => $r::CLAIMED_STATUS, 'claimed_at' => $r->claimed_at ?? $now, 'claimer_name' => $claimer ?? $r->claimer_name,
                    'completed_at' => null, 'completer_name' => null, 'completion' => null],
                'selesai' => ['status' => $r::STATUS_DONE, 'claimed_at' => $r->claimed_at ?? $now, 'claimer_name' => $claimer ?? $r->claimer_name ?? $completer,
                    'completed_at' => $r->completed_at ?? $now, 'completer_name' => $completer ?? $claimer ?? $r->claimer_name, 'completion' => 'manual', 'completed_by' => $request->user()->id],
            }))->save();
        }

        return back()->with('status', __('Status diperbarui.'));
    }

    public function rooms(Request $request): View
    {
        Gate::authorize('view-checklists');
        [$from, $to] = DateRange::fromRequest($request, 30, 92);
        $range = [$from->toDateString(), $to->toDateString()];
        $departmentId = $request->filled('department_id') ? (int) $request->query('department_id') : null;
        $categoryId = $request->filled('category_id') ? (int) $request->query('category_id') : null;

        // Denah (bila ada denah aktif, walau kotaknya belum ditandai) menjadi tampilan bawaan; Daftar = kotak per lantai.
        $plans = \App\Models\FloorPlan::where('is_active', true)->with('areas.room')->orderBy('sort')->orderBy('name')->get();
        $mode = $request->query('tampilan') === 'daftar' || $plans->isEmpty() ? 'daftar' : 'denah';
        $plan = $plans->firstWhere('id', (int) $request->query('denah')) ?? $plans->first();

        return view('laporan.rooms', [
            'from' => $from,
            'to' => $to,
            'today' => CarbonImmutable::today(),
            'departmentId' => $departmentId,
            'categoryId' => $categoryId,
            'departments' => Department::where('is_active', true)->orderBy('sort')->orderBy('name')->get(),
            'categories' => IssueCategory::where('is_active', true)->orderBy('sort')->orderBy('name')->get(),
            'report' => $this->rooms->build($request->user(), $range, $departmentId, $categoryId),
            'threshold' => RoomReport::REPEAT_THRESHOLD,
            'plans' => $plans,
            'plan' => $plan,
            'mode' => $mode,
        ]);
    }

    /** Kendala semua kamar di satu gedung / area (dari kotak gedung di peta kawasan). */
    public function building(Request $request): View
    {
        Gate::authorize('view-checklists');
        [$from, $to] = DateRange::fromRequest($request, 90, 92);
        $name = trim((string) $request->query('nama', ''));
        abort_if($name === '', 404);
        $issues = $this->rooms->buildingHistory($request->user(), $name, [$from->toDateString(), $to->toDateString()]);

        return view('laporan.building', [
            'from' => $from,
            'to' => $to,
            'today' => CarbonImmutable::today(),
            'name' => $name,
            'rooms' => Room::where('building', $name)->orderBy('sort')->orderBy('number')->get(),
            'issues' => $issues,
            'byRoom' => $issues->groupBy('room_id')->map->count(),
        ]);
    }

    /** Riwayat kendala satu kamar dalam rentang. */
    public function room(Request $request, Room $room): View
    {
        Gate::authorize('view-checklists');
        [$from, $to] = DateRange::fromRequest($request, 90, 92);

        return view('laporan.room', [
            'from' => $from,
            'to' => $to,
            'today' => CarbonImmutable::today(),
            'room' => $room,
            'issues' => $this->rooms->history($request->user(), $room, [$from->toDateString(), $to->toDateString()]),
        ]);
    }

    /** Filter departemen dari query; hanya yang boleh diakses pengguna (selain itu diabaikan). */
    private function departmentFilter(Request $request, array $ids): ?int
    {
        $id = $request->filled('department_id') ? (int) $request->query('department_id') : null;

        return $id !== null && in_array($id, $ids, true) ? $id : null;
    }

    /** Ekspor Excel (.xlsx): lembar "Ringkasan" per departemen dan lembar "Checklist" satu baris per checklist dalam rentang. */
    public function export(Request $request): StreamedResponse
    {
        Gate::authorize('view-checklists');
        $user = $request->user();
        [$from, $to] = DateRange::fromRequest($request, 1, 92);
        $report = $this->reports->build($user, $from, $to);
        $ids = $this->reports->departmentIds($user);

        $checklists = Checklist::with(['employee', 'department', 'items'])
            ->whereIn('department_id', $ids)->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')->orderBy('department_id')->orderBy('position_name')->orderBy('id')->get();

        return ExcelReport::download("laporan-{$from->toDateString()}-sampai-{$to->toDateString()}.xlsx", [
            [
                'title' => 'Ringkasan',
                'headers' => ['Departemen', 'Checklist', 'Lengkap (%)', __('Pending'), __('Belum direview'), __('Foto kurang'), __('Staff belum punya checklist')],
                'rows' => collect($report['rows'])->map(fn (array $row) => [$row['name'], $row['checklists'], $row['completion'] ?? '', $row['pending'], $row['unreviewed'], $row['photos'], count($row['missing'])])->values()->all(),
            ],
            ExcelReport::checklistSheet($checklists),
        ]);
    }

    public function storeNote(Request $request): RedirectResponse
    {
        Gate::authorize('view-checklists');
        $user = $request->user();
        $data = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ], ['body.required' => __('Tulis catatannya dulu.')]);

        $departmentId = $data['department_id'] ?? null;
        if ($departmentId !== null) {
            abort_unless($user->canAccessDepartment($departmentId), 403);
        } elseif (! $user->canAccessDepartment(null) || $user->accessibleDepartmentIds() !== null) {
            return back()->withInput()->withErrors(['department_id' => __('Pilih departemen untuk catatan ini.')]);
        }

        ReportNote::create([
            'department_id' => $departmentId,
            'period_from' => $data['from'],
            'period_to' => $data['to'],
            'body' => trim($data['body']),
            'created_by' => $user->id,
        ]);

        return redirect()->route('laporan.index', ['from' => $data['from'], 'to' => $data['to']])->withFragment('catatan')->with('status', __('Catatan ditambahkan.'));
    }

    public function destroyNote(Request $request, ReportNote $note): RedirectResponse
    {
        Gate::authorize('view-checklists');
        abort_unless($note->created_by === $request->user()->id || $request->user()->role->overridesReview(), 403);
        $note->delete();

        return back()->with('status', __('Catatan dihapus.'));
    }
}
