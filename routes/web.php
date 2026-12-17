<?php

use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\FmbapProjectController;
use App\Http\Controllers\FmbapProposalController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SchemeController;
use App\Http\Controllers\SchemeAdminController;
use App\Http\Controllers\PaymentRequestController;
use App\Http\Controllers\BbMonitoringReportController;
use App\Http\Controllers\ProgressReportController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\MisAnalyticsController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Public Logo Asset Route
Route::get('/logo.png', function () {
    $candidates = [
        public_path('logo.png'),
        base_path('public/logo.png'),
        __DIR__ . '/../public/logo.png',
    ];
    foreach ($candidates as $candidate) {
        if (file_exists($candidate)) {
            return response()->file($candidate, ['Content-Type' => 'image/png']);
        }
    }
    return response(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 200, ['Content-Type' => 'image/png']);
});

// Public Entry - Redirect directly to login page
Route::get('/', function () {
    return redirect()->route('login');
});

// Fresh CSRF Token endpoint for SPA/Inertia requests
Route::get('/csrf-token', function () {
    return response()->json(['csrf_token' => csrf_token()]);
})->name('csrf.token');

// Authenticated & Approved User Routes
Route::middleware(['auth', 'verified', 'approved'])->group(function () {
    
    // Primary Dashboards
    Route::get('/dashboard', function () {
        $user = auth()->user();

        // KPI summary from new modules
        $userRequests = \App\Models\PaymentRequest::forUser($user)->with('scheme');
        $approvedRequests = (clone $userRequests)->where('status', \App\Models\PaymentRequest::STATUS_APPROVED)->get();

        $statsSchemeQuery = \App\Models\Scheme::forUser($user);
        $totalSanctioned = (clone $statsSchemeQuery)->sum('sanctioned_amount_cr');
        $baselineCsReleased = round(((float) (clone $statsSchemeQuery)->sum('fund_utilised_cs_lakh')) / 100, 2);
        $claimsReleased = (float) $approvedRequests->sum(function($r) {
            return $r->approved_amount_cr !== null ? (float)$r->approved_amount_cr : (float)$r->requested_amount_cr;
        });
        $totalReleased = round($baselineCsReleased + $claimsReleased, 2);

        $totalSchemes = (clone $statsSchemeQuery)->count();
        $completedSchemes = (clone $statsSchemeQuery)->where('physical_status', 'Completed')->count();
        $ongoingSchemes = $totalSchemes - $completedSchemes;
        $avgPhysical = $totalSchemes > 0
            ? round((clone $statsSchemeQuery)->avg('physical_progress_pct'), 1)
            : 0;

        $totalCentralEntitlement = round((float) (clone $statsSchemeQuery)->get()->sum(function ($s) {
            return ($s->central_share_cr !== null && (float)$s->central_share_cr > 0)
                ? (float)$s->central_share_cr
                : ((float)$s->sanctioned_amount_cr * (((float)($s->central_share_pct ?: 90)) / 100));
        }), 2);
        $totalStateEntitlement = round(max(0, (float)$totalSanctioned - $totalCentralEntitlement), 2);
        $totalStateReleased = round((float) (clone $statsSchemeQuery)->sum('state_share_released_cr'), 2);

        $summary = [
            'total_projects'                  => $totalSchemes,
            'completed_schemes'               => $completedSchemes,
            'ongoing_schemes'                 => $ongoingSchemes,
            'total_sanctioned_cr'             => number_format($totalSanctioned, 2),
            'total_released_cr'               => number_format($totalReleased, 2),
            'total_central_share_cr'          => number_format($totalCentralEntitlement, 2),
            'total_state_share_cr'            => number_format($totalStateEntitlement, 2),
            'total_state_released_cr'         => number_format($totalStateReleased, 2),
            'avg_physical_progress'           => $avgPhysical,
        ];

        $moduleCounts = [
            'fund_release' => \App\Models\PaymentRequest::forUser($user)->count(),
            'monitoring_requests' => \App\Models\PaymentRequest::forUser($user)->whereIn('status', [
                \App\Models\PaymentRequest::STATUS_SUBMITTED_TO_BB,
                \App\Models\PaymentRequest::STATUS_BB_MONITORING,
                \App\Models\PaymentRequest::STATUS_FORWARDED_TO_MOJS,
                \App\Models\PaymentRequest::STATUS_NEEDS_CORRECTION,
            ])->count(),
            'progress_reports' => \App\Models\ProgressReport::forUser($user)->count(),
        ];

        // Scheme catalogue with related project data
        $schemes = \App\Models\Scheme::forUser($user)->with([
            'paymentRequests' => function ($q) use ($user) {
                if ($user->isState()) {
                    $q->where('state', $user->state);
                }
                $q->with('bbMonitoringReport')->latest();
            },
            'progressReports' => function ($q) use ($user) {
                if ($user->isState()) {
                    $q->where('state', $user->state);
                }
                $q->latest()->select('id','scheme_id','status','physical_progress_pct','financial_progress_pct','reporting_period','created_at');
            },
            'fmbapProject',
        ])->orderByDesc('id')->get();

        foreach ($schemes as $scheme) {
            $scheme->enrichFinancialMetrics();
        }

        $planSummaryQuery = \App\Models\FmbapStatePlanSummary::orderBy('sl_no');
        if ($user->isState() && !empty($user->state)) {
            $planSummaryQuery->where('state', $user->state);
        }
        $statePlanSummaries = $planSummaryQuery->get();

        if ($user->isState() && $totalSchemes === 0 && $statePlanSummaries->isNotEmpty()) {
            $abstractRel = (float) $statePlanSummaries->sum('total_released_cr');
            $summary['total_released_cr'] = number_format($abstractRel, 2);
            $summary['abstract_released_note'] = 'Official XI Plan Abstract Release (0 itemized scheme rows)';
        }

        $stateBreakdown = $statePlanSummaries->map(function ($plan) use ($schemes) {
            $stSchemes = $schemes->where('state', $plan->state);
            $count = $stSchemes->count();
            $completed = $stSchemes->filter(fn ($s) => $s->physical_status === 'Completed' || (float) $s->physical_progress_pct >= 100)->count();
            $ongoing = max(0, $count - $completed);

            return [
                'sl_no'                  => $plan->sl_no,
                'state'                  => $plan->state,
                'schemes_count'          => $count,
                'completed_count'        => $completed,
                'ongoing_count'          => $ongoing,
                'sanctioned_cr'          => round((float) $stSchemes->sum('sanctioned_amount_cr'), 2),
                'executed_cr'            => round((float) $stSchemes->sum('executed_amount_cr'), 2),
                'central_share_cr'       => round((float) $stSchemes->sum('central_share_entitlement_cr'), 2),
                'state_share_cr'         => round((float) $stSchemes->sum('state_share_entitlement_cr'), 2),
                'cs_released_cr'         => round((float) $stSchemes->sum('released_central_share_cr'), 2),
                'ss_released_cr'         => round((float) $stSchemes->sum('released_state_share_cr'), 2),
                'cs_balance_cr'          => round((float) $stSchemes->sum('balance_central_share_cr'), 2),
                'ss_balance_cr'          => round((float) $stSchemes->sum('balance_state_share_cr'), 2),
                'funding_proposal_cr'    => round((float) $stSchemes->sum('funding_proposal_amount_cr'), 2),
                'xi_works'               => (int) $plan->xi_works,
                'xi_cost_cr'             => (float) $plan->xi_cost_cr,
                'xi_released_cr'         => (float) $plan->xi_released_cr,
                'xii_works'              => (int) $plan->xii_works,
                'xii_cost_cr'            => (float) $plan->xii_cost_cr,
                'xii_released_cr'        => (float) $plan->xii_released_cr,
                'total_xi_xii_works'     => (int) $plan->total_xi_xii_works,
                'total_xi_xii_cost_cr'   => (float) $plan->total_xi_xii_cost_cr,
                'total_xi_xii_released_cr' => (float) $plan->total_xi_xii_released_cr,
                'beyond_xii_works'       => (int) $plan->beyond_xii_works,
                'beyond_xii_cost_cr'     => (float) $plan->beyond_xii_cost_cr,
                'yearly_releases'        => $plan->yearly_releases ?? [],
                'abstract_total_rel_cr'  => (float) $plan->total_released_cr,
                'abstract_bal_ss_cr'     => (float) $plan->balance_ss_cr,
                'abstract_bal_cs_cr'     => (float) $plan->balance_cs_cr,
                'abstract_bal_total_cr'  => (float) $plan->balance_total_cr,
                'uc_tracker_json'        => $plan->uc_tracker_json,
            ];
        })->values();

        return Inertia::render('Dashboard', [
            'userRole'           => $user->role,
            'moduleCounts'       => $moduleCounts,
            'summary'            => $summary,
            'schemes'            => $schemes,
            'stateBreakdown'     => $stateBreakdown,
            'statePlanSummaries' => $statePlanSummaries,
            'projects'           => [],
        ]);
    })->name('dashboard');
    Route::get('/fmbap', [FmbapProjectController::class, 'index'])->name('fmbap.dashboard');

    // Proposals (Step 1)
    Route::get('/fmbap/proposals', [FmbapProposalController::class, 'index'])->name('fmbap.proposals.index');
    Route::get('/fmbap/proposals/create', [FmbapProposalController::class, 'create'])->name('fmbap.proposals.create');
    Route::post('/fmbap/proposals', [FmbapProposalController::class, 'store'])->name('fmbap.proposals.store');
    Route::get('/fmbap/proposals/{proposal}/edit', [FmbapProposalController::class, 'edit'])->name('fmbap.proposals.edit');
    Route::post('/fmbap/proposals/{proposal}/update', [FmbapProposalController::class, 'update'])->name('fmbap.proposals.update');
    Route::patch('/fmbap/proposals/{proposal}/status', [FmbapProposalController::class, 'updateStatus'])->name('fmbap.proposals.status');

    // Project Operations
    Route::post('/fmbap/projects', [FmbapProjectController::class, 'store'])->name('fmbap.store');
    Route::get('/fmbap/projects/{fmbapProject}', [FmbapProjectController::class, 'show'])->name('fmbap.show');
    Route::patch('/fmbap/projects/{fmbapProject}', [FmbapProjectController::class, 'update'])->name('fmbap.update');
    Route::patch('/fmbap/projects/{fmbapProject}/status', [FmbapProjectController::class, 'updateStatus'])->name('fmbap.projects.status');
    Route::post('/fmbap/projects/{fmbapProject}/request-release', [FmbapProjectController::class, 'requestRelease'])->name('fmbap.projects.requestRelease');
    
    // Workflow Routes
    Route::post('/fmbap/projects/{fmbapProject}/forward-mojs', [FmbapProjectController::class, 'forwardToMojs'])->name('fmbap.projects.forwardMojs');
    Route::post('/fmbap/projects/{fmbapProject}/mojs-decision', [FmbapProjectController::class, 'addMojsDecision'])->name('fmbap.projects.mojsDecision');
    Route::post('/fmbap/projects/{fmbapProject}/forward-state', [FmbapProjectController::class, 'forwardDecisionToState'])->name('fmbap.projects.forwardState');
    
    // Export
    Route::get('/fmbap/export', [FmbapProjectController::class, 'export'])->name('fmbap.export');
    
    // Documents & Reports
    Route::post('/fmbap/projects/{fmbapProject}/upload', [FmbapProjectController::class, 'uploadDocument'])->name('fmbap.documents.upload');
    Route::get('/fmbap/projects/{fmbapProject}/pdf', [FmbapProjectController::class, 'downloadPdf'])->name('fmbap.projects.pdf');

    // --- NEW MODULE ROUTES ---

    // Scheme Catalogue & Excel Import/Export
    Route::get('/schemes', [SchemeController::class, 'index'])->name('schemes.index');
    Route::post('/schemes', [SchemeController::class, 'store'])->name('schemes.store');
    Route::get('/schemes/download-template', [SchemeController::class, 'downloadTemplate'])->name('schemes.download-template');
    Route::post('/schemes/parse-excel', [SchemeController::class, 'parseExcel'])->name('schemes.parse-excel');
    Route::post('/schemes/import-excel', [SchemeController::class, 'importExcel'])->name('schemes.import-excel');
    Route::get('/schemes/{scheme}', function ($scheme) {
        $schemeModel = \App\Models\Scheme::find($scheme);
        return redirect()->route('schemes.index', ['search' => $schemeModel ? $schemeModel->scheme_code : $scheme]);
    })->name('schemes.show');

    // Scheme Catalogue API
    Route::get('/api/schemes/search', [SchemeController::class, 'apiSearch'])->name('schemes.search');
    Route::get('/api/schemes/next-code', [SchemeController::class, 'nextCode'])->name('schemes.next-code');

    // MODULE 1: Fund Release (Payment Requests)
    Route::prefix('fund-release')->name('fund-release.')->group(function () {
        Route::get('/', [PaymentRequestController::class, 'index'])->name('index');
        Route::get('/create', [PaymentRequestController::class, 'create'])->name('create');
        Route::post('/', [PaymentRequestController::class, 'store'])->name('store');
        Route::get('/gfr12a/data', [PaymentRequestController::class, 'gfr12aData'])->name('gfr12a.data');
        Route::post('/gfr12a/generate', [PaymentRequestController::class, 'generateGfr12a'])->name('gfr12a.generate');
        Route::get('/{fund_release}', [PaymentRequestController::class, 'show'])->name('show');
        Route::get('/{fund_release}/edit', [PaymentRequestController::class, 'edit'])->name('edit');
        Route::put('/{fund_release}', [PaymentRequestController::class, 'update'])->name('update');
        Route::post('/{fund_release}/bb-decision', [PaymentRequestController::class, 'bbDecision'])->name('bbDecision');
        Route::post('/{fund_release}/mojs-decision', [PaymentRequestController::class, 'mojsDecision'])->name('mojsDecision');
        Route::get('/{fund_release}/dossier', [PaymentRequestController::class, 'downloadDossier'])->name('dossier');
        Route::delete('/{fund_release}', [PaymentRequestController::class, 'destroy'])->name('destroy');
    });

    // MODULE 2: Monitoring Requests (BB)
    Route::prefix('monitoring-requests')->name('monitoring-requests.')->group(function () {
        Route::get('/', [BbMonitoringReportController::class, 'index'])->name('index');
        Route::get('/{id}/report/create', [BbMonitoringReportController::class, 'create'])->name('report.create');
        Route::post('/{id}/report', [BbMonitoringReportController::class, 'store'])->name('report.store');
        Route::get('/{id}/report/edit', [BbMonitoringReportController::class, 'edit'])->name('report.edit');
        Route::put('/{id}/report', [BbMonitoringReportController::class, 'update'])->name('report.update');
        Route::post('/{id}/report/submit', [BbMonitoringReportController::class, 'submit'])->name('report.submit');
    });

    // MODULE 3: Monthly Physical & Financial Progress Tracking
    Route::prefix('progress-reports')->name('progress-reports.')->group(function () {
        Route::get('/', [ProgressReportController::class, 'index'])->name('index');
        Route::get('/create', [ProgressReportController::class, 'create'])->name('create');
        Route::post('/', [ProgressReportController::class, 'store'])->name('store');
        Route::get('/scheme/{scheme}/baseline', [ProgressReportController::class, 'schemeBaseline'])->name('scheme.baseline');
        Route::get('/{progress_report}', [ProgressReportController::class, 'show'])->name('show');
        Route::get('/{progress_report}/edit', [ProgressReportController::class, 'edit'])->name('edit');
        Route::match(['put', 'patch', 'post'], '/{progress_report}', [ProgressReportController::class, 'update'])->name('update');
        Route::delete('/{progress_report}', [ProgressReportController::class, 'destroy'])->name('destroy');
        Route::post('/{progress_report}/bb-review', [ProgressReportController::class, 'bbReview'])->name('bbReview');
        Route::post('/{progress_report}/mojs-review', [ProgressReportController::class, 'mojsReview'])->name('mojsReview');
    });

    // Audit Trail
    Route::get('/{module}/{id}/audit', [AuditLogController::class, 'index'])->name('audit');

    // MODULE 4: Executive MIS Analytics & Parliamentary Reports (Restricted to BB and MoJS - Not accessible for State)
    Route::group([
        'prefix' => 'analytics',
        'as' => 'analytics.',
        'middleware' => function ($request, $next) {
            if ($request->user() && $request->user()->canViewMisReport()) {
                return $next($request);
            }
            abort(403, 'Unauthorized access. The Executive MIS Report is only accessible to Brahmaputra Board and Ministry of Jal Shakti (MoJS).');
        }
    ], function () {
        Route::get('/', [MisAnalyticsController::class, 'index'])->name('index');
        Route::get('/export-excel', [MisAnalyticsController::class, 'exportExcel'])->name('export-excel');
        Route::get('/export-tickets-excel', [MisAnalyticsController::class, 'exportTicketsExcel'])->name('export-tickets-excel');
        Route::get('/export-project-monitoring-excel', [MisAnalyticsController::class, 'exportProjectMonitoringExcel'])->name('export-project-monitoring-excel');
        Route::get('/export-pdf', [MisAnalyticsController::class, 'exportPdf'])->name('export-pdf');
    });

    // -------------------------

    // Super Admin Management Panel (Protected via inline role check)
    Route::group([
        'prefix' => 'admin',
        'middleware' => function ($request, $next) {
            if ($request->user() && $request->user()->isSuperAdmin()) {
                return $next($request);
            }
            abort(403, 'Unauthorized access to Super Admin Panel.');
        }
    ], function () {
        Route::get('/users', [AdminUserController::class, 'index'])->name('admin.users.index');
        Route::patch('/users/{user}/approve', [AdminUserController::class, 'toggleApprove'])->name('admin.users.approve');
        Route::patch('/users/{user}/role', [AdminUserController::class, 'updateRole'])->name('admin.users.role');
        
        // Scheme Management
        Route::prefix('schemes')->name('admin.schemes.')->group(function () {
            Route::get('/', [SchemeAdminController::class, 'index'])->name('index');
            Route::post('/', [SchemeAdminController::class, 'store'])->name('store');
            Route::put('/{scheme}', [SchemeAdminController::class, 'update'])->name('update');
            Route::delete('/{scheme}', [SchemeAdminController::class, 'destroy'])->name('destroy');
        });
    });
});

// Profile Routes
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';