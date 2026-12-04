<?php

namespace App\Reports;

use App\Models\GuestRequest;
use App\Models\RoomIssue;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Laporan > Insight: Permintaan tamu + Kendala (semua sumber, terutama grup WhatsApp) dibaca sebagai satu cerita operasional:
 * kecepatan, disiplin konfirmasi selesai, beban per jam / hari, kamar dan kategori yang bermasalah, serta temuan otomatis berupa kalimat.
 * Durasi HANYA dari selesai yang dikonfirmasi (completion kosong); yang ditutup sistem / manual dihitung terpisah.
 * Hak lihat = visibleTo tiap model; periode pembanding = rentang sama panjang tepat sebelumnya.
 */
class InsightReport
{
    /** Diambil dalam batas ini (menit) dianggap cepat; sama dengan Laporan Permintaan tamu. */
    public const CLAIM_TARGET = RequestReport::CLAIM_TARGET;

    /** @return array<string, mixed> */
    public function build(User $user, CarbonImmutable $from, CarbonImmutable $to, bool $withRequests, bool $withIssues): array
    {
        $days = (int) $from->diffInDays($to) + 1;
        $prevFrom = $from->subDays($days);
        $prevTo = $from->subDay();

        $load = fn (CarbonImmutable $a, CarbonImmutable $b) => $this->tasks($user, $a, $b, $withRequests, $withIssues);
        $rows = $load($from, $to);
        $previous = $load($prevFrom, $prevTo);

        $closed = $rows->filter(fn ($t) => $t['done']);
        $confirmed = $closed->filter(fn ($t) => $t['completion'] === null);
        $auto = $closed->where('completion', 'auto');
        $manual = $closed->where('completion', 'manual');
        $claims = $rows->pluck('claim_min')->filter(fn ($m) => $m !== null)->values();
        $works = $confirmed->pluck('work_min')->filter(fn ($m) => $m !== null)->values();

        $kpi = [
            'total' => $rows->count(), 'previous_total' => $previous->count(),
            'requests' => $rows->where('type', 'request')->count(), 'issues' => $rows->where('type', 'issue')->count(),
            'whatsapp' => $rows->where('source', 'whatsapp')->count(),
            'open' => $rows->where('done', false)->count(),
            'awaiting' => $rows->where('awaiting', true)->count(),
            'confirmed' => $confirmed->count(), 'auto' => $auto->count(), 'manual' => $manual->count(),
            'confirm_rate' => $closed->isEmpty() ? null : (int) round($confirmed->count() / $closed->count() * 100),
            'claim_median' => $this->median($claims), 'work_median' => $this->median($works),
            'fast_rate' => $claims->isEmpty() ? null : (int) round($claims->filter(fn ($m) => $m <= self::CLAIM_TARGET)->count() / $claims->count() * 100),
        ];

        $byHour = collect(range(0, 23))->mapWithKeys(fn ($h) => [$h => $rows->filter(fn ($t) => $t['at']->hour === $h)->count()])->all();
        $byWeekday = collect(range(1, 7))->mapWithKeys(fn ($d) => [$d => $rows->filter(fn ($t) => (int) $t['at']->format('N') === $d)->count()])->all();

        $byStaff = $rows->filter(fn ($t) => $t['who'] !== null)->groupBy('who')->map(function (Collection $items, string $who) {
            $c = $items->filter(fn ($t) => $t['done']);

            return ['name' => $who, 'taken' => $items->count(), 'confirmed' => $c->where('completion', null)->count(), 'auto' => $c->where('completion', 'auto')->count(),
                'manual' => $c->where('completion', 'manual')->count(), 'open' => $items->where('done', false)->count(),
                'claim' => $this->median($items->pluck('claim_min')->filter(fn ($m) => $m !== null)->values()),
                'work' => $this->median($c->where('completion', null)->pluck('work_min')->filter(fn ($m) => $m !== null)->values())];
        })->sortByDesc('taken')->take(15)->values()->all();

        $byDepartment = $rows->groupBy(fn ($t) => $t['department'] ?? __('Belum ditugaskan'))->map(function (Collection $items, string $name) {
            $c = $items->filter(fn ($t) => $t['done']);

            return ['name' => $name, 'count' => $items->count(), 'open' => $items->where('done', false)->count(),
                'claim' => $this->median($items->pluck('claim_min')->filter(fn ($m) => $m !== null)->values()),
                'confirm_rate' => $c->isEmpty() ? null : (int) round($c->where('completion', null)->count() / $c->count() * 100)];
        })->sortByDesc('count')->values()->all();

        $trend = fn (string $type) => $rows->where('type', $type)->groupBy('label')->map(function (Collection $items, string $label) use ($previous, $type) {
            $before = $previous->where('type', $type)->where('label', $label)->count();

            return ['label' => $label, 'count' => $items->count(), 'previous' => $before, 'delta' => $items->count() - $before];
        })->sortByDesc('count')->take(10)->values()->all();
        $categories = $trend('issue');
        $kinds = $trend('request');

        $rooms = $rows->filter(fn ($t) => $t['room'] !== null)->groupBy('room')->map(fn (Collection $items, string $room) => [
            'room' => $room, 'count' => $items->count(), 'issues' => $items->where('type', 'issue')->count(), 'requests' => $items->where('type', 'request')->count(),
            'top' => $items->groupBy('label')->map->count()->sortDesc()->keys()->first(),
        ])->sortByDesc('count')->take(10)->values()->all();

        return [
            'kpi' => $kpi, 'by_hour' => $byHour, 'by_weekday' => $byWeekday, 'by_staff' => $byStaff, 'by_department' => $byDepartment,
            'categories' => $categories, 'kinds' => $kinds, 'rooms' => $rooms, 'recurrent' => $rows->where('type', 'issue')->where('recurrence', '>', 1)->count(),
            'findings' => $this->findings($kpi, $byHour, $byWeekday, $categories, $rooms),
        ];
    }

    /** Temuan otomatis berupa kalimat; hanya yang cukup berdasar data (tidak mengarang dari angka kecil). */
    private function findings(array $kpi, array $byHour, array $byWeekday, array $categories, array $rooms): array
    {
        $out = [];
        $dayNames = [1 => __('Senin'), 2 => __('Selasa'), 3 => __('Rabu'), 4 => __('Kamis'), 5 => __('Jumat'), 6 => __('Sabtu'), 7 => __('Minggu')];
        if ($kpi['total'] >= 10) {
            $hour = array_search(max($byHour), $byHour);
            $day = array_search(max($byWeekday), $byWeekday);
            $out[] = __('Paling sibuk pukul :h (:n tugas) dan hari :d (:m tugas).', ['h' => sprintf('%02d.00', $hour), 'n' => $byHour[$hour], 'd' => $dayNames[$day], 'm' => $byWeekday[$day]]);
        }
        if ($kpi['previous_total'] >= 10 && abs($kpi['total'] - $kpi['previous_total']) / $kpi['previous_total'] >= 0.25) {
            $pct = (int) round(($kpi['total'] - $kpi['previous_total']) / $kpi['previous_total'] * 100);
            $out[] = __('Jumlah tugas :arah :p% dibanding periode sebelumnya (:a menjadi :b).', ['arah' => $pct > 0 ? __('naik') : __('turun'), 'p' => abs($pct), 'a' => $kpi['previous_total'], 'b' => $kpi['total']]);
        }
        foreach ($categories as $c) {
            if ($c['delta'] >= 3 && $c['delta'] >= $c['previous'] * 0.5) {
                $out[] = __('Kendala :c naik dari :a menjadi :b dibanding periode sebelumnya.', ['c' => $c['label'], 'a' => $c['previous'], 'b' => $c['count']]);
            }
        }
        foreach (array_filter($rooms, fn ($r) => $r['issues'] >= 3) as $r) {
            $out[] = __('Kamar :r punya :n kendala (terbanyak: :t); layak diperiksa menyeluruh.', ['r' => $r['room'], 'n' => $r['issues'], 't' => $r['top']]);
        }
        if ($kpi['claim_median'] !== null && $kpi['claim_median'] > self::CLAIM_TARGET) {
            $out[] = __('Median waktu sampai diambil :n menit, di atas target :t menit.', ['n' => $kpi['claim_median'], 't' => self::CLAIM_TARGET]);
        }
        if ($kpi['confirm_rate'] !== null && $kpi['confirm_rate'] < 70 && ($kpi['auto'] + $kpi['manual'] + $kpi['confirmed']) >= 10) {
            $out[] = __('Hanya :p% tugas selesai yang dikonfirmasi di grup; sisanya ditutup sistem / manual, jadi durasinya tidak bisa dipercaya. Biasakan membalas "done" dengan Reply.', ['p' => $kpi['confirm_rate']]);
        }
        if ($kpi['awaiting'] > 0) {
            $out[] = __(':n tugas sudah diambil tapi belum ada kabar selesai (menunggu konfirmasi).', ['n' => $kpi['awaiting']]);
        }

        return $out;
    }

    /** @return Collection<int, array<string, mixed>> permintaan + kendala yang boleh dilihat pengguna, bentuk seragam */
    private function tasks(User $user, CarbonImmutable $from, CarbonImmutable $to, bool $withRequests, bool $withIssues): Collection
    {
        $range = [$from->startOfDay(), $to->endOfDay()];
        $mins = fn ($a, $b) => $a && $b ? (int) round($a->diffInSeconds($b) / 60) : null;
        $out = collect();
        if ($withRequests) {
            GuestRequest::visibleTo($user)->with(['room', 'department', 'claimer.employee'])->whereBetween('created_at', $range)->get()->each(fn (GuestRequest $r) => $out->push([
                'type' => 'request', 'at' => $r->created_at, 'room' => $r->room?->number, 'label' => $r->kindLabel(), 'department' => $r->department?->name, 'source' => $r->source,
                'done' => $r->isDone(), 'completion' => $r->completion, 'awaiting' => $r->awaitingConfirmation(), 'recurrence' => 1,
                'who' => $r->claimer?->name() ?? $r->claimer_name, 'claim_min' => $mins($r->created_at, $r->claimed_at), 'work_min' => $mins($r->claimed_at, $r->completed_at),
            ]));
        }
        if ($withIssues) {
            RoomIssue::visibleTo($user)->with(['room', 'category', 'department', 'claimer.employee'])->whereBetween('created_at', $range)->get()->each(fn (RoomIssue $i) => $out->push([
                'type' => 'issue', 'at' => $i->created_at, 'room' => $i->room?->number, 'label' => $i->category?->name ?? __('Tanpa kategori'), 'department' => $i->department?->name, 'source' => $i->source,
                'done' => $i->isDone(), 'completion' => $i->completion, 'awaiting' => $i->awaitingConfirmation(), 'recurrence' => (int) $i->recurrence,
                'who' => $i->claimer?->name() ?? $i->claimer_name, 'claim_min' => $mins($i->created_at, $i->claimed_at), 'work_min' => $mins($i->claimed_at, $i->completed_at),
            ]));
        }

        return $out;
    }

    private function median(Collection $values): ?int
    {
        if ($values->isEmpty()) {
            return null;
        }
        $sorted = $values->sort()->values();
        $mid = intdiv($sorted->count(), 2);

        return (int) round($sorted->count() % 2 ? $sorted[$mid] : ($sorted[$mid - 1] + $sorted[$mid]) / 2);
    }
}
