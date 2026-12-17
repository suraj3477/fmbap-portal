<?php

namespace App\Http\Controllers;

use App\Exports\FmbapMisReportExport;
use App\Exports\ProjectMonitoringExport;
use App\Exports\TicketStatusExport;
use App\Models\PaymentRequest;
use App\Models\ProgressReport;
use App\Models\Scheme;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class MisAnalyticsController extends Controller
{
    /**
     * Ensure Executive MIS report is only accessible to BB and MoJS (and Super Admin), rejecting State users.
     */
    protected function authorizeMisAccess(): void
    {
        $user = auth()->user();
        if (!$user || !$user->canViewMisReport()) {
            abort(403, 'Unauthorized access. The Executive MIS Report is only accessible to Brahmaputra Board and Ministry of Jal Shakti (MoJS).');
        }
    }

    /**
     * Executive MIS Analytics & Strategic Intelligence Cockpit
     */
    public function index(Request $request)
    {
        $this->authorizeMisAccess();

        $user = auth()->user();
        $selectedState   = $request->query('state', 'ALL');
        $availableStates = collect()
            ->merge(Scheme::whereNotNull('state')->distinct()->pluck('state'))
            ->merge(\App\Models\FmbapStatePlanSummary::orderBy('sl_no')->pluck('state'))
            ->filter()
            ->unique()
            ->sort()
            ->values();
        $availableBasins = Scheme::whereNotNull('river_basin')->distinct()->pluck('river_basin')->filter()->sort()->values();

        $selectedBasin  = $request->query('basin', 'ALL');
        $selectedStatus = $request->query('status', 'ALL');
        $selectedFY     = $request->query('fy', 'ALL');

        $analytics = $this->computeAnalytics($selectedState, $selectedBasin, $selectedStatus, $selectedFY);

        return Inertia::render('Analytics/Index', [
            'analytics'         => $analytics,
            'filters'           => [
                'state'  => $selectedState,
                'basin'  => $selectedBasin,
                'status' => $selectedStatus,
                'fy'     => $selectedFY,
            ],
            'availableStates'   => $availableStates,
            'availableBasins'   => $availableBasins,
            'userRole'          => $user?->role,
        ]);
    }

    /**
     * Download Parliamentary / Executive Excel Spreadsheet
     */
    public function exportExcel(Request $request)
    {
        $this->authorizeMisAccess();

        $state  = $request->query('state', 'ALL');
        $basin  = $request->query('basin');
        $status = $request->query('status');

        $fileName = 'FMBAP_Parliamentary_MIS_Report_' . date('Ymd_His') . '.xlsx';
        return Excel::download(new FmbapMisReportExport($state === 'ALL' ? null : $state, $basin, $status), $fileName);
    }

    /**
     * Download Simple Ticket Status & Pendency Excel
     */
    public function exportTicketsExcel(Request $request)
    {
        $this->authorizeMisAccess();

        $state       = $request->query('state', 'ALL');
        $status      = $request->query('status');
        $pendingWith = $request->query('pending_with');

        $fileName = 'FMBAP_Ticket_Status_Tracker_' . date('Ymd_His') . '.xlsx';
        return Excel::download(new TicketStatusExport($state === 'ALL' ? null : $state, $status, $pendingWith), $fileName);
    }

    /**
     * Download Project Status & Pendency Monitoring Excel Spreadsheet
     */
    public function exportProjectMonitoringExcel(Request $request)
    {
        $this->authorizeMisAccess();

        $state       = $request->query('state', 'ALL');
        $basin       = $request->query('basin');
        $status      = $request->query('status');
        $pendingWith = $request->query('pending_with');

        $fileName = 'FMBAP_Project_Monitoring_Report_' . date('Ymd_His') . '.xlsx';
        return Excel::download(new ProjectMonitoringExport($state === 'ALL' ? null : $state, $basin, $status, $pendingWith), $fileName);
    }

    /**
     * Download Official Executive Briefing PDF Note
     */
    public function exportPdf(Request $request)
    {
        $this->authorizeMisAccess();

        $state  = $request->query('state', 'ALL');
        $basin  = $request->query('basin', 'ALL');
        $status = $request->query('status', 'ALL');
        $fy     = $request->query('fy', 'ALL');

        $analytics = $this->computeAnalytics($state, $basin, $status, $fy);

        $pdf = Pdf::loadView('pdf.mis_report', [
            'macro'                => $analytics['macro'],
            'state_scorecard'      => $analytics['state_scorecard'],
            'state_plan_summaries' => $analytics['state_plan_summaries'],
            'basin_matrix'         => $analytics['basin_matrix'],
            'bottlenecks'          => $analytics['bottlenecks'],
            'discrepancies'        => $analytics['discrepancies'],
            'category_matrix'      => $analytics['category_matrix'],
            'filters'              => [
                'state' => $state,
                'basin' => $basin,
            ],
            'generated_at'         => now()->format('d M Y, H:i \I\S\T'),
        ])->setPaper('a4', 'portrait')
          ->setOption(['isHtml5ParserEnabled' => true, 'isRemoteEnabled' => true]);

        return $pdf->download('FMBAP_Executive_Briefing_Note_' . date('Ymd') . '.pdf');
    }

    /**
     * Aggregate portfolio metrics with multi-dimensional intelligence
     */
    protected function computeAnalytics(string $selectedState = 'ALL', string $selectedBasin = 'ALL', string $selectedStatus = 'ALL', string $selectedFY = 'ALL'): array
    {
        $user = auth()->user();

        $query = Scheme::query()->with([
            'paymentRequests.bbMonitoringReport',
            'progressReports' => fn($q) => $q->latest()->limit(3),
            'fmbapProject',
        ])->orderByDesc('updated_at')->orderByDesc('id');

        if ($selectedState !== 'ALL') {
            $query->where('state', $selectedState);
        }
        if ($selectedBasin !== 'ALL') {
            $query->where('river_basin', $selectedBasin);
        }
        if ($selectedStatus === 'COMPLETED') {
            $query->where(function ($q) {
                $q->where('physical_status', 'Completed')->orWhere('physical_progress_pct', '>=', 100);
            });
        } elseif ($selectedStatus === 'ONGOING') {
            $query->where('physical_status', '!=', 'Completed')->where('physical_progress_pct', '<', 100);
        }

        $schemes = $query->get();

        // ── 1. Macro KPIs ────────────────────────────────────────────────────────
        $totalSchemes   = $schemes->count();
        $completedCount = $schemes->filter(fn($s) => $s->physical_status === 'Completed' || (float)$s->physical_progress_pct >= 100)->count();
        $stalledCount   = $schemes->filter(fn($s) => (float)$s->physical_progress_pct < 20 && stripos($s->physical_status ?? '', 'Stalled') !== false)->count();
        $ongoingCount   = max(0, $totalSchemes - $completedCount);

        $totalSanctionedCr = (float) $schemes->sum('sanctioned_amount_cr');
        $totalCentralShareCr = $schemes->reduce(function ($acc, $s) {
            if ($s->central_share_cr !== null && (float) $s->central_share_cr > 0) {
                return $acc + (float) $s->central_share_cr;
            }
            $pct = (float) ($s->central_share_pct ?: 90);
            return $acc + ((float) $s->sanctioned_amount_cr * ($pct / 100));
        }, 0);
        $totalStateShareCr = max(0, $totalSanctionedCr - $totalCentralShareCr);

        // Filter payment requests aligned with selected state
        $prQuery = PaymentRequest::forUser($user)->where('status', PaymentRequest::STATUS_APPROVED);
        if ($selectedState !== 'ALL') {
            $prQuery->where('state', $selectedState);
        }
        $approvedRequests = $prQuery->get();

        $approvedClaimsCr = (float) $approvedRequests->sum(function($r) {
            return $r->approved_amount_cr !== null ? (float)$r->approved_amount_cr : (float)$r->requested_amount_cr;
        });
        $baselineUtilisedCsCr = round(((float) $schemes->sum('fund_utilised_cs_lakh')) / 100, 2);
        $totalReleasedCr = round($baselineUtilisedCsCr + $approvedClaimsCr, 2);

        if ($totalReleasedCr <= 0) {
            $fmbapQuery = \App\Models\FmbapProject::query();
            if ($selectedState !== 'ALL') {
                $fmbapQuery->where('state', $selectedState);
            }
            $totalReleasedCr = (float) $fmbapQuery->sum('released_central_share_cr');
        }

        if ($totalReleasedCr <= 0 && $selectedState !== 'ALL') {
            $totalReleasedCr = (float) \App\Models\FmbapStatePlanSummary::where('state', $selectedState)->value('total_released_cr');
        }

        $totalCurtailmentCr = (float) $approvedRequests->sum(fn($r) => (float)($r->deduction_amount_cr ?? 0));
        $disbursalVelocity  = $totalCentralShareCr > 0 ? round(($totalReleasedCr / $totalCentralShareCr) * 100, 1) : 0;
        $avgPhysicalProgress = $totalSchemes > 0 ? round((float) $schemes->avg('physical_progress_pct'), 1) : 0;

        // Estimated unspent balance at State SNA
        $totalUtilizedCentral = $schemes->sum(fn($s) => ((float)($s->fund_utilised_cs_lakh ?? 0)) / 100);
        $unspentBalanceCr = max(0, round($totalReleasedCr - $totalUtilizedCentral, 2));

        // UC compliance: count of approved claims with UC uploaded
        $approvedWithUcCount = $approvedRequests->filter(fn($r) => !empty($r->utilization_certificate_path))->count();
        $ucCompliancePct = $approvedRequests->count() > 0 ? round(($approvedWithUcCount / $approvedRequests->count()) * 100, 1) : 100;

        // ── 2. State-Wise Performance Scorecard & Composite Index (CPI) ──────────
        $allStates = Scheme::forUser($user)->whereNotNull('state')->distinct()->pluck('state')->filter()->sort();
        $stateScorecard = [];

        foreach ($allStates as $st) {
            $stSchemes = $schemes->where('state', $st);
            if ($stSchemes->isEmpty() && $selectedState !== 'ALL' && $selectedState !== $st) {
                continue;
            }

            $stCount = $stSchemes->count();
            if ($stCount === 0) continue;

            $stSanctioned = (float) $stSchemes->sum('sanctioned_amount_cr');
            $stCentralOutlay = $stSchemes->reduce(function ($acc, $s) {
                if ($s->central_share_cr !== null && (float) $s->central_share_cr > 0) {
                    return $acc + (float) $s->central_share_cr;
                }
                $pct = (float) ($s->central_share_pct ?: 90);
                return $acc + ((float) $s->sanctioned_amount_cr * ($pct / 100));
            }, 0);
            $stStateOutlay = max(0, $stSanctioned - $stCentralOutlay);

            $stBaselineCs = round(((float) $stSchemes->sum('fund_utilised_cs_lakh')) / 100, 2);
            $stClaimsApproved = (float) PaymentRequest::where('state', $st)
                ->where('status', PaymentRequest::STATUS_APPROVED)
                ->get()
                ->sum(function($r) {
                    return $r->approved_amount_cr !== null ? (float)$r->approved_amount_cr : (float)$r->requested_amount_cr;
                });
            $stApprovedReqs = round($stBaselineCs + $stClaimsApproved, 2);
            if ($stApprovedReqs <= 0) {
                $stApprovedReqs = (float) \App\Models\FmbapProject::where('state', $st)->sum('released_central_share_cr');
            }

            $stDisbursalPct = $stCentralOutlay > 0 ? round(($stApprovedReqs / $stCentralOutlay) * 100, 1) : 0;
            $stAvgPhysical  = round((float) $stSchemes->avg('physical_progress_pct'), 1);
            $stCompleted    = $stSchemes->filter(fn($s) => $s->physical_status === 'Completed' || (float)$s->physical_progress_pct >= 100)->count();
            $stOngoing      = max(0, $stCount - $stCompleted);
            $stCompletionRatio = $stCount > 0 ? round(($stCompleted / $stCount) * 100, 1) : 0;

            $pendingClaims = PaymentRequest::where('state', $st)
                ->whereIn('status', [
                    PaymentRequest::STATUS_SUBMITTED_TO_BB,
                    PaymentRequest::STATUS_BB_MONITORING,
                    PaymentRequest::STATUS_FORWARDED_TO_MOJS,
                    PaymentRequest::STATUS_NEEDS_CORRECTION,
                ])
                ->count();

            $totalClaims = PaymentRequest::where('state', $st)->count();
            $claimClearanceRate = $totalClaims > 0 ? round((($totalClaims - $pendingClaims) / $totalClaims) * 100, 1) : 100;

            // Composite Performance Index (CPI) Formulation:
            // 40% Physical Progress + 35% Disbursal Velocity + 15% Completion Ratio + 10% Claim Clearance
            $cpiScore = round(
                (0.40 * min(100, $stAvgPhysical)) +
                (0.35 * min(100, $stDisbursalPct)) +
                (0.15 * min(100, $stCompletionRatio)) +
                (0.10 * min(100, $claimClearanceRate)),
                1
            );

            // Tier Classification based on CPI
            if ($cpiScore >= 75) {
                $tier = 'Tier 1 (Leader / Benchmark)';
            } elseif ($cpiScore >= 50) {
                $tier = 'Tier 2 (Progressive / On Track)';
            } else {
                $tier = 'Tier 3 (Critical Attention Required)';
            }

            // Districts and Divisions breakdown
            $divisions = $stSchemes->pluck('division')->filter()->unique()->values()->all();
            $districts = $stSchemes->pluck('district')->filter()->unique()->values()->all();

            $stateScorecard[] = [
                'state_name'           => $st,
                'schemes_count'        => $stCount,
                'sanctioned_cr'        => round($stSanctioned, 2),
                'central_outlay_cr'    => round($stCentralOutlay, 2),
                'state_outlay_cr'      => round($stStateOutlay, 2),
                'released_cr'          => round($stApprovedReqs, 2),
                'disbursal_pct'        => $stDisbursalPct,
                'avg_physical_pct'     => $stAvgPhysical,
                'completed_count'      => $stCompleted,
                'ongoing_count'        => $stOngoing,
                'pending_claims_count' => $pendingClaims,
                'cpi_score'            => $cpiScore,
                'tier'                 => $tier,
                'divisions_count'      => count($divisions),
                'districts_count'      => count($districts),
            ];
        }

        // Sort states by highest Composite Performance Index (CPI) first
        usort($stateScorecard, fn($a, $b) => $b['cpi_score'] <=> $a['cpi_score']);

        // Include any abstract-only jurisdiction (e.g. Meghalaya: XI Plan ₹3.81 Cr release, 0 scheme rows)
        $representedStates = collect($stateScorecard)->pluck('state_name')->all();
        $abstractExtras = \App\Models\FmbapStatePlanSummary::orderBy('sl_no')->get();
        foreach ($abstractExtras as $abs) {
            if (in_array($abs->state, $representedStates, true)) {
                continue;
            }
            if ($selectedState !== 'ALL' && $selectedState !== $abs->state) {
                continue;
            }
            if ($user && $user->isState() && $user->state !== $abs->state) {
                continue;
            }
            $stateScorecard[] = [
                'state_name'           => $abs->state,
                'schemes_count'        => 0,
                'sanctioned_cr'        => round((float) $abs->total_xi_xii_cost_cr + (float) $abs->beyond_xii_cost_cr, 2),
                'central_outlay_cr'    => 0.0,
                'state_outlay_cr'      => 0.0,
                'released_cr'          => round((float) $abs->total_released_cr, 2),
                'disbursal_pct'        => 100.0,
                'avg_physical_pct'     => 100.0,
                'completed_count'      => 0,
                'ongoing_count'        => 0,
                'pending_claims_count' => 0,
                'cpi_score'            => 0.0,
                'tier'                 => 'Abstract Only (XI Plan Release)',
                'divisions_count'      => 0,
                'districts_count'      => 0,
            ];
        }

        // ── 3. River Basin Matrix ────────────────────────────────────────────────
        $basinMatrix = [];
        $allBasins = Scheme::forUser($user)->whereNotNull('river_basin')->distinct()->pluck('river_basin')->filter()->sort();

        foreach ($allBasins as $basin) {
            $bSchemes = $schemes->where('river_basin', $basin);
            if ($bSchemes->isEmpty()) continue;

            $bSanctioned = (float) $bSchemes->sum('sanctioned_amount_cr');
            $bCompleted  = $bSchemes->filter(fn($s) => $s->physical_status === 'Completed' || (float)$s->physical_progress_pct >= 100)->count();

            $basinMatrix[] = [
                'basin_name'        => $basin,
                'schemes_count'     => $bSchemes->count(),
                'completed_count'   => $bCompleted,
                'sanctioned_cr'     => round($bSanctioned, 2),
                'avg_physical_pct'  => round((float) $bSchemes->avg('physical_progress_pct'), 1),
            ];
        }
        usort($basinMatrix, fn($a, $b) => $b['sanctioned_cr'] <=> $a['sanctioned_cr']);

        // ── 4. Physical Progress Donut Distribution ──────────────────────────────
        $p100 = $schemes->filter(fn($s) => (float)$s->physical_progress_pct >= 100)->count();
        $p75  = $schemes->filter(fn($s) => (float)$s->physical_progress_pct >= 75 && (float)$s->physical_progress_pct < 100)->count();
        $p50  = $schemes->filter(fn($s) => (float)$s->physical_progress_pct >= 50 && (float)$s->physical_progress_pct < 75)->count();
        $p25  = $schemes->filter(fn($s) => (float)$s->physical_progress_pct >= 25 && (float)$s->physical_progress_pct < 50)->count();
        $p0   = $schemes->filter(fn($s) => (float)$s->physical_progress_pct < 25)->count();

        $progressDistribution = [
            'completed_100'        => ['label' => '100% Completed', 'count' => $p100, 'pct' => $totalSchemes > 0 ? round(($p100 / $totalSchemes) * 100, 1) : 0, 'color' => '#10B981'],
            'near_completion_75_99'=> ['label' => '75% - 99% Near Completion', 'count' => $p75, 'pct' => $totalSchemes > 0 ? round(($p75 / $totalSchemes) * 100, 1) : 0, 'color' => '#0F4C9F'],
            'advance_50_74'        => ['label' => '50% - 74% Advance Stage', 'count' => $p50, 'pct' => $totalSchemes > 0 ? round(($p50 / $totalSchemes) * 100, 1) : 0, 'color' => '#3B82F6'],
            'intermediate_25_49'   => ['label' => '25% - 49% Intermediate Stage', 'count' => $p25, 'pct' => $totalSchemes > 0 ? round(($p25 / $totalSchemes) * 100, 1) : 0, 'color' => '#F59E0B'],
            'initial_under_25'     => ['label' => '< 25% Initial / Lagging Stage', 'count' => $p0, 'pct' => $totalSchemes > 0 ? round(($p0 / $totalSchemes) * 100, 1) : 0, 'color' => '#EF4444'],
        ];

        // ── 5. Work Category / Component Classification ──────────────────────────
        $categories = [
            'Embankments & Dykes' => ['keywords' => ['embankment', 'dyke', 'bund', 'raising', 'strengthening', 'r/s'], 'count' => 0, 'outlay' => 0.0, 'progress' => []],
            'Anti-Erosion & Bank Protection' => ['keywords' => ['erosion', 'protection', 'spur', 'revetment', 'porcupine', 'boulder', 'geo-bag'], 'count' => 0, 'outlay' => 0.0, 'progress' => []],
            'Drainage Congestion & Outfall' => ['keywords' => ['drainage', 'congestion', 'channel', 'malugram', 'silchar', 'desiltation'], 'count' => 0, 'outlay' => 0.0, 'progress' => []],
            'Sluices & Water Control' => ['keywords' => ['sluice', 'culvert', 'regulator', 'gate'], 'count' => 0, 'outlay' => 0.0, 'progress' => []],
            'Comprehensive Flood Management' => ['keywords' => [], 'count' => 0, 'outlay' => 0.0, 'progress' => []],
        ];

        foreach ($schemes as $s) {
            $name = strtolower($s->scheme_name . ' ' . ($s->project_type ?? ''));
            $matched = false;
            foreach ($categories as $catKey => &$catData) {
                if ($catKey === 'Comprehensive Flood Management') continue;
                foreach ($catData['keywords'] as $kw) {
                    if (str_contains($name, $kw)) {
                        $catData['count']++;
                        $catData['outlay'] += (float)$s->sanctioned_amount_cr;
                        $catData['progress'][] = (float)$s->physical_progress_pct;
                        $matched = true;
                        break 2;
                    }
                }
            }
            if (!$matched) {
                $categories['Comprehensive Flood Management']['count']++;
                $categories['Comprehensive Flood Management']['outlay'] += (float)$s->sanctioned_amount_cr;
                $categories['Comprehensive Flood Management']['progress'][] = (float)$s->physical_progress_pct;
            }
        }

        $categoryMatrix = [];
        foreach ($categories as $k => $c) {
            if ($c['count'] > 0) {
                $avgProg = count($c['progress']) > 0 ? round(array_sum($c['progress']) / count($c['progress']), 1) : 0;
                $categoryMatrix[] = [
                    'category'         => $k,
                    'schemes_count'    => $c['count'],
                    'sanctioned_cr'    => round($c['outlay'], 2),
                    'avg_physical_pct' => $avgProg,
                ];
            }
        }
        usort($categoryMatrix, fn($a, $b) => $b['sanctioned_cr'] <=> $a['sanctioned_cr']);

        // ── 6. Physical-Financial Discrepancy Radar (Audit Early Warning) ────────
        $discrepancies = [];
        foreach ($schemes as $s) {
            $sanctioned = (float)$s->sanctioned_amount_cr;
            if ($sanctioned <= 0) continue;

            $centralPct = (float)($s->central_share_pct ?: 90);
            $centralEntitlement = ($s->central_share_cr !== null && (float)$s->central_share_cr > 0)
                ? (float)$s->central_share_cr
                : ($sanctioned * ($centralPct / 100));

            $baselineCs = ((float) ($s->fund_utilised_cs_lakh ?? 0)) / 100;
            $claimsReleased = (float)$s->paymentRequests->where('status', PaymentRequest::STATUS_APPROVED)->sum(function($r) {
                return $r->approved_amount_cr !== null ? (float)$r->approved_amount_cr : (float)$r->requested_amount_cr;
            });
            $released = round($baselineCs + $claimsReleased, 2);
            if ($released <= 0 && $s->fmbapProject) {
                $released = (float)$s->fmbapProject->released_central_share_cr;
            }

            $disbursalPct = $centralEntitlement > 0 ? round(($released / $centralEntitlement) * 100, 1) : 0;
            $physicalPct  = (float)$s->physical_progress_pct;
            $variance     = round($disbursalPct - $physicalPct, 1);

            // Flag conditions:
            // 1. High Disbursal (>50%) but Low Physical (<35%) => Delta >= 25%
            // 2. Physical stagnant under 20% despite fund releases
            $isHighRisk = ($variance >= 25 && $disbursalPct >= 50);
            $isModerateRisk = ($variance >= 15 && $disbursalPct >= 40) || ($physicalPct < 25 && $released > 0);

            if ($isHighRisk || $isModerateRisk) {
                $discrepancies[] = [
                    'scheme_code'          => $s->scheme_code,
                    'scheme_name'          => $s->scheme_name,
                    'state'                => $s->state,
                    'district'             => $s->district ?: $s->division ?: 'N/A',
                    'sanctioned_amount_cr' => round($sanctioned, 2),
                    'released_cr'          => round($released, 2),
                    'disbursal_pct'        => $disbursalPct,
                    'physical_progress_pct'=> $physicalPct,
                    'variance_delta'       => $variance,
                    'risk_level'           => $isHighRisk ? 'HIGH AUDIT RISK' : 'MODERATE WATCH',
                    'observation'          => $isHighRisk
                        ? "Disbursal velocity ({$disbursalPct}%) significantly precedes physical ground realization ({$physicalPct}%)."
                        : "Progress lag detected: Disbursal {$disbursalPct}% vs Physical {$physicalPct}%.",
                ];
            }
        }
        usort($discrepancies, fn($a, $b) => $b['variance_delta'] <=> $a['variance_delta']);
        $discrepancies = array_slice($discrepancies, 0, 12);

        // ── 7. Bottleneck & Workflow Turnaround Time (TAT) ───────────────────────
        $tatQuery = PaymentRequest::forUser($user);
        if ($selectedState !== 'ALL') {
            $tatQuery->where('state', $selectedState);
        }
        $submittedToBbCount   = (clone $tatQuery)->where('status', PaymentRequest::STATUS_SUBMITTED_TO_BB)->count();
        $bbMonitoringCount    = (clone $tatQuery)->where('status', PaymentRequest::STATUS_BB_MONITORING)->count();
        $forwardedToMojsCount = (clone $tatQuery)->where('status', PaymentRequest::STATUS_FORWARDED_TO_MOJS)->count();
        $needsCorrectionCount = (clone $tatQuery)->where('status', PaymentRequest::STATUS_NEEDS_CORRECTION)->count();
        $approvedCount        = (clone $tatQuery)->where('status', PaymentRequest::STATUS_APPROVED)->count();
        $rejectedCount        = (clone $tatQuery)->where('status', PaymentRequest::STATUS_REJECTED)->count();

        // Calculate average turnaround days
        $approvedReqsWithDates = (clone $tatQuery)->whereNotNull('submitted_at')->whereNotNull('approved_at')->get();
        $totalDays = 0;
        $validDateCount = 0;
        foreach ($approvedReqsWithDates as $ar) {
            try {
                if ($ar->submitted_at && $ar->approved_at) {
                    $sub = \Carbon\Carbon::parse($ar->submitted_at);
                    $app = \Carbon\Carbon::parse($ar->approved_at);
                    $totalDays += abs($sub->diffInDays($app));
                    $validDateCount++;
                }
            } catch (\Throwable $e) {}
        }
        $avgTurnaroundDays = $validDateCount > 0 ? round($totalDays / $validDateCount, 1) : 14;

        $overdueClaimsCount = (clone $tatQuery)->whereIn('status', [
            PaymentRequest::STATUS_SUBMITTED_TO_BB,
            PaymentRequest::STATUS_BB_MONITORING,
            PaymentRequest::STATUS_FORWARDED_TO_MOJS,
        ])->where('submitted_at', '<', now()->subDays(30))->count();

        $bottlenecks = [
            'submitted_to_bb'      => $submittedToBbCount,
            'bb_monitoring'        => $bbMonitoringCount,
            'forwarded_to_mojs'    => $forwardedToMojsCount,
            'needs_correction'     => $needsCorrectionCount,
            'approved'             => $approvedCount,
            'rejected'             => $rejectedCount,
            'avg_turnaround_days'  => $avgTurnaroundDays,
            'sla_target_days'      => 30,
            'stalled_claims_count' => $needsCorrectionCount + $submittedToBbCount,
            'overdue_claims_count' => $overdueClaimsCount,
        ];

        // ── 8. Project Status & Pendency Monitoring Matrix ──────────────────────────
        $projectMonitoringList = $schemes->map(function ($s) {
            $sanctioned = (float)$s->sanctioned_amount_cr;
            $centralPct = (float)($s->central_share_pct ?: 90);
            $centralEntitlement = ($s->central_share_cr !== null && (float)$s->central_share_cr > 0)
                ? (float)$s->central_share_cr
                : ($sanctioned * ($centralPct / 100));
            $stateEntitlement = ($s->state_share_cr !== null && (float)$s->state_share_cr > 0)
                ? (float)$s->state_share_cr
                : max(0, $sanctioned - $centralEntitlement);

            $baselineCs = ((float) ($s->fund_utilised_cs_lakh ?? 0)) / 100;
            $claimsReleased = (float)$s->paymentRequests->where('status', PaymentRequest::STATUS_APPROVED)->sum(function($r) {
                return $r->approved_amount_cr !== null ? (float)$r->approved_amount_cr : (float)$r->requested_amount_cr;
            });
            $released = round($baselineCs + $claimsReleased, 2);
            if ($released <= 0 && $s->fmbapProject) {
                $released = (float)$s->fmbapProject->released_central_share_cr;
            }

            $balanceCentral = max(0, round($centralEntitlement - $released, 2));
            $disbursalPct = $centralEntitlement > 0 ? round(($released / $centralEntitlement) * 100, 1) : 0;

            $isCompleted = ($s->physical_status === 'Completed' || (float)$s->physical_progress_pct >= 100);
            $latestPr = $s->paymentRequests->sortByDesc('id')->first();
            $latestReport = $s->progressReports->sortByDesc('id')->first();
            
            // Priority 1: In-flight submitted payment request (BB scrutiny or MoJS release or State correction)
            $inFlightPr = $s->paymentRequests->filter(fn($r) => in_array($r->status, [
                PaymentRequest::STATUS_FORWARDED_TO_MOJS,
                PaymentRequest::STATUS_SUBMITTED_TO_BB,
                PaymentRequest::STATUS_BB_MONITORING,
                PaymentRequest::STATUS_NEEDS_CORRECTION,
            ]))->sortByDesc('id')->first();

            // Priority 2: Draft payment request
            $draftPr = $s->paymentRequests->where('status', PaymentRequest::STATUS_DRAFT)->sortByDesc('id')->first();
            $activePr = $inFlightPr ?: $draftPr;

            // Active in-flight progress report
            $activeReport = $s->progressReports->filter(fn($r) => in_array($r->status, [
                ProgressReport::STATUS_SUBMITTED,
                ProgressReport::STATUS_REVIEWED_BY_BB,
                ProgressReport::STATUS_NEEDS_CORRECTION,
            ]))->sortByDesc('id')->first();

            $latestApprovedPr = $s->paymentRequests->where('status', PaymentRequest::STATUS_APPROVED)->sortByDesc('id')->first();

            if ($activePr) {
                $hasActiveClaim = true;
                $pendencyType = 'FUND';
                $pendencyTypeLabel = '💰 Fund Release';
                $activeTicketId = '#REQ-' . str_pad($activePr->id, 4, '0', STR_PAD_LEFT);
                $activeClaimId = $activePr->id;
                $claimAmountCr = (float)($activePr->requested_amount_cr ?? 0);
                $claimInstalment = $activePr->instalment_number ? "Instalment #{$activePr->instalment_number}" : 'Fund Release';
                $fromDate = $activePr->submitted_at ? \Carbon\Carbon::parse($activePr->submitted_at) : ($activePr->created_at ? \Carbon\Carbon::parse($activePr->created_at) : null);
                $daysCount = $fromDate ? (int) abs($fromDate->diffInDays(now())) : 0;
                $dateRaisedStr = $fromDate ? $fromDate->format('d/m/Y') : 'N/A';
                $lastActionDate = $activePr->updated_at ? \Carbon\Carbon::parse($activePr->updated_at)->format('d/m/Y') : $dateRaisedStr;
                $remarks = $activePr->bb_remarks ?: ($activePr->mojs_remarks ?: ($activePr->state_remarks ?: 'Under active statutory review'));

                switch ($activePr->status) {
                    case PaymentRequest::STATUS_SUBMITTED_TO_BB:
                    case PaymentRequest::STATUS_BB_MONITORING:
                        $pendingWithParty = 'BB';
                        $pendingWith = 'Brahmaputra Board (BB)';
                        $pendingDesk = 'BB Field Monitoring & Scrutiny Cell';
                        $stageLabel = $activePr->status === PaymentRequest::STATUS_BB_MONITORING ? 'BB Field Monitoring' : 'Submitted to BB';
                        $pendingWhatTitle = "Fund Claim {$activeTicketId} (₹{$claimAmountCr} Cr)";
                        $pendingWhatDetail = "{$claimInstalment} claim for ₹{$claimAmountCr} Cr submitted by State; awaiting BB field verification & technical scrutiny.";
                        $actionRequired = 'Conduct site verification and forward recommendation note to MoJS';
                        break;
                    case PaymentRequest::STATUS_FORWARDED_TO_MOJS:
                        $pendingWithParty = 'MOJS';
                        $pendingWith = 'Ministry of Jal Shakti (MoJS)';
                        $pendingDesk = 'MoJS Finance & Sanction Wing';
                        $stageLabel = 'Recommended & Pending at MoJS';
                        $pendingWhatTitle = "Central Release {$activeTicketId} (₹{$claimAmountCr} Cr)";
                        $pendingWhatDetail = "{$claimInstalment} claim for ₹{$claimAmountCr} Cr recommended by BB; awaiting MoJS central sanction order & PFMS release.";
                        $actionRequired = 'Issue central sanction order and release funds to State SNA account';
                        break;
                    case PaymentRequest::STATUS_NEEDS_CORRECTION:
                        $pendingWithParty = 'STATE';
                        $pendingWith = "State Government ({$s->state})";
                        $pendingDesk = 'State WRD Requisition Desk';
                        $stageLabel = 'Clarification Required (State)';
                        $pendingWhatTitle = "Claim Rectification {$activeTicketId} (₹{$claimAmountCr} Cr)";
                        $pendingWhatDetail = "Observations raised on {$claimInstalment} claim; awaiting rectified vouchers & clarification from State WRD.";
                        $actionRequired = 'Submit rectified compliance vouchers and re-submit claim to Brahmaputra Board';
                        break;
                    default:
                        $pendingWithParty = 'STATE';
                        $pendingWith = "State Government ({$s->state})";
                        $pendingDesk = 'State WRD Drafting Cell';
                        $stageLabel = 'Draft Claim (State)';
                        $pendingWhatTitle = "Draft Claim {$activeTicketId} (₹{$claimAmountCr} Cr)";
                        $pendingWhatDetail = "Draft {$claimInstalment} claim prepared; awaiting final submission by State WRD.";
                        $actionRequired = 'Finalize requisition & submit claim to Brahmaputra Board';
                        break;
                }
            } elseif ($isCompleted) {
                $hasActiveClaim = false;
                $pendencyType = 'NONE';
                $pendencyTypeLabel = '✅ No Pendency';
                $activeTicketId = 'COMPLETED';
                $activeClaimId = null;
                $claimAmountCr = 0.0;
                $claimInstalment = 'Completed';
                $pendingWithParty = 'SETTLED';
                $pendingWith = 'Settled / No Pendency';
                $pendingDesk = 'Commissioned Assets';
                $stageLabel = 'Project Completed (100%)';
                $pendingWhatTitle = 'Project Completed (100%)';
                $pendingWhatDetail = 'Scheme 100% physically executed and commissioned on ground.';
                $actionRequired = 'Project closeout & asset registry complete';
                $daysCount = 0;
                $dateRaisedStr = 'Completed';
                $lastActionDate = $s->updated_at ? \Carbon\Carbon::parse($s->updated_at)->format('d/m/Y') : 'Completed';
                $remarks = 'Works 100% completed on ground and validated.';
            } elseif ($activeReport) {
                $hasActiveClaim = false;
                $pendencyType = 'PROJECT';
                $pendencyTypeLabel = '🏗️ Project Report';
                $activeTicketId = '#REP-' . str_pad($activeReport->id, 4, '0', STR_PAD_LEFT);
                $activeClaimId = null;
                $claimAmountCr = 0.0;
                $claimInstalment = 'Monthly Progress Report';
                $fromDate = $activeReport->created_at ? \Carbon\Carbon::parse($activeReport->created_at) : null;
                $daysCount = $fromDate ? (int) abs($fromDate->diffInDays(now())) : 0;
                $dateRaisedStr = $fromDate ? $fromDate->format('d/m/Y') : 'N/A';
                $lastActionDate = $activeReport->updated_at ? \Carbon\Carbon::parse($activeReport->updated_at)->format('d/m/Y') : $dateRaisedStr;
                $remarks = $activeReport->bb_remarks ?: ($activeReport->mojs_remarks ?: 'Monthly progress report under review');

                switch ($activeReport->status) {
                    case ProgressReport::STATUS_SUBMITTED:
                        $pendingWithParty = 'BB';
                        $pendingWith = 'Brahmaputra Board (BB)';
                        $pendingDesk = 'BB Field Progress Cell';
                        $stageLabel = 'Monthly Report Pending at BB';
                        $pendingWhatTitle = "Progress Report {$activeTicketId}";
                        $pendingWhatDetail = "Monthly progress report submitted by State; awaiting BB geo-tag photo verification.";
                        $actionRequired = 'Verify physical progress on ground and validate geo-tagged photos';
                        break;
                    case ProgressReport::STATUS_REVIEWED_BY_BB:
                        $pendingWithParty = 'MOJS';
                        $pendingWith = 'Ministry of Jal Shakti (MoJS)';
                        $pendingDesk = 'MoJS Monitoring Division';
                        $stageLabel = 'Quarterly Progress at MoJS';
                        $pendingWhatTitle = "Quarterly Progress Review {$activeTicketId}";
                        $pendingWhatDetail = "Quarterly progress report reviewed by BB; awaiting MoJS milestone concurrence.";
                        $actionRequired = 'Review physical milestone achievements against scheme timeline';
                        break;
                    default:
                        $pendingWithParty = 'STATE';
                        $pendingWith = "State Government ({$s->state})";
                        $pendingDesk = 'State WRD Field Division';
                        $stageLabel = 'Report Correction Required';
                        $pendingWhatTitle = "Report Correction {$activeTicketId}";
                        $pendingWhatDetail = "Deficiencies noted in progress report; awaiting re-submission by State.";
                        $actionRequired = 'Update measurements & re-submit report';
                        break;
                }
            } elseif ($latestApprovedPr && empty($latestApprovedPr->utilization_certificate_path)) {
                $hasActiveClaim = false;
                $pendencyType = 'FUND';
                $pendencyTypeLabel = '💰 Fund (UC Awaited)';
                $claimAmountCr = (float)($latestApprovedPr->approved_amount_cr ?: $latestApprovedPr->requested_amount_cr);
                $activeTicketId = '#UC-' . str_pad($latestApprovedPr->id, 4, '0', STR_PAD_LEFT);
                $activeClaimId = $latestApprovedPr->id;
                $claimInstalment = 'Utilization Certificate';
                $pendingWithParty = 'STATE';
                $pendingWith = "State Government ({$s->state})";
                $pendingDesk = 'State WRD Accounts / SNA Cell';
                $stageLabel = 'UC Pending (State)';
                $pendingWhatTitle = "Utilization Certificate (UC) Awaited (₹{$claimAmountCr} Cr)";
                $pendingWhatDetail = "Funds of ₹{$claimAmountCr} Cr released; Utilization Certificate (Form GFR-12A) pending from State WRD.";
                $actionRequired = 'State WRD to submit countersigned Utilization Certificate (UC) on portal';
                $fromDate = $latestApprovedPr->approved_at ?: $latestApprovedPr->updated_at;
                $daysCount = $fromDate ? (int) min(180, abs(\Carbon\Carbon::parse($fromDate)->diffInDays(now()))) : 20;
                $dateRaisedStr = $fromDate ? \Carbon\Carbon::parse($fromDate)->format('d/m/Y') : 'Ongoing';
                $lastActionDate = $dateRaisedStr;
                $remarks = 'Fund release approved; awaiting submission of Form GFR-12A Utilization Certificate.';
            } else {
                $hasActiveClaim = false;
                $pendencyType = 'PROJECT';
                $pendencyTypeLabel = '🏗️ Project Execution';
                $activeTicketId = 'EXECUTION';
                $activeClaimId = null;
                $claimAmountCr = 0.0;
                $claimInstalment = 'Civil Works Execution';
                $pendingWithParty = 'STATE';
                $pendingWith = "State Government ({$s->state})";
                $pendingDesk = 'State WRD Field Execution Wing';
                $pct = (float)$s->physical_progress_pct;
                if ($pct <= 0) {
                    $stageLabel = 'Not Started (0%)';
                    $pendingWhatTitle = 'Ground Mobilization & Tender Award';
                    $pendingWhatDetail = 'Scheme sanctioned at 0% progress; tender award and contractor mobilization pending at State.';
                    $actionRequired = 'State to finalize work tenders, award contracts, and mobilize site machinery';
                } elseif ($pct < 20) {
                    $stageLabel = 'Lagging Execution (<20%)';
                    $pendingWhatTitle = "Slow Physical Execution ({$pct}%)";
                    $pendingWhatDetail = "Physical progress is lagging under 20%; ground civil works execution pending at State.";
                    $actionRequired = 'Expedite civil works and submit next monthly progress report';
                } else {
                    $stageLabel = "Ongoing Works ({$pct}%)";
                    $pendingWhatTitle = "Civil Works Ongoing ({$pct}%)";
                    $pendingWhatDetail = "Civil works ongoing on site ({$pct}% completed); next milestone claim pending State submission.";
                    $actionRequired = 'Continue construction milestones and submit next instalment claim';
                }
                $fromDate = $s->updated_at ? \Carbon\Carbon::parse($s->updated_at) : null;
                $daysCount = $fromDate ? (int) min(90, abs($fromDate->diffInDays(now()))) : 15;
                $dateRaisedStr = $fromDate ? $fromDate->format('d/m/Y') : 'Ongoing';
                $lastActionDate = $dateRaisedStr;
                $remarks = 'Ground execution ongoing under State Executive Engineer.';
            }

            if ($pendingWithParty === 'SETTLED') {
                $agingBucket = 'none';
                $agingLabel = 'Completed';
                $agingBadgeClass = 'bg-emerald-100 text-emerald-800 border-emerald-300 font-bold';
                $pendencyText = 'Completed';
                $isOverdue = false;
            } else {
                $pendencyText = $daysCount === 0 ? 'Today (0d)' : "{$daysCount} days";
                $isOverdue = ($daysCount > 30);
                if ($daysCount <= 15) {
                    $agingBucket = '0_15';
                    $agingLabel = '< 15 Days (Normal)';
                    $agingBadgeClass = 'bg-emerald-50 text-emerald-800 border-emerald-200 font-bold';
                } elseif ($daysCount <= 30) {
                    $agingBucket = '16_30';
                    $agingLabel = '16 - 30 Days (Standard Window)';
                    $agingBadgeClass = 'bg-blue-50 text-blue-800 border-blue-200 font-bold';
                } elseif ($daysCount <= 60) {
                    $agingBucket = '31_60';
                    $agingLabel = '31 - 60 Days (Delayed)';
                    $agingBadgeClass = 'bg-amber-100 text-amber-900 border-amber-300 font-black';
                } else {
                    $agingBucket = 'above_60';
                    $agingLabel = '> 60 Days (Critical Delay)';
                    $agingBadgeClass = 'bg-rose-100 text-rose-900 border-rose-300 font-black animate-pulse';
                }
            }

            return [
                'id'                     => $s->id,
                'scheme_code'            => $s->scheme_code,
                'scheme_name'            => $s->scheme_name,
                'state'                  => $s->state,
                'district'               => $s->district ?: ($s->division ?: 'State WRD'),
                'division'               => $s->division ?: 'WRD Division',
                'river_basin'            => $s->river_basin ?: 'Brahmaputra',
                'plan_period'            => $s->plan_period ?: '15th Finance Commission',
                'project_type'           => $s->project_type ?: 'Flood Management & Erosion Protection',
                'updated_at'             => $s->updated_at?->toIso8601String(),
                'sanctioned_amount_cr'   => number_format($sanctioned, 2, '.', ''),
                'sanctioned_amount_raw'  => round($sanctioned, 2),
                'central_share_pct'      => (int)$centralPct,
                'state_share_pct'        => (int)(100 - $centralPct),
                'central_share_cr'       => number_format($centralEntitlement, 2, '.', ''),
                'state_share_cr'         => number_format($stateEntitlement, 2, '.', ''),
                'released_central_cr'    => number_format($released, 2, '.', ''),
                'released_central_raw'   => round($released, 2),
                'balance_central_cr'     => number_format($balanceCentral, 2, '.', ''),
                'balance_central_raw'    => round($balanceCentral, 2),
                'disbursal_velocity_pct' => $disbursalPct,
                'physical_progress_pct'  => (float)($s->physical_progress_pct ?: 0),
                'financial_progress_pct' => (float)($latestReport?->financial_progress_pct ?: ($centralEntitlement > 0 ? round(($released / $centralEntitlement) * 100, 1) : 0)),
                'physical_status'        => $s->physical_status ?: ($isCompleted ? 'Completed' : 'Ongoing'),
                'is_completed'           => $isCompleted,
                'has_active_claim'       => $hasActiveClaim,
                'active_ticket_id'       => $activeTicketId,
                'active_claim_id'        => $activeClaimId,
                'active_claim_amount_cr' => $claimAmountCr,
                'claim_instalment'       => $claimInstalment,
                // Pendency Classification: Who, What (Fund or Project), Duration, and Action
                'pendency_type'          => $pendencyType,
                'pendency_type_label'    => $pendencyTypeLabel,
                'is_fund_pendency'       => ($pendencyType === 'FUND'),
                'is_project_pendency'    => ($pendencyType === 'PROJECT'),
                'pending_what_title'     => $pendingWhatTitle,
                'pending_what_detail'    => $pendingWhatDetail,
                'pending_with_party'     => $pendingWithParty,
                'pending_with'           => $pendingWith,
                'pending_desk'           => $pendingDesk,
                'workflow_stage_label'   => $stageLabel,
                'action_required'        => $actionRequired,
                'date_raised'            => $dateRaisedStr,
                'last_action_date'       => $lastActionDate,
                'days_pending'           => $daysCount,
                'pendency_label'         => $pendencyText,
                'aging_bucket'           => $agingBucket,
                'aging_label'            => $agingLabel,
                'aging_badge_class'      => $agingBadgeClass,
                'is_overdue'             => $isOverdue,
                'sla_status'             => $isCompleted ? 'COMPLETED' : ($isOverdue ? 'DELAYED' : 'ON_TRACK'),
                'payment_requests_count' => $s->paymentRequests->count(),
                'latest_sanction_no'     => $latestPr?->sanction_order_no ?: ($isCompleted ? 'Sanctioned' : 'Pending'),
                'latest_sanction_date'   => $latestPr?->sanction_order_date?->format('d/m/Y') ?: 'N/A',
                'latest_inspection_date' => $latestReport?->bb_reviewed_at?->format('d/m/Y') ?: 'N/A',
                'active_claim_status'        => $activePr?->status ?: ($isCompleted ? 'COMPLETED' : 'NO_ACTIVE_CLAIM'),
                'bb_recommended_amount_cr'   => $activePr?->bb_recommended_amount_cr !== null ? (float)$activePr->bb_recommended_amount_cr : null,
                'bb_recommended_date'        => $activePr?->bb_recommended_date ? \Carbon\Carbon::parse($activePr->bb_recommended_date)->format('d M Y') : null,
                'remarks'                    => $remarks,
            ];
        });

        // Compute Project Monitoring Executive KPIs
        $pmTotal = $projectMonitoringList->count();
        $pmPendingBb = $projectMonitoringList->filter(fn($p) => $p['pending_with_party'] === 'BB');
        $pmPendingMojs = $projectMonitoringList->filter(fn($p) => $p['pending_with_party'] === 'MOJS');
        $pmPendingState = $projectMonitoringList->filter(fn($p) => $p['pending_with_party'] === 'STATE');
        $pmSettled = $projectMonitoringList->filter(fn($p) => $p['pending_with_party'] === 'SETTLED');
        $pmOverdue = $projectMonitoringList->filter(fn($p) => $p['is_overdue']);
        $pmCriticalOverdue = $projectMonitoringList->filter(fn($p) => $p['aging_bucket'] === 'above_60');

        $pendingProjectsOnly = $projectMonitoringList->filter(fn($p) => $p['pending_with_party'] !== 'SETTLED');
        $avgPendingDays = $pendingProjectsOnly->count() > 0 ? round($pendingProjectsOnly->avg('days_pending'), 1) : 0;

        $fundPendencyList = $projectMonitoringList->filter(fn($p) => $p['is_fund_pendency']);
        $projectPendencyList = $projectMonitoringList->filter(fn($p) => $p['is_project_pendency']);

        $projectMonitoringKpis = [
            'total_projects'             => $pmTotal,
            // BB
            'pending_bb_count'           => $pmPendingBb->count(),
            'pending_bb_amount_cr'       => round($pmPendingBb->sum('active_claim_amount_cr'), 2),
            'pending_bb_fund_count'      => $pmPendingBb->filter(fn($p) => $p['is_fund_pendency'])->count(),
            'pending_bb_project_count'   => $pmPendingBb->filter(fn($p) => $p['is_project_pendency'])->count(),
            // MoJS
            'pending_mojs_count'         => $pmPendingMojs->count(),
            'pending_mojs_amount_cr'     => round($pmPendingMojs->sum('active_claim_amount_cr'), 2),
            'pending_mojs_fund_count'    => $pmPendingMojs->filter(fn($p) => $p['is_fund_pendency'])->count(),
            'pending_mojs_project_count' => $pmPendingMojs->filter(fn($p) => $p['is_project_pendency'])->count(),
            // State
            'pending_state_count'        => $pmPendingState->count(),
            'pending_state_amount_cr'    => round($pmPendingState->sum('active_claim_amount_cr'), 2),
            'pending_state_fund_count'   => $pmPendingState->filter(fn($p) => $p['is_fund_pendency'])->count(),
            'pending_state_project_count'=> $pmPendingState->filter(fn($p) => $p['is_project_pendency'])->count(),
            // Totals by Category
            'fund_pendency_count'        => $fundPendencyList->count(),
            'fund_pendency_amount_cr'    => round($fundPendencyList->sum('active_claim_amount_cr'), 2),
            'project_pendency_count'     => $projectPendencyList->count(),
            // Settled & Overdue
            'settled_count'              => $pmSettled->count(),
            'overdue_count'              => $pmOverdue->count(),
            'critical_overdue_count'     => $pmCriticalOverdue->count(),
            'avg_pendency_days'          => $avgPendingDays,
            // Project Status Totals
            'total_sanctioned_cr'        => round($totalSanctionedCr, 2),
            'total_central_share_cr'     => round($totalCentralShareCr, 2),
            'total_released_cr'          => round($totalReleasedCr, 2),
            'disbursal_velocity'         => $disbursalVelocity,
            'avg_physical_progress'      => $avgPhysicalProgress,
            'completed_count'            => $completedCount,
            'ongoing_count'              => $ongoingCount,
            'stalled_count'              => $stalledCount,
            'aging_distribution'         => [
                'under_15'   => $projectMonitoringList->filter(fn($p) => $p['aging_bucket'] === '0_15')->count(),
                'days_16_30' => $projectMonitoringList->filter(fn($p) => $p['aging_bucket'] === '16_30')->count(),
                'days_31_60' => $projectMonitoringList->filter(fn($p) => $p['aging_bucket'] === '31_60')->count(),
                'above_60'   => $projectMonitoringList->filter(fn($p) => $p['aging_bucket'] === 'above_60')->count(),
            ],
        ];

        $parliamentaryList = $projectMonitoringList;

        // ── 9. Ticket Status & Pendency Tracker ─────────────────────────────
        $ticketQuery = PaymentRequest::with('scheme')->forUser($user)->latest('id');
        if ($selectedState !== 'ALL') {
            $ticketQuery->where('state', $selectedState);
        }
        $rawTickets = $ticketQuery->get();

        $ticketsList = $rawTickets->map(function ($t) {
            $scheme = $t->scheme;
            $schemeName = $scheme?->scheme_name ?? 'N/A';
            $schemeCode = $scheme?->scheme_code ?? 'N/A';
            $centralPct = (int)($scheme?->central_share_pct ?: 90);
            $fundType = "FMBAP Central ({$centralPct}%)";
            $instalment = $t->instalment_number ? "Instalment #{$t->instalment_number}" : '1st Instalment';

            $claimedCr = (float)($t->requested_amount_cr ?? 0);
            $bbRecCr = $t->bb_recommended_amount_cr !== null ? (float)$t->bb_recommended_amount_cr : null;
            $approvedCr = $t->approved_amount_cr !== null ? (float)$t->approved_amount_cr : ($t->status === PaymentRequest::STATUS_APPROVED ? $claimedCr : null);

            $statusLabels = [
                PaymentRequest::STATUS_DRAFT             => 'Draft (State)',
                PaymentRequest::STATUS_SUBMITTED_TO_BB   => 'Submitted to BB',
                PaymentRequest::STATUS_BB_MONITORING     => 'BB Field Monitoring',
                PaymentRequest::STATUS_FORWARDED_TO_MOJS => 'Forwarded to MoJS',
                PaymentRequest::STATUS_APPROVED          => 'Approved & Disbursed',
                PaymentRequest::STATUS_NEEDS_CORRECTION  => 'Clarification Required',
                PaymentRequest::STATUS_REJECTED          => 'Rejected by Ministry',
            ];
            $statusLabel = $statusLabels[$t->status] ?? $t->status;

            $stateName = $t->state ?: ($scheme?->state ?: 'State WRD');
            $pendingWithParty = 'STATE';
            switch ($t->status) {
                case PaymentRequest::STATUS_DRAFT:
                case PaymentRequest::STATUS_NEEDS_CORRECTION:
                    $pendingWith = "State Government ({$stateName})";
                    $pendingWithParty = 'STATE';
                    break;
                case PaymentRequest::STATUS_SUBMITTED_TO_BB:
                case PaymentRequest::STATUS_BB_MONITORING:
                    $pendingWith = "Brahmaputra Board (BB)";
                    $pendingWithParty = 'BB';
                    break;
                case PaymentRequest::STATUS_FORWARDED_TO_MOJS:
                    $pendingWith = "Ministry of Jal Shakti (MoJS)";
                    $pendingWithParty = 'MOJS';
                    break;
                case PaymentRequest::STATUS_APPROVED:
                    $pendingWith = "Settled / Disbursed";
                    $pendingWithParty = 'SETTLED';
                    break;
                case PaymentRequest::STATUS_REJECTED:
                    $pendingWith = "Closed / Rejected (MoJS)";
                    $pendingWithParty = 'REJECTED';
                    break;
                default:
                    $pendingWith = "Pending Review";
                    $pendingWithParty = 'OTHER';
                    break;
            }

            $raisedDate = $t->submitted_at ? \Carbon\Carbon::parse($t->submitted_at) : ($t->created_at ? \Carbon\Carbon::parse($t->created_at) : null);
            $raisedStr = $raisedDate ? $raisedDate->format('d/m/Y') : 'N/A';

            if ($t->status === PaymentRequest::STATUS_APPROVED) {
                $approvedDate = $t->approved_at ? \Carbon\Carbon::parse($t->approved_at) : \Carbon\Carbon::parse($t->updated_at);
                $diffDays = $raisedDate ? (int) abs($raisedDate->diffInDays($approvedDate)) : 0;
                $pendency = $diffDays === 0 ? 'Settled same day' : "Settled in {$diffDays}d";
                $daysCount = $diffDays;
            } elseif ($raisedDate) {
                $diffDays = (int) abs($raisedDate->diffInDays(now()));
                $pendency = $diffDays === 0 ? 'Today (0d)' : "{$diffDays} days";
                $daysCount = $diffDays;
            } else {
                $pendency = '—';
                $daysCount = 0;
            }

            return [
                'id'                       => $t->id,
                'ticket_id'                => '#REQ-' . str_pad($t->id, 4, '0', STR_PAD_LEFT),
                'scheme_id'                => $t->scheme_id,
                'project_name'             => $schemeName,
                'scheme_code'              => $schemeCode,
                'state'                    => $stateName,
                'district'                 => $scheme?->district ?: ($scheme?->division ?: 'State WRD'),
                'fund_type'                => $fundType,
                'project_type'             => $scheme?->project_type ?: 'Flood Management & Erosion Control',
                'instalment'               => $instalment,
                'requested_amount_cr'      => $claimedCr,
                'bb_recommended_amount_cr' => $bbRecCr,
                'bb_recommended_date'      => $t->bb_recommended_date ? \Carbon\Carbon::parse($t->bb_recommended_date)->format('d M Y') : null,
                'approved_amount_cr'       => $approvedCr,
                'status'                   => $t->status,
                'status_label'             => $statusLabel,
                'is_completed'             => $t->status === PaymentRequest::STATUS_APPROVED,
                'is_pending'               => $t->status !== PaymentRequest::STATUS_APPROVED && $t->status !== PaymentRequest::STATUS_REJECTED,
                'resolution_stage'         => $t->status === PaymentRequest::STATUS_APPROVED ? 'COMPLETED' : ($t->status === PaymentRequest::STATUS_REJECTED ? 'REJECTED' : 'PENDING'),
                'physical_progress_pct'    => (float)($t->physical_progress_pct ?: ($scheme?->physical_progress_pct ?: 0)),
                'financial_progress_pct'   => (float)($t->financial_progress_pct ?: 0),
                'pending_with'             => $pendingWith,
                'pending_with_party'       => $pendingWithParty,
                'date_raised'              => $raisedStr,
                'pendency'                 => $pendency,
                'days_count'               => $daysCount,
                'is_overdue'               => ($t->status !== PaymentRequest::STATUS_APPROVED && $t->status !== PaymentRequest::STATUS_REJECTED) && $daysCount > 30,
                'sanction_order_no'        => $t->sanction_order_no ?: '—',
                'remarks'                  => $t->bb_remarks ?: ($t->mojs_remarks ?: ($t->state_remarks ?: '—')),
            ];
        });

        $pendingBbCount    = $rawTickets->filter(fn($t) => in_array($t->status, [PaymentRequest::STATUS_SUBMITTED_TO_BB, PaymentRequest::STATUS_BB_MONITORING]))->count();
        $pendingMojsCount  = $rawTickets->filter(fn($t) => $t->status === PaymentRequest::STATUS_FORWARDED_TO_MOJS)->count();
        $pendingStateCount = $rawTickets->filter(fn($t) => in_array($t->status, [PaymentRequest::STATUS_DRAFT, PaymentRequest::STATUS_NEEDS_CORRECTION]))->count();
        $settledCount      = $rawTickets->filter(fn($t) => $t->status === PaymentRequest::STATUS_APPROVED)->count();
        $totalPendingCount = $rawTickets->filter(fn($t) => $t->status !== PaymentRequest::STATUS_APPROVED && $t->status !== PaymentRequest::STATUS_REJECTED)->count();
        $overdueCount      = $ticketsList->filter(fn($t) => $t['is_overdue'])->count();

        $totalClaimedCr = (float) $rawTickets->sum(fn($t) => (float)($t->requested_amount_cr ?? 0));
        $pendingClaimsCr = (float) $rawTickets->filter(fn($t) => $t->status !== PaymentRequest::STATUS_APPROVED && $t->status !== PaymentRequest::STATUS_REJECTED)->sum(fn($t) => (float)($t->requested_amount_cr ?? 0));
        $settledCr = (float) $rawTickets->filter(fn($t) => $t->status === PaymentRequest::STATUS_APPROVED)->sum(fn($t) => (float)($t->approved_amount_cr ?: $t->requested_amount_cr));

        $totalCount = $rawTickets->count();
        $clearanceRate = $totalCount > 0 ? round(($settledCount / $totalCount) * 100, 1) : 100;

        $pendingTicketsList = $ticketsList->filter(fn($t) => $t['is_pending']);
        $avgPendencyDays = $pendingTicketsList->count() > 0 ? round($pendingTicketsList->avg('days_count'), 1) : 0;

        $ticketTracker = [
            'tickets'                 => $ticketsList,
            'total_count'             => $totalCount,
            'pending_count'           => $totalPendingCount,
            'settled_count'           => $settledCount,
            'clearance_rate_pct'      => $clearanceRate,
            'overdue_count'           => $overdueCount,
            'avg_pendency_days'       => $avgPendencyDays,
            'pending_bb_count'        => $pendingBbCount,
            'pending_mojs_count'      => $pendingMojsCount,
            'pending_state_count'     => $pendingStateCount,
            'total_claimed_cr'        => round($totalClaimedCr, 2),
            'pending_claims_cr'       => round($pendingClaimsCr, 2),
            'settled_cr'              => round($settledCr, 2),
        ];

        return [
            'macro'                 => [
                'total_schemes'          => $totalSchemes,
                'completed_schemes'      => $completedCount,
                'ongoing_schemes'        => $ongoingCount,
                'stalled_schemes'        => $stalledCount,
                'total_sanctioned_cr'    => round($totalSanctionedCr, 2),
                'total_central_share_cr' => round($totalCentralShareCr, 2),
                'total_state_share_cr'   => round($totalStateShareCr, 2),
                'total_released_cr'      => round($totalReleasedCr, 2),
                'total_curtailment_cr'   => round($totalCurtailmentCr, 2),
                'unspent_balance_cr'     => $unspentBalanceCr,
                'uc_compliance_pct'      => $ucCompliancePct,
                'disbursal_velocity_pct' => $disbursalVelocity,
                'avg_physical_progress'  => $avgPhysicalProgress,
            ],
            'state_scorecard'       => $stateScorecard,
            'basin_matrix'          => $basinMatrix,
            'progress_distribution' => $progressDistribution,
            'category_matrix'       => $categoryMatrix,
            'discrepancies'         => $discrepancies,
            'bottlenecks'           => $bottlenecks,
            'parliamentary_list'      => $parliamentaryList,
            'project_monitoring'      => $projectMonitoringList,
            'project_monitoring_kpis' => $projectMonitoringKpis,
            'ticket_tracker'          => $ticketTracker,
            'state_plan_summaries'    => \App\Models\FmbapStatePlanSummary::orderBy('sl_no')->get(),
        ];
    }
}
