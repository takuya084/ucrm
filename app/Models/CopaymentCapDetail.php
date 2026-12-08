<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class CopaymentCapDetail extends Model
{
    use HasFactory;

    protected $fillable = [
        'copayment_cap_management_id',
        'facility_id',
        'billable_facility_type',
        'billable_facility_id',
        'facility_name',
        'total_amount',
        'copayment_amount',
        'adjusted_amount',
        'is_managing_facility',
        'amounts_recorded',
    ];

    protected $casts = [
        'is_managing_facility' => 'boolean',
        'amounts_recorded' => 'boolean',
    ];

    public function copaymentCapManagement(): BelongsTo
    {
        return $this->belongsTo(CopaymentCapManagement::class);
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function billableFacility(): MorphTo
    {
        return $this->morphTo();
    }

    public function isExternal(): bool
    {
        return $this->billable_facility_type === ExternalFacility::class;
    }

    public function hasRecordedAmounts(): bool
    {
        // Older placeholders were zero in both fields. Positive amounts indicate an entry.
        return !$this->isExternal()
            || ($this->amounts_recorded ?? ($this->total_amount > 0 || $this->copayment_amount > 0));
    }
}
