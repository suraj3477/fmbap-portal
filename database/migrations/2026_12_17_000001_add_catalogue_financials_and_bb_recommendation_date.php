<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schemes', function (Blueprint $table) {
            if (!Schema::hasColumn('schemes', 'executed_amount_cr')) {
                $table->decimal('executed_amount_cr', 12, 2)->default(0)->after('estimated_cost_lakh');
            }
            if (!Schema::hasColumn('schemes', 'central_share_cr')) {
                $table->decimal('central_share_cr', 12, 2)->nullable()->after('state_share_pct');
            }
            if (!Schema::hasColumn('schemes', 'state_share_cr')) {
                $table->decimal('state_share_cr', 12, 2)->nullable()->after('central_share_cr');
            }
            if (!Schema::hasColumn('schemes', 'state_share_released_cr')) {
                $table->decimal('state_share_released_cr', 12, 2)->default(0)->after('state_share_cr');
            }
        });

        Schema::table('bb_monitoring_reports', function (Blueprint $table) {
            if (!Schema::hasColumn('bb_monitoring_reports', 'bb_recommended_date')) {
                $table->date('bb_recommended_date')->nullable()->after('bb_recommended_amount_cr');
            }
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('payment_requests', 'bb_recommended_date')) {
                $table->date('bb_recommended_date')->nullable()->after('bb_recommended_amount_cr');
            }
        });

        Schema::table('payment_request_revisions', function (Blueprint $table) {
            if (!Schema::hasColumn('payment_request_revisions', 'bb_recommended_date')) {
                $table->date('bb_recommended_date')->nullable()->after('bb_recommended_amount_cr');
            }
        });

        if (!Schema::hasTable('fmbap_state_plan_summaries')) {
            Schema::create('fmbap_state_plan_summaries', function (Blueprint $table) {
                $table->id();
                $table->integer('sl_no')->default(0);
                $table->string('state')->unique();
                $table->integer('xi_works')->default(0);
                $table->decimal('xi_cost_cr', 12, 2)->default(0);
                $table->decimal('xi_released_cr', 12, 2)->default(0);
                $table->integer('xii_works')->default(0);
                $table->decimal('xii_cost_cr', 12, 2)->default(0);
                $table->decimal('xii_released_cr', 12, 2)->default(0);
                $table->integer('total_xi_xii_works')->default(0);
                $table->decimal('total_xi_xii_cost_cr', 12, 2)->default(0);
                $table->decimal('total_xi_xii_released_cr', 12, 2)->default(0);
                $table->integer('beyond_xii_works')->default(0);
                $table->decimal('beyond_xii_cost_cr', 12, 3)->default(0);
                $table->json('yearly_releases')->nullable();
                $table->decimal('total_released_cr', 12, 2)->default(0);
                $table->decimal('balance_ss_cr', 12, 2)->default(0);
                $table->decimal('balance_cs_cr', 12, 2)->default(0);
                $table->decimal('balance_total_cr', 12, 2)->default(0);
                $table->json('uc_tracker_json')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fmbap_state_plan_summaries');

        Schema::table('payment_request_revisions', function (Blueprint $table) {
            if (Schema::hasColumn('payment_request_revisions', 'bb_recommended_date')) {
                $table->dropColumn('bb_recommended_date');
            }
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            if (Schema::hasColumn('payment_requests', 'bb_recommended_date')) {
                $table->dropColumn('bb_recommended_date');
            }
        });

        Schema::table('bb_monitoring_reports', function (Blueprint $table) {
            if (Schema::hasColumn('bb_monitoring_reports', 'bb_recommended_date')) {
                $table->dropColumn('bb_recommended_date');
            }
        });

        Schema::table('schemes', function (Blueprint $table) {
            $cols = array_filter([
                Schema::hasColumn('schemes', 'executed_amount_cr') ? 'executed_amount_cr' : null,
                Schema::hasColumn('schemes', 'central_share_cr') ? 'central_share_cr' : null,
                Schema::hasColumn('schemes', 'state_share_cr') ? 'state_share_cr' : null,
                Schema::hasColumn('schemes', 'state_share_released_cr') ? 'state_share_released_cr' : null,
            ]);
            if (!empty($cols)) {
                $table->dropColumn(array_values($cols));
            }
        });
    }
};
