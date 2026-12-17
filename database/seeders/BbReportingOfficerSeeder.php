<?php

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\BbMonitoringReport;
use App\Models\FmbapProject;
use App\Models\FmbapStatePlanSummary;
use App\Models\PaymentRequest;
use App\Models\PaymentRequestRevision;
use App\Models\ProgressReport;
use App\Models\Scheme;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BbReportingOfficerSeeder extends Seeder
{
    public function run(): void
    {
        $jsonPath = database_path('data/bb_official_workbook.json');
        if (!file_exists($jsonPath)) {
            $this->command?->error("Dataset file not found: {$jsonPath}");
            return;
        }

        $payload = json_decode(file_get_contents($jsonPath), true);
        $schemesData = $payload['schemes'] ?? [];
        $summariesData = $payload['summaries'] ?? [];

        DB::transaction(function () use ($schemesData, $summariesData) {
            // Clear synthetic/dummy workflow & project data while preserving registered Users
            AuditLog::whereIn('auditable_type', [
                PaymentRequest::class,
                BbMonitoringReport::class,
                ProgressReport::class,
            ])->delete();

            ProgressReport::query()->delete();
            BbMonitoringReport::query()->delete();
            PaymentRequestRevision::query()->delete();
            PaymentRequest::query()->delete();
            FmbapProject::query()->delete();
            Scheme::query()->delete();
            FmbapStatePlanSummary::query()->delete();

            $createdSchemes = [];

            foreach ($schemesData as $row) {
                $fy = match ($row['plan_period']) {
                    'Beyond XII Plan' => '2026-2027',
                    'XII Plan'        => '2022-2023',
                    default           => '2022-2023',
                };

                $scheme = Scheme::create([
                    'scheme_code'              => $row['scheme_code'],
                    'scheme_name'              => $row['scheme_name'],
                    'division'                 => $row['division'],
                    'district'                 => $row['district'],
                    'state'                    => $row['state'],
                    'river_basin'              => $row['river_basin'],
                    'plan_period'              => $row['plan_period'],
                    'sanctioned_amount_cr'     => $row['sanctioned_amount_cr'],
                    'estimated_cost_lakh'      => $row['estimated_cost_lakh'],
                    'executed_amount_cr'       => $row['executed_amount_cr'],
                    'fund_utilised_cs_lakh'    => $row['fund_utilised_cs_lakh'],
                    'fund_utilised_ss_lakh'    => $row['fund_utilised_ss_lakh'],
                    'fund_utilised_total_lakh' => $row['fund_utilised_total_lakh'],
                    'fund_req_cs_lakh'         => $row['fund_req_cs_lakh'],
                    'fund_req_ss_lakh'         => $row['fund_req_ss_lakh'],
                    'fund_req_total_lakh'      => $row['fund_req_total_lakh'],
                    'central_share_pct'        => $row['central_share_pct'],
                    'state_share_pct'          => $row['state_share_pct'],
                    'central_share_cr'         => $row['central_share_cr'],
                    'state_share_cr'           => $row['state_share_cr'],
                    'state_share_released_cr'  => $row['state_share_released_cr'],
                    'project_type'             => $row['project_type'],
                    'physical_status'          => $row['physical_status'],
                    'physical_progress_pct'    => $row['physical_progress_pct'],
                    'is_active'                => true,
                    'metadata'                 => [
                        'sl_no'               => $row['sl_no'],
                        'original_sheet_code' => $row['original_sheet_code'],
                        'financial_year'      => $fy,
                        'source'              => 'Brahmaputra Board Official Excel Sheet',
                        'updated_by'          => $row['physical_status'] === 'Completed' ? 'MoJS / BB Records' : 'State WRD',
                    ],
                ]);

                $createdSchemes[$row['scheme_code']] = $scheme;
            }

            foreach ($summariesData as $summary) {
                FmbapStatePlanSummary::create($summary);
            }

            // Seed realistic active workflow proposals & BB recommendations on ongoing Beyond XII Plan schemes
            $stateUser = User::where('role', 'state_official')->where('state', 'Assam')->first()
                ?? User::where('role', 'super_admin')->first()
                ?? User::first();
            $bbUser = User::where('role', 'board_official')->first() ?? $stateUser;

            if ($stateUser && isset($createdSchemes['AS-2101'])) {
                $as2101 = $createdSchemes['AS-2101'];
                $prAs = PaymentRequest::create([
                    'scheme_id'                      => $as2101->id,
                    'user_id'                        => $stateUser->id,
                    'state'                          => 'Assam',
                    'status'                         => PaymentRequest::STATUS_FORWARDED_TO_MOJS,
                    'requested_amount_cr'            => 15.00,
                    'bb_recommended_amount_cr'       => 12.50,
                    'bb_recommended_date'            => '2026-12-05',
                    'instalment_number'              => 2,
                    'bank_details'                   => 'Assam WRD SNA A/C (PFMS Linked) - SBI Dispur',
                    'state_remarks'                  => 'Proposal submitted against ongoing River Aie flood protection works (70% completed; pending requirement ₹33.71 Cr).',
                    'physical_progress_pct'          => 70.00,
                    'physical_progress_description'  => 'Revetment and embankment raising works in Chirang reach at 70% physical progress.',
                    'financial_progress_pct'         => 58.80,
                    'financial_progress_description' => '₹68.17 Cr utilised (CS ₹56.58 Cr + SS ₹11.59 Cr).',
                    'narrative_progress_report'      => 'River Aie bank protection across 12 villages completed up to 70% milestone.',
                    'bb_decision'                    => 'FORWARDED_TO_MOJS',
                    'bb_remarks'                     => 'Verified 70% physical execution on site; recommended ₹12.50 Cr release on 05 Dec 2026.',
                    'mojs_decision'                  => 'PENDING',
                    'submitted_at'                   => now()->subDays(16),
                    'forwarded_to_mojs_at'           => now()->subDays(12),
                ]);

                BbMonitoringReport::create([
                    'payment_request_id'                => $prAs->id,
                    'bb_user_id'                        => $bbUser->id,
                    'inspection_date'                   => '2026-12-04',
                    'site_description'                  => 'Chirang River Aie protection reach - spur & launching apron works inspected',
                    'bb_physical_progress_pct'          => 70.00,
                    'bb_physical_progress_description'  => 'Found 70% physical progress matching State submission.',
                    'bb_financial_progress_pct'         => 58.80,
                    'bb_financial_progress_description' => 'Voucher audit matches ₹68.17 Cr utilised.',
                    'bb_recommended_amount_cr'          => 12.50,
                    'bb_recommended_date'               => '2026-12-05',
                    'bb_recommendation_justification'   => 'Recommended ₹12.50 Cr against ₹15.00 Cr State proposal pending final geotextile QA bills for ₹2.50 Cr.',
                    'status'                            => 'SUBMITTED',
                    'remarks'                           => 'Recommended for MoJS consideration.',
                    'submitted_at'                      => now()->subDays(12),
                ]);

                $prAs->createRevisionSnapshot('BB Inspection Completed (Recommended ₹12.50 Cr on 05 Dec 2026)', $bbUser);

                ProgressReport::create([
                    'scheme_id'                      => $as2101->id,
                    'user_id'                        => $stateUser->id,
                    'state'                          => 'Assam',
                    'reporting_period'               => 'December 2026',
                    'reporting_month'                => 12,
                    'reporting_year'                 => 2026,
                    'physical_progress_pct'          => 70.00,
                    'physical_progress_description'  => 'Embankment & revetment works along River Aie.',
                    'financial_progress_pct'         => 58.80,
                    'financial_progress_description' => 'Cumulative utilised ₹68.17 Cr.',
                    'narrative_report'               => 'Active ongoing Beyond XII Plan scheme in Chirang (70% physical progress along River Aie).',
                    'status'                         => ProgressReport::STATUS_REVIEWED_BY_BB,
                    'bb_remarks'                     => 'Verified during BB monitoring visit.',
                    'bb_reviewed_at'                 => now()->subDays(10),
                ]);
            }

            if ($stateUser && isset($createdSchemes['Man-2101'])) {
                $man = $createdSchemes['Man-2101'];
                $prMan = PaymentRequest::create([
                    'scheme_id'                      => $man->id,
                    'user_id'                        => $stateUser->id,
                    'state'                          => 'Manipur',
                    'status'                         => PaymentRequest::STATUS_FORWARDED_TO_MOJS,
                    'requested_amount_cr'            => 24.50,
                    'bb_recommended_amount_cr'       => 22.00,
                    'bb_recommended_date'            => '2026-12-10',
                    'instalment_number'              => 3,
                    'bank_details'                   => 'Manipur WRD SNA A/C (PFMS Linked) - Imphal',
                    'state_remarks'                  => 'Critical Flood Control Manipur River Basin - balance CS ₹43.13 Cr; instalment ₹24.50 Cr proposed.',
                    'physical_progress_pct'          => 89.59,
                    'physical_progress_description'  => '89.59% works completed along Manipur River basin.',
                    'financial_progress_pct'         => 89.59,
                    'financial_progress_description' => '₹412.49 Cr utilised out of ₹460.43 Cr.',
                    'bb_decision'                    => 'FORWARDED_TO_MOJS',
                    'bb_remarks'                     => 'BB field inspection validated 89.59% execution; ₹22.00 Cr recommended.',
                    'mojs_decision'                  => 'PENDING',
                    'submitted_at'                   => now()->subDays(11),
                    'forwarded_to_mojs_at'           => now()->subDays(7),
                ]);

                BbMonitoringReport::create([
                    'payment_request_id'                => $prMan->id,
                    'bb_user_id'                        => $bbUser->id,
                    'inspection_date'                   => '2026-12-09',
                    'site_description'                  => 'Manipur River basin anti-erosion & flood control works reach inspection.',
                    'bb_physical_progress_pct'          => 89.59,
                    'bb_physical_progress_description'  => 'Confirmed 89.59% progress on ground.',
                    'bb_financial_progress_pct'         => 89.59,
                    'bb_financial_progress_description' => '₹412.49 Cr expenditure verified.',
                    'bb_recommended_amount_cr'          => 22.00,
                    'bb_recommended_date'               => '2026-12-10',
                    'bb_recommendation_justification'   => 'Recommended ₹22.00 Cr on 10 Dec 2026 for penultimate works.',
                    'status'                            => 'SUBMITTED',
                    'remarks'                           => 'Forwarded to MoJS.',
                    'submitted_at'                      => now()->subDays(7),
                ]);
            }

            if ($stateUser && isset($createdSchemes['ArP-1-B12'])) {
                $arpB1 = $createdSchemes['ArP-1-B12'];
                PaymentRequest::create([
                    'scheme_id'                      => $arpB1->id,
                    'user_id'                        => $stateUser->id,
                    'state'                          => 'Arunachal Pradesh',
                    'status'                         => PaymentRequest::STATUS_SUBMITTED_TO_BB,
                    'requested_amount_cr'            => 18.00,
                    'instalment_number'              => 2,
                    'bank_details'                   => 'Arunachal Pradesh WRD SNA Account - Itanagar',
                    'state_remarks'                  => 'Seijosa Decorai upstream protection works (15% progress) - State funding proposal for ₹18.00 Cr awaiting BB inspection & recommendation.',
                    'physical_progress_pct'          => 15.00,
                    'physical_progress_description'  => '15% initial river protection works executed at Seijosa.',
                    'financial_progress_pct'         => 51.73,
                    'financial_progress_description' => '₹42.50 Cr utilised (CS ₹41.25 Cr + SS ₹1.25 Cr).',
                    'bb_decision'                    => 'PENDING',
                    'mojs_decision'                  => 'PENDING',
                    'submitted_at'                   => now()->subDays(4),
                ]);
            }
        });

        $this->command?->info('Seeded 240 official schemes, 9 state plan summaries, and sample BB workflows cleanly.');
    }
}
