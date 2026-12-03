<?php

namespace App\Http\Controllers\Api;

use App\Enums\ItemStatus;
use App\Http\Controllers\Controller;
use App\Models\Checklist;
use App\Models\GuestRequest;
use App\Models\LostItem;
use App\Models\Room;
use App\Models\RoomIssue;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API BACA-SAJA untuk bot AIZEN (lihat EnsureAizenSignature). Hanya ringkasan angka, status, kamar / tempat, jenis, dan nama pengambil.
 * Tidak pernah memuat isi deskripsi / catatan kendala (bisa berisi nama tamu), foto, isi obrolan, atau PIN / password.
 * Isi katalog() adalah sumber daftar kemampuan di halaman Integrasi AIZEN: kemampuan baru muncul di sana dalam keadaan mati.
 */
class AizenController extends Controller
{
    private const LIMIT = 40;

    public function katalog(): JsonResponse
    {
        $tanggal = ['nama' => 'tanggal', 'tipe' => 'tanggal YYYY-MM-DD', 'wajib' => false, 'deskripsi' => 'Bawaan hari ini (WITA).'];

        return response()->json(['app' => 'checklist', 'versi' => 1, 'kemampuan' => [
            ['kode' => 'ringkasan', 'nama' => 'Ringkasan permintaan dan kendala', 'jenis' => 'baca', 'parameter' => [$tanggal],
                'data' => 'jumlah, status, rata-rata menit sampai diambil dan selesai, jumlah yang masih terbuka',
                'deskripsi' => 'Berapa permintaan tamu dan kendala yang dicatat pada satu tanggal, berapa yang selesai, dan seberapa cepat ditangani.'],
            ['kode' => 'terbuka', 'nama' => 'Permintaan dan kendala terbuka', 'jenis' => 'baca', 'parameter' => [],
                'data' => 'kamar / tempat, jenis, status, pengambil, umur dalam menit (tanpa deskripsi)',
                'deskripsi' => 'Permintaan tamu dan kendala yang belum selesai sekarang, beserta siapa yang mengambil.'],
            ['kode' => 'checklist', 'nama' => 'Progres checklist', 'jenis' => 'baca', 'parameter' => [$tanggal,
                ['nama' => 'departemen', 'tipe' => 'teks', 'wajib' => false, 'deskripsi' => 'Kode atau nama departemen; kosong = semua.']],
                'data' => 'per departemen: jumlah checklist, skor rata-rata, tugas done / ongoing / pending, status review',
                'deskripsi' => 'Progres checklist kerja per departemen pada satu tanggal.'],
            ['kode' => 'kamar', 'nama' => 'Riwayat satu kamar', 'jenis' => 'baca', 'parameter' => [
                ['nama' => 'cari', 'tipe' => 'teks', 'wajib' => true, 'deskripsi' => 'Nomor kamar, mis. "1206".']],
                'data' => 'kendala dan permintaan kamar itu 7 hari terakhir (jenis, status, waktu; tanpa deskripsi)',
                'deskripsi' => 'Kendala dan permintaan tamu untuk satu kamar dalam 7 hari terakhir.'],
            ['kode' => 'tertinggal', 'nama' => 'Barang tertinggal', 'jenis' => 'baca', 'parameter' => [],
                'data' => 'tempat, deskripsi barang, lama disimpan',
                'deskripsi' => 'Barang tertinggal yang sedang disimpan dan belum diambil.'],
        ]]);
    }

    public function ringkasan(Request $request): JsonResponse
    {
        $date = $this->date($request);
        $reqs = GuestRequest::whereDate('created_at', $date)->get();
        $issues = RoomIssue::whereDate('created_at', $date)->get();
        $avg = fn ($v) => $v->isEmpty() ? null : (int) round($v->avg());

        return response()->json(['tanggal' => $date->toDateString(),
            'permintaan' => ['dicatat' => $reqs->count(), 'selesai' => $reqs->filter->isDone()->count(),
                'menit_sampai_diambil' => $avg($reqs->map->minutesToClaim()->filter(fn ($m) => $m !== null)),
                'menit_sampai_selesai' => $avg($reqs->map->minutesToDone()->filter(fn ($m) => $m !== null))],
            'kendala' => ['dicatat' => $issues->count()] + $issues->countBy('status')->all() + array_fill_keys(RoomIssue::STATUSES, 0),
            'terbuka_sekarang' => ['permintaan' => GuestRequest::where('status', '!=', GuestRequest::STATUS_DONE)->count(),
                'kendala' => RoomIssue::where('status', '!=', RoomIssue::STATUS_DONE)->count()]]);
    }

    public function terbuka(): JsonResponse
    {
        $reqs = GuestRequest::with(['room', 'claimer.employee'])->where('status', '!=', GuestRequest::STATUS_DONE)->orderBy('id')->limit(self::LIMIT)->get()
            ->map(fn (GuestRequest $r) => ['tempat' => 'Kamar '.$r->room?->number, 'jenis' => $r->label(), 'status' => $r->status, 'mendesak' => $r->priority === 'mendesak',
                'pengambil' => $r->claimer?->name(), 'umur_menit' => (int) $r->created_at->diffInMinutes(now())]);
        $issues = RoomIssue::with(['room', 'category', 'claimer.employee'])->where('status', '!=', RoomIssue::STATUS_DONE)->orderBy('id')->limit(self::LIMIT)->get()
            ->map(fn (RoomIssue $i) => ['tempat' => $i->placeTitle(), 'jenis' => $i->category?->name, 'status' => $i->status, 'mendesak' => $i->priority === 'mendesak',
                'pengambil' => $i->claimer?->name(), 'umur_menit' => (int) $i->created_at->diffInMinutes(now())]);

        return response()->json(['jumlah' => ['permintaan' => $reqs->count(), 'kendala' => $issues->count()], 'permintaan' => $reqs, 'kendala' => $issues]);
    }

    public function checklist(Request $request): JsonResponse
    {
        $date = $this->date($request);
        $dept = mb_strtolower($request->validate(['departemen' => ['nullable', 'string', 'max:60']])['departemen'] ?? '');
        $rows = Checklist::with(['items', 'department', 'employee'])->whereDate('date', $date)
            ->when($dept !== '', fn ($q) => $q->whereHas('department', fn ($d) => $d->whereRaw('LOWER(code) = ?', [$dept])->orWhereRaw('LOWER(name) = ?', [$dept])))->get();

        $out = $rows->groupBy(fn (Checklist $c) => $c->department?->name ?? '-')->sortKeys()->map(function ($list) {
            $items = $list->flatMap->items;
            $scores = $list->map->score()->filter(fn ($s) => $s !== null);

            return ['checklist' => $list->count(), 'skor_rata' => $scores->isEmpty() ? null : (int) round($scores->avg()),
                'done' => $items->where('status', ItemStatus::Done)->count(), 'ongoing' => $items->where('status', ItemStatus::Ongoing)->count(),
                'pending' => $items->where('status', ItemStatus::Pending)->count(), 'belum_diisi' => $items->whereNull('status')->count(),
                'direview_hod' => $list->filter->isHodReviewed()->count(), 'direview_gm_hr' => $list->filter->isReviewed()->count(),
                'dengan_pending' => $list->filter(fn (Checklist $c) => $c->counts()['pending'] > 0)->map(fn (Checklist $c) => ['nama' => $c->employee?->name, 'jabatan' => $c->position_name, 'pending' => $c->counts()['pending']])->values()->take(10)];
        });

        return response()->json(['tanggal' => $date->toDateString(), 'jumlah_checklist' => $rows->count(), 'departemen' => $out]);
    }

    public function kamar(Request $request): JsonResponse
    {
        $nomor = $request->validate(['cari' => ['required', 'string', 'max:20']])['cari'];
        $room = Room::where('number', $nomor)->first();
        if (! $room) {
            return response()->json(['kamar' => $nomor, 'ditemukan' => false, 'kendala' => [], 'permintaan' => []]);
        }
        $since = now()->subDays(7);

        return response()->json(['kamar' => $room->number, 'ditemukan' => true,
            'kendala' => RoomIssue::with('category')->where('room_id', $room->id)->where('created_at', '>=', $since)->orderByDesc('id')->limit(self::LIMIT)->get()
                ->map(fn (RoomIssue $i) => ['jenis' => $i->category?->name, 'status' => $i->status, 'dicatat' => $i->created_at->toDateTimeString()]),
            'permintaan' => GuestRequest::where('room_id', $room->id)->where('created_at', '>=', $since)->orderByDesc('id')->limit(self::LIMIT)->get()
                ->map(fn (GuestRequest $r) => ['jenis' => $r->label(), 'status' => $r->status, 'dicatat' => $r->created_at->toDateTimeString()])]);
    }

    public function tertinggal(): JsonResponse
    {
        $rows = LostItem::with('room')->where('status', LostItem::STATUS_STORED)->orderBy('id')->limit(self::LIMIT)->get()
            ->map(fn (LostItem $l) => ['tempat' => $l->placeTitle(), 'barang' => $l->description, 'hari_disimpan' => (int) $l->found_at->diffInDays(now())]);

        return response()->json(['jumlah' => $rows->count(), 'barang' => $rows]);
    }

    private function date(Request $request): CarbonImmutable
    {
        $v = $request->validate(['tanggal' => ['nullable', 'date_format:Y-m-d']]);

        return CarbonImmutable::parse($v['tanggal'] ?? now()->toDateString())->startOfDay();
    }
}
