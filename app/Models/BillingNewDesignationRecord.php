<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class BillingNewDesignationRecord extends Model
{
    protected $fillable = ['facility_id', 'service_type', 'review_month', 'scope_id', 'actor_id', 'evidence'];
    protected $casts = ['evidence' => 'encrypted:array'];
    protected $hidden = ['evidence'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('New designation review history is append-only.'));
        static::deleting(fn () => throw new \LogicException('New designation review history is append-only.'));
    }
}
