<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ErrorClaim extends Model
{
    use HasFactory;

    protected $fillable = [
        'facility_id',
        'billing_detail_id',
        'original_year_month',
        'child_id',
        'claim_type',
        'reason',
        'status',
        'submitted_at',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'submission_date' => 'date:Y-m-d',
        'submission_reference' => 'encrypted',
    ];

    protected $hidden = ['submission_reference', 'submission_recorded_by'];

    public function needsSubmissionCheck(): bool
    {
        return $this->status === 'submitted' && $this->submission_date === null;
    }

    public function displayStatus(): string
    {
        return $this->needsSubmissionCheck()
            ? '提出状況を確認'
            : (self::STATUS_LABELS[$this->status] ?? '要確認');
    }

    public const TYPE_LABELS = [
        'full_cancel'        => '全額取消',
        'partial_correction' => '一部修正',
    ];

    public const STATUS_LABELS = [
        'draft'     => '下書き',
        'submitted' => '提出済',
        'accepted'  => '受理',
        'rejected'  => '却下',
    ];

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function billingDetail(): BelongsTo
    {
        return $this->belongsTo(BillingDetail::class);
    }

    public function child(): BelongsTo
    {
        return $this->belongsTo(Child::class);
    }
}
