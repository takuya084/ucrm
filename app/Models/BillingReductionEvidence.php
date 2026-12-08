<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

final class BillingReductionEvidence extends Model
{
    use Auditable;

    protected $table = 'billing_reduction_evidence';
    protected $fillable = ['facility_id', 'service_type', 'review_month', 'kind', 'scope_id', 'evidence'];
    protected $casts = ['evidence' => 'encrypted:array'];
}
