<?php

namespace App\Console\Commands;

use App\Models\Facility;
use App\Services\Billing\ReservationAttendanceReview;
use App\Services\YoyakuApiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class RefreshBillingReservations extends Command
{
    protected $signature = 'yoyaku:refresh-billing-reservations';

    protected $description = 'P-YOYAKUの前月・当月の予約を請求照合用に取得します';

    public function handle(ReservationAttendanceReview $review, YoyakuApiService $api): int
    {
        if (!Schema::hasTable('billing_reservation_snapshots')) return self::SUCCESS;

        $month = now('Asia/Tokyo')->startOfMonth();
        $months = [$month->copy()->subMonth()->format('Y-m'), $month->format('Y-m')];
        $failed = false;
        $facilities = Facility::where('is_active', true)->whereNotNull('yoyaku_business_id')
            ->whereHas('children', fn ($children) => $children->whereNotNull('yoyaku_user_id'))->lazyById();
        foreach ($facilities as $facility) {
            if (!$review->scope($facility)) continue;
            foreach ($months as $target) {
                try {
                    $results = $review->refresh($facility, $target, $api);
                    if (($results['failed'] ?? 0) === 0) continue;
                    $this->warn("事業所 {$facility->id} の {$target} に予約を取得できなかった日があります。");
                } catch (\Throwable) {
                    $this->warn("事業所 {$facility->id} の {$target} の予約を更新できませんでした。");
                }
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
