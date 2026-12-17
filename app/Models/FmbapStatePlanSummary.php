<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FmbapStatePlanSummary extends Model
{
    use HasFactory;

    protected $fillable = [
        'sl_no',
        'state',
        'xi_works',
        'xi_cost_cr',
        'xi_released_cr',
        'xii_works',
        'xii_cost_cr',
        'xii_released_cr',
        'total_xi_xii_works',
        'total_xi_xii_cost_cr',
        'total_xi_xii_released_cr',
        'beyond_xii_works',
        'beyond_xii_cost_cr',
        'yearly_releases',
        'total_released_cr',
        'balance_ss_cr',
        'balance_cs_cr',
        'balance_total_cr',
        'uc_tracker_json',
    ];

    protected function casts(): array
    {
        return [
            'yearly_releases'          => 'array',
            'uc_tracker_json'          => 'array',
            'xi_cost_cr'               => 'decimal:2',
            'xi_released_cr'           => 'decimal:2',
            'xii_cost_cr'              => 'decimal:2',
            'xii_released_cr'          => 'decimal:2',
            'total_xi_xii_cost_cr'     => 'decimal:2',
            'total_xi_xii_released_cr' => 'decimal:2',
            'beyond_xii_cost_cr'       => 'decimal:3',
            'total_released_cr'        => 'decimal:2',
            'balance_ss_cr'            => 'decimal:2',
            'balance_cs_cr'            => 'decimal:2',
            'balance_total_cr'         => 'decimal:2',
        ];
    }
}
