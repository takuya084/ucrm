<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BillingInterofficeEvidence extends Model
{
    protected $fillable = ['facility_id', 'child_id', 'external_facility_id', 'actor_id', 'year_month', 'kind', 'case_id', 'evidence'];

    protected $casts = ['evidence' => 'encrypted:array'];

    protected $hidden = ['evidence'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
