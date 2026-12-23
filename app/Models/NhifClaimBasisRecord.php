<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * 確定時点の明細書根拠（契約情報・日数情報・受給者証）。追記専用。
 * 訂正後の再確定は新しい revision を追加し、元の行は残す。
 */
class NhifClaimBasisRecord extends Model
{
    protected $table = 'nhif_claim_bases';

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['payload' => 'encrypted:array', 'revision' => 'integer', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Confirmed claim bases are append-only.'));
        static::deleting(fn () => throw new LogicException('Confirmed claim bases are append-only.'));
    }

    public function billingDetail()
    {
        return $this->belongsTo(BillingDetail::class);
    }
}
