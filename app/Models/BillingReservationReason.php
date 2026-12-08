<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BillingReservationReason extends Model
{
    protected $fillable = ['facility_id', 'child_id', 'actor_id', 'service_date', 'basis_hash', 'evidence'];

    protected $casts = ['evidence' => 'encrypted:array'];

    protected $hidden = ['evidence'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
