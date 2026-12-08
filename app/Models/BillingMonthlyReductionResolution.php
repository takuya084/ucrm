<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class BillingMonthlyReductionResolution extends Model
{
    protected $fillable = ['facility_id', 'child_id', 'year_month', 'service_type', 'actor_id', 'basis_hash', 'evidence'];
    protected $casts = ['evidence' => 'encrypted:array'];
    protected $hidden = ['evidence'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Monthly reduction resolution history is append-only.'));
        static::deleting(fn () => throw new \LogicException('Monthly reduction resolution history is append-only.'));
    }
}
