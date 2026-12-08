<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BillingPreflightRecord extends Model
{
    protected $fillable = ['facility_id', 'child_id', 'year_month', 'actor_id', 'kind', 'basis_hash', 'result'];
    protected $casts = ['result' => 'encrypted:array'];
    protected $hidden = ['result'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Preflight history is append-only.'));
        static::deleting(fn () => throw new \LogicException('Preflight history is append-only.'));
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
