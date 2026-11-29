<?php

namespace App\Observers;

use App\Jobs\PushYoyakuBooking;
use App\Models\UsageRecord;

class UsageRecordObserver
{
    /**
     * p-yoyaku の webhook を起点とする保存では push を抑制する
     * （受信データをそのまま送り返すエコーループ・重複予約の防止）
     */
    private static bool $suppressPush = false;

    public static function withoutPush(callable $callback): mixed
    {
        $previous=static::$suppressPush;
        static::$suppressPush = true;
        try {
            return $callback();
        } finally {
            static::$suppressPush = $previous;
        }
    }

    public function saved(UsageRecord $record): void
    {
        // Actual attendance and billing evidence are never reservation instructions.
        if (static::$suppressPush || !in_array($record->status, ['absent', 'absent_notice', 'cancel'], true)
            || (!$record->wasRecentlyCreated && !$record->wasChanged('status'))) {
            return;
        }
        PushYoyakuBooking::dispatch($record->id)->afterCommit();
    }

    public function deleted(UsageRecord $record): void
    {
        if (static::$suppressPush) {
            return;
        }
        PushYoyakuBooking::dispatch($record->id, delete: true)->afterCommit();
    }
}
