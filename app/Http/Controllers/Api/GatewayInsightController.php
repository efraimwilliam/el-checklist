<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Reports\InsightReport;
use App\Reports\IssueService;
use App\Reports\MonthlyReport;
use App\Reports\ReportService;
use App\Reports\RequestReport;
use App\Reports\RoomReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Modul "Wawasan" di aplikasi mobile untuk akun yang melihat semua departemen (Administrator, HR, GM): analisis dari menu Laporan web.
 * Fase 1: kendala di kamar (Laporan > Peta kamar): kategori tersering, kamar langganan masalah, dan peta panas per lantai.
 */
class GatewayInsightController extends Controller
{
    public function issues(Request $request, RoomReport $rooms): JsonResponse
    {
        abort_unless(Gate::allows('view-checklists') && $request->user()->role->seesAllDepartments(), 403);
        $days = in_array((int) $request->query('hari'), [7, 30, 90], true) ? (int) $request->query('hari') : 30;
        $to = CarbonImmutable::today();
        $from = $to->subDays($days - 1);
        $report = $rooms->build($request->user(), [$from->toDateString(), $to->toDateString()]);

        $cell = fn (array $c) => ['number' => $c['number'], 'building' => $c['building'], 'count' => $c['count'], 'open' => $c['open'], 'urgent' => $c['urgent'], 'recurrent' => $c['recurrent'], 'top' => $c['top']];

        return response()->json([
            'days' => $days,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'total' => $report['total'],
            'open' => $report['open'],
            'recurrences' => $report['recurrences'],
            'avg_hours' => $report['avgHours'],
            'max' => $report['max'],
            'threshold' => RoomReport::REPEAT_THRESHOLD,
            'categories' => array_slice($report['categories'], 0, 10),
            'departments' => array_slice($report['departments'], 0, 10),
            'repeat' => array_map($cell, array_slice($report['repeat'], 0, 15)),
            'floors' => array_map(fn (array $f) => ['floor' => $f['floor'], 'rooms' => array_map($cell, $f['rooms'])], $report['floors']),
        ]);
    }

    /** Wawasan > Insight (Laporan > Insight): permintaan tamu dan kendala sebagai satu cerita operasional, dengan temuan otomatis. */
    public function insight(Request $request, InsightReport $insight): JsonResponse
    {
        [$user, $from, $to, $days] = $this->scope($request);
        $withRequests = Gate::allows('guest-requests');
        $withIssues = Gate::allows('room-issues');
        abort_unless($withRequests || $withIssues, 404);
        $report = $insight->build($user, $from, $to, $withRequests, $withIssues);

        return response()->json(['days' => $days, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'claim_target' => InsightReport::CLAIM_TARGET]
            + array_intersect_key($report, array_flip(['kpi', 'by_hour', 'by_weekday', 'by_department', 'categories', 'kinds', 'rooms', 'recurrent', 'findings']))
            + ['by_staff' => array_slice($report['by_staff'], 0, 8)]);
    }

    /** Wawasan > Permintaan tamu (Laporan > Permintaan tamu): beban kerja dan kecepatan penanganan. */
    public function requests(Request $request, RequestReport $requests): JsonResponse
    {
        [$user, $from, $to, $days] = $this->scope($request);
        abort_unless(Gate::allows('guest-requests'), 404);
        $report = $requests->build($user, $from, $to, null);

        return response()->json(['days' => $days, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'claim_target' => RequestReport::CLAIM_TARGET]
            + array_intersect_key($report, array_flip(['kpi', 'by_hour', 'peak_hour', 'by_weekday', 'by_kind', 'by_department', 'by_room']))
            + [
                'by_staff' => array_slice($report['by_staff'], 0, 10),
                'waiting' => $report['waiting']->map(fn ($r) => ['room' => $r->room?->number, 'label' => $r->kindLabel(), 'minutes' => (int) $r->created_at->diffInMinutes(now())])->values()->all(),
            ]);
    }

    /** Wawasan > Masalah (Laporan > Masalah & Pending): tugas checklist yang paling sering bermasalah, Pending berulang, peta panas per hari, dan alasan Pending. */
    public function problems(Request $request, IssueService $issues, ReportService $reports): JsonResponse
    {
        [$user, $from, $to, $days] = $this->scope($request);
        $ids = $reports->departmentIds($user);
        $range = [$from->toDateString(), $to->toDateString()];

        return response()->json([
            'days' => $days,
            'from' => $range[0],
            'to' => $range[1],
            'streak' => IssueService::CHRONIC_STREAK,
            'count' => IssueService::CHRONIC_COUNT,
            'ranked' => array_slice($issues->ranked($ids, $range), 0, 15),
            'chronic' => array_slice($issues->chronic($ids, $range), 0, 10),
            'heatmap' => $issues->heatmap($ids, $range),
            'reasons' => $issues->reasons($ids, $range, limit: 15),
        ]);
    }

    /** Wawasan > Bulanan (Laporan > Bulanan): skor checklist per bulan (12 bulan) dan per departemen untuk satu bulan. */
    public function monthly(Request $request, MonthlyReport $monthly, ReportService $reports): JsonResponse
    {
        abort_unless(Gate::allows('view-checklists') && $request->user()->role->seesAllDepartments(), 403);
        $ids = $reports->departmentIds($request->user());
        $months = $monthly->months($ids);
        $month = (string) $request->query('bulan');
        if (! in_array($month, array_column($months, 'month'), true)) {
            $month = $months[0]['month'] ?? '';
        }

        return response()->json(['months' => $months, 'month' => $month, 'departments' => $month !== '' ? $monthly->departments($ids, $month) : []]);
    }

    /** @return array{0: User, 1: CarbonImmutable, 2: CarbonImmutable, 3: int} */
    private function scope(Request $request): array
    {
        abort_unless(Gate::allows('view-checklists') && $request->user()->role->seesAllDepartments(), 403);
        $days = in_array((int) $request->query('hari'), [7, 30, 90], true) ? (int) $request->query('hari') : 7;
        $to = CarbonImmutable::today();

        return [$request->user(), $to->subDays($days - 1), $to, $days];
    }
}
