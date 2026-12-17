<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Scheme extends Model
{
    use HasFactory;

    protected $fillable = [
        'scheme_code',
        'scheme_name',
        'river_basin',
        'district',
        'division',
        'state',
        'plan_period',
        'sanctioned_amount_cr',
        'estimated_cost_lakh',
        'executed_amount_cr',
        'fund_utilised_cs_lakh',
        'fund_utilised_ss_lakh',
        'fund_utilised_total_lakh',
        'fund_req_cs_lakh',
        'fund_req_ss_lakh',
        'fund_req_total_lakh',
        'central_share_pct',
        'state_share_pct',
        'central_share_cr',
        'state_share_cr',
        'state_share_released_cr',
        'project_type',
        'physical_status',
        'physical_progress_pct',
        'is_active',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sanctioned_amount_cr' => 'decimal:2',
            'estimated_cost_lakh' => 'decimal:2',
            'executed_amount_cr' => 'decimal:2',
            'central_share_cr' => 'decimal:2',
            'state_share_cr' => 'decimal:2',
            'state_share_released_cr' => 'decimal:2',
            'fund_utilised_cs_lakh' => 'decimal:2',
            'fund_utilised_ss_lakh' => 'decimal:2',
            'fund_utilised_total_lakh' => 'decimal:2',
            'fund_req_cs_lakh' => 'decimal:2',
            'fund_req_ss_lakh' => 'decimal:2',
            'fund_req_total_lakh' => 'decimal:2',
            'physical_progress_pct' => 'decimal:2',
            'metadata' => 'array',
        ];
    }

    public function paymentRequests()
    {
        return $this->hasMany(PaymentRequest::class);
    }

    public function progressReports()
    {
        return $this->hasMany(ProgressReport::class);
    }

    public function fmbapProject()
    {
        return $this->hasOne(FmbapProject::class, 'scheme_code', 'scheme_code');
    }

    /**
     * Scope to only active schemes.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Role-aware scope: State users only see their own state's schemes,
     * while Brahmaputra Board, MoJS, and Super Admin can see all states.
     */
    public function scopeForUser($query, ?User $user = null)
    {
        $user = $user ?? auth()->user();
        if (!$user) {
            return $query;
        }

        if ($user->isState() && !empty($user->state)) {
            return $query->where('state', $user->state);
        }

        return $query;
    }

    /**
     * Computed central share amount.
     */
    public function getCentralShareAmountAttribute(): float
    {
        return round($this->sanctioned_amount_cr * $this->central_share_pct / 100, 2);
    }

    /**
     * Computed state share amount.
     */
    public function getStateShareAmountAttribute(): float
    {
        return round($this->sanctioned_amount_cr * $this->state_share_pct / 100, 2);
    }

    /**
     * Enrich scheme with comprehensive financial metrics, MoJS sanction ledger, and remaining balance.
     */
    public function enrichFinancialMetrics(): self
    {
        if ($this->relationLoaded('fmbapProject') && $this->fmbapProject && !empty($this->fmbapProject->funding_pattern)) {
            $parts = explode('/', $this->fmbapProject->funding_pattern);
            if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
                $this->central_share_pct = (int) $parts[0];
                $this->state_share_pct   = (int) $parts[1];
            }
        }

        $centralSharePct = (float) ($this->central_share_pct ?? 90);
        $stateSharePct   = (float) ($this->state_share_pct ?? (100 - $centralSharePct));
        $sanctionedCr    = (float) ($this->sanctioned_amount_cr ?? 0);
        if ($sanctionedCr <= 0 && !empty($this->estimated_cost_lakh)) {
            $sanctionedCr = round(((float) $this->estimated_cost_lakh) / 100, 2);
        }

        $centralEntitlementCr = ($this->central_share_cr !== null && (float) $this->central_share_cr > 0)
            ? round((float) $this->central_share_cr, 2)
            : round($sanctionedCr * ($centralSharePct / 100), 2);
        $stateEntitlementCr = ($this->state_share_cr !== null && (float) $this->state_share_cr >= 0 && $this->central_share_cr !== null)
            ? round((float) $this->state_share_cr, 2)
            : round($sanctionedCr * ($stateSharePct / 100), 2);

        $prs = $this->relationLoaded('paymentRequests')
            ? $this->paymentRequests
            : $this->paymentRequests()->with('bbMonitoringReport')->orderBy('instalment_number', 'asc')->get();

        $approvedPrs = $prs->where('status', 'APPROVED');

        $approvedClaimsSum = round($approvedPrs->sum(function ($pr) {
            return (float) ($pr->approved_amount_cr ?? $pr->requested_amount_cr ?? 0);
        }), 2);

        $curtailedSum = round($approvedPrs->sum(function ($pr) {
            return (float) ($pr->deduction_amount_cr ?? 0);
        }), 2);

        $totalRequestedApprovedClaims = round($approvedPrs->sum(function ($pr) {
            return (float) ($pr->requested_amount_cr ?? 0);
        }), 2);

        $proj = $this->relationLoaded('fmbapProject') ? $this->fmbapProject : null;
        $fmbapReleased = (float) ($proj?->released_central_share_cr ?? 0);
        $utilisedCs = !empty($this->fund_utilised_cs_lakh) ? round(((float) $this->fund_utilised_cs_lakh) / 100, 2) : 0;

        $cumReleased = round(($utilisedCs > 0 || $approvedClaimsSum > 0) ? ($utilisedCs + $approvedClaimsSum) : $fmbapReleased, 2);
        $releasedDisplay = $cumReleased;
        $balanceCr = max(0, round($centralEntitlementCr - $cumReleased, 2));

        // State share released & balance
        $utilisedSs = !empty($this->fund_utilised_ss_lakh) ? round(((float) $this->fund_utilised_ss_lakh) / 100, 2) : 0;
        $explicitStateRel = (float) ($this->state_share_released_cr ?? 0);
        $fmbapStateRel = (float) ($proj?->released_state_share_cr ?? 0);
        $releasedStateCr = round(max($utilisedSs, $explicitStateRel, $fmbapStateRel), 2);
        $balanceStateCr = max(0, round($stateEntitlementCr - $releasedStateCr, 2));

        // Executed amount
        $utilisedTotal = !empty($this->fund_utilised_total_lakh) ? round(((float) $this->fund_utilised_total_lakh) / 100, 2) : 0;
        $executedCr = round(max(
            (float) ($this->executed_amount_cr ?? 0),
            (float) ($proj?->executed_amount_cr ?? 0),
            $utilisedTotal,
            round($cumReleased + $releasedStateCr, 2)
        ), 2);

        // Baseline sheet fund requirement (if any)
        $sheetReqCsCr = !empty($this->fund_req_cs_lakh) ? round(((float) $this->fund_req_cs_lakh) / 100, 2) : 0.0;
        $sheetReqSsCr = !empty($this->fund_req_ss_lakh) ? round(((float) $this->fund_req_ss_lakh) / 100, 2) : 0.0;
        $sheetReqTotalCr = !empty($this->fund_req_total_lakh) ? round(((float) $this->fund_req_total_lakh) / 100, 2) : round($sheetReqCsCr + $sheetReqSsCr, 2);

        $this->executed_amount_cr             = $executedCr;
        $this->funding_ratio                  = ((int) $centralSharePct) . ':' . ((int) $stateSharePct);
        $this->central_share_entitlement_cr   = $centralEntitlementCr;
        $this->state_share_entitlement_cr     = $stateEntitlementCr;
        $this->approved_claims_release_cr     = $approvedClaimsSum;
        $this->curtailed_amount_cr            = $curtailedSum;
        $this->released_central_share_cr      = $releasedDisplay;
        $this->cumulative_released_cr         = $cumReleased;
        $this->released_state_share_cr        = $releasedStateCr;
        $this->balance_central_share_cr       = $balanceCr;
        $this->balance_state_share_cr         = $balanceStateCr;
        $this->sheet_fund_req_cs_cr           = $sheetReqCsCr;
        $this->sheet_fund_req_ss_cr           = $sheetReqSsCr;
        $this->sheet_fund_req_total_cr        = $sheetReqTotalCr;
        $this->total_requested_approved_cr    = $totalRequestedApprovedClaims;

        $this->past_approved_claims = $approvedPrs->map(function ($pr) {
            return [
                'id'                       => $pr->id,
                'instalment_number'        => $pr->instalment_number,
                'requested_amount_cr'      => (float) $pr->requested_amount_cr,
                'bb_recommended_amount_cr' => $pr->bb_recommended_amount_cr !== null ? (float) $pr->bb_recommended_amount_cr : null,
                'bb_recommended_date'      => $pr->bb_recommended_date ? \Carbon\Carbon::parse($pr->bb_recommended_date)->format('d M Y') : null,
                'approved_amount_cr'       => (float) ($pr->approved_amount_cr ?? $pr->requested_amount_cr),
                'deduction_amount_cr'      => (float) ($pr->deduction_amount_cr ?? 0),
                'curtailment_reason'       => $pr->curtailment_reason,
                'sanction_order_no'        => $pr->sanction_order_no,
                'sanction_order_date'      => $pr->sanction_order_date ? \Carbon\Carbon::parse($pr->sanction_order_date)->format('d M Y') : null,
                'sanction_order_doc_path'  => $pr->sanction_order_doc_path,
                'status'                   => $pr->status,
                'approved_at'              => $pr->approved_at ? \Carbon\Carbon::parse($pr->approved_at)->format('d M Y') : null,
            ];
        })->values()->toArray();

        $curtailedPr = $approvedPrs->where('deduction_amount_cr', '>', 0)->first();
        $this->latest_curtailment_reason = $curtailedPr?->curtailment_reason;

        $latestSanctionedPr = $approvedPrs->whereNotNull('sanction_order_no')->first();
        $this->latest_sanction_order_no = $latestSanctionedPr?->sanction_order_no;
        $this->latest_sanction_order_date = $latestSanctionedPr?->sanction_order_date;
        $this->latest_sanction_order_doc_path = $latestSanctionedPr?->sanction_order_doc_path;

        $maxInstalment = $approvedPrs->max('instalment_number');
        $this->next_suggested_instalment = $maxInstalment ? ($maxInstalment + 1) : 1;

        // Check if there is an active, unfulfilled claim in progress (single claim check)
        $activeClaim = $prs->first(function ($pr) {
            return !in_array($pr->status, [PaymentRequest::STATUS_APPROVED, PaymentRequest::STATUS_REJECTED]);
        });
        $this->has_active_claim = (bool) $activeClaim;
        $this->active_claim = $activeClaim ? [
            'id'                       => $activeClaim->id,
            'instalment_number'        => $activeClaim->instalment_number,
            'status'                   => $activeClaim->status,
            'status_label'             => ucwords(strtolower(str_replace('_', ' ', $activeClaim->status))),
            'requested_amount_cr'      => (float) $activeClaim->requested_amount_cr,
            'bb_recommended_amount_cr' => $activeClaim->bb_recommended_amount_cr !== null
                ? (float) $activeClaim->bb_recommended_amount_cr
                : ($activeClaim->bbMonitoringReport?->bb_recommended_amount_cr !== null ? (float) $activeClaim->bbMonitoringReport->bb_recommended_amount_cr : null),
            'bb_recommended_date'      => $activeClaim->bb_recommended_date
                ? \Carbon\Carbon::parse($activeClaim->bb_recommended_date)->format('Y-m-d')
                : ($activeClaim->bbMonitoringReport?->bb_recommended_date ? \Carbon\Carbon::parse($activeClaim->bbMonitoringReport->bb_recommended_date)->format('Y-m-d') : null),
            'bb_recommended_date_label'=> $activeClaim->bb_recommended_date
                ? \Carbon\Carbon::parse($activeClaim->bb_recommended_date)->format('d M Y')
                : ($activeClaim->bbMonitoringReport?->bb_recommended_date ? \Carbon\Carbon::parse($activeClaim->bbMonitoringReport->bb_recommended_date)->format('d M Y') : null),
            'submitted_at'             => $activeClaim->submitted_at ? \Carbon\Carbon::parse($activeClaim->submitted_at)->format('d M Y') : null,
        ] : null;

        // Latest proposal & BB recommendation for Scheme Catalogue columns
        $proposalClaim = $activeClaim ?: $prs->sortByDesc('id')->first();
        if ($proposalClaim && (float) ($proposalClaim->requested_amount_cr ?? 0) > 0) {
            $this->funding_proposal_amount_cr = round((float) $proposalClaim->requested_amount_cr, 2);
            $this->funding_proposal_source    = $activeClaim ? 'ACTIVE_CLAIM' : 'LATEST_CLAIM';
            $this->funding_proposal_status    = $proposalClaim->status;
        } elseif ($sheetReqTotalCr > 0) {
            $this->funding_proposal_amount_cr = $sheetReqTotalCr;
            $this->funding_proposal_source    = 'SHEET_REQ';
            $this->funding_proposal_status    = 'FUND_REQ_PENDING';
        } else {
            $this->funding_proposal_amount_cr = 0.0;
            $this->funding_proposal_source    = 'NONE';
            $this->funding_proposal_status    = null;
        }

        $bbClaim = $prs->sortByDesc('id')->first(function ($pr) {
            return $pr->bb_recommended_amount_cr !== null
                || $pr->bb_recommended_date !== null
                || $pr->bbMonitoringReport?->bb_recommended_amount_cr !== null
                || $pr->bbMonitoringReport?->bb_recommended_date !== null;
        });

        $bbRecAmt = $bbClaim?->bb_recommended_amount_cr ?? $bbClaim?->bbMonitoringReport?->bb_recommended_amount_cr;
        $bbRecDate = $bbClaim?->bb_recommended_date ?? $bbClaim?->bbMonitoringReport?->bb_recommended_date;
        $this->bb_recommended_amount_cr = $bbRecAmt !== null ? round((float) $bbRecAmt, 2) : null;
        $this->bb_recommended_date = $bbRecDate ? \Carbon\Carbon::parse($bbRecDate)->format('Y-m-d') : null;
        $this->bb_recommended_date_label = $bbRecDate ? \Carbon\Carbon::parse($bbRecDate)->format('d M Y') : null;

        return $this;
    }

    /**
     * Check if this scheme has an active, unfulfilled fund claim currently under processing.
     */
    public function hasActiveClaim(): bool
    {
        return $this->paymentRequests()
            ->whereNotIn('status', [PaymentRequest::STATUS_APPROVED, PaymentRequest::STATUS_REJECTED])
            ->exists();
    }

    /**
     * Get the active, unfulfilled fund claim if any.
     */
    public function getActiveClaim(): ?PaymentRequest
    {
        return $this->paymentRequests()
            ->whereNotIn('status', [PaymentRequest::STATUS_APPROVED, PaymentRequest::STATUS_REJECTED])
            ->latest('id')
            ->first();
    }
}

