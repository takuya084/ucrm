<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * 上限額管理結果票の国保連とのやりとり（作成・送付・受付・審査・修正や取消の理由）。追記専用。
 * 誤って記録した場合も行を消さず、新しい出来事を追記する。
 */
class NhifCapResultEvent extends Model
{
    public const UPDATED_AT = null;

    /** 職員が記録する出来事（作成・送付・受付は請求ボードの記録から自動で追記する） */
    public const MANUAL_KINDS = ['sent', 'accepted', 'rejected', 'decided', 'returned', 'revision_requested', 'cancel_requested'];

    protected $guarded = [];

    protected $casts = [
        'occurred_on' => 'date',
        'reason' => 'encrypted',
        'payload' => 'encrypted:array',
        'created_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Cap result events are append-only.'));
        static::deleting(fn () => throw new LogicException('Cap result events are append-only.'));
    }

    public function management()
    {
        return $this->belongsTo(CopaymentCapManagement::class, 'copayment_cap_management_id');
    }
}
