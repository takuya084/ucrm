<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BillingExtensionStaffing extends Model
{
    protected $table = 'billing_extension_staffing';
    protected $fillable = ['facility_id', 'usage_record_id', 'actor_id', 'basis_hash', 'evidence'];
    protected $casts = ['evidence' => 'encrypted:array'];
    protected $hidden = ['evidence'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
