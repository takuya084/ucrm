<?php

namespace App\Services\Billing;

use App\Models\BillingPeriod;
use App\Models\DailyServiceRecord;
use App\Models\Facility;
use App\Models\UsageRecord;
use App\Services\TransportEvidence;
use Illuminate\Support\Collection;

final class TransportBillingReconciliation
{
    public function forMonth(Facility $facility, string $month, ?BillingPeriod $period, ?int $child = null): Collection
    {
        $detailChildren = $period?->billingDetails()->when($child !== null, fn ($query) => $query->where('child_id', $child))
            ->pluck('child_id', 'id') ?? collect();
        $calculated = $detailChildren->flip();
        $claims = DailyServiceRecord::whereIn('billing_detail_id', $detailChildren->keys())->with('serviceCodeMaster')
            ->get()->groupBy('usage_record_id');
        $records = UsageRecord::withTrashed()->where('facility_id', $facility->id)->where('date', 'like', $month.'%')
            ->when($child !== null, fn ($query) => $query->where('child_id', $child))
            ->with('child:id,name,yoyaku_user_id')->orderBy('date')->orderBy('child_id')->get();

        return $records->flatMap(function (UsageRecord $record) use ($facility, $claims, $detailChildren, $calculated) {
            $linked = $facility->yoyaku_business_id && $record->child?->yoyaku_user_id;
            $directions = $claims->get($record->id, collect())->filter(
                fn (DailyServiceRecord $daily) => $detailChildren->get($daily->billing_detail_id) === $record->child_id
            )->map(fn (DailyServiceRecord $daily) => TransportEvidence::additionDirection($daily->serviceCodeMaster))->countBy();

            return collect(TransportEvidence::DIRECTIONS)->map(function (string $direction) use ($record, $directions, $linked, $calculated) {
                $evidence = $record->transport_evidence ?? [];
                $manual = $evidence['manual'][$direction] ?? null;
                $remote = $evidence['remote'][$direction] ?? null;
                $plan = $remote['plan'] ?? ($linked ? 'unknown' : 'unlinked');
                $at = $remote['at'] ?? null;
                $attended = $record->status === 'attended' && !$record->trashed();
                $performed = TransportEvidence::performed($record, $direction);
                $actual = !$attended ? 'absent' : ($performed ? 'performed' : ($manual === 'none' ? 'none' : 'unknown'));
                $count = $calculated->has($record->child_id) ? $directions->get($direction, 0) : null;
                if ($record->trashed() && !$count) {
                    return null;
                }
                if (!$linked && !$remote && !$manual && !$record->{$direction.'_done'} && !$count) {
                    return null;
                }

                $alerts = [];
                if (!$attended && ($at || $record->{$direction.'_done'})) {
                    $alerts[] = 'absent_conflict';
                }
                if ($plan === 'guardian' && ($at || $manual === 'performed' || $record->{$direction.'_done'})) {
                    $alerts[] = 'guardian_conflict';
                } elseif ($at && $manual === 'none') {
                    $alerts[] = 'operation_conflict';
                } elseif ($attended && $actual === 'unknown' && in_array($plan, ['facility', 'unknown'], true)) {
                    $alerts[] = 'unconfirmed';
                } elseif ($performed && in_array($plan, ['none', 'missing'], true)) {
                    $alerts[] = 'unplanned';
                }
                if ($count > 0 && (!$performed || !$record->billing_target)) {
                    $alerts[] = 'unsupported_claim';
                } elseif ($count === 0 && $performed && $record->billing_target) {
                    $alerts[] = 'missing_claim';
                } elseif ($count > 1) {
                    $alerts[] = 'multiple_claims';
                }

                return [
                    'child_id' => $record->child_id,
                    'child_name' => $record->child?->name,
                    'date' => $record->date->toDateString(),
                    'direction' => $direction,
                    'plan' => $plan,
                    'recorded_at' => $at ? \Carbon\Carbon::parse($at, 'Asia/Tokyo')->setTimezone('Asia/Tokyo')->format('H:i') : null,
                    'actual' => $actual,
                    'claimed' => $count,
                    'alerts' => $alerts,
                ];
            })->filter();
        })->values();
    }
}
