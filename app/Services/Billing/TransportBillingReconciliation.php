<?php

namespace App\Services\Billing;

use App\Models\BillingDetailLine;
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
        $details = $period?->billingDetails()->when($child !== null, fn ($query) => $query->where('child_id', $child))
            ->whereHas('child', fn ($query) => $query->withTrashed()->where('facility_id', $facility->id))
            ->with(['child' => fn ($query) => $query->withTrashed()->select('id', 'name')])
            ->get(['id', 'child_id', 'status'])->keyBy('id') ?? collect();
        $detailChildren = $details->pluck('child_id', 'id');
        $calculated = $detailChildren->flip();
        $transportClaims = DailyServiceRecord::whereIn('billing_detail_id', $detailChildren->keys())->with('serviceCodeMaster')
            ->get()->filter(fn ($line) => TransportEvidence::additionDirection($line->serviceCodeMaster) !== null);
        $claims = $transportClaims->groupBy('usage_record_id');
        $records = UsageRecord::withTrashed()->where('facility_id', $facility->id)->where('date', 'like', $month.'%')
            ->when($child !== null, fn ($query) => $query->where('child_id', $child))
            ->with('child:id,name,yoyaku_user_id')->orderBy('date')->orderBy('child_id')->get();

        $reconciled = $records->flatMap(function (UsageRecord $record) use ($facility, $claims, $detailChildren, $calculated) {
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
        });

        $recordChildren = $records->pluck('child_id', 'id');
        $unmatched = $transportClaims->reject(fn ($line) =>
            $recordChildren->get($line->usage_record_id) === $detailChildren->get($line->billing_detail_id))
            ->groupBy([
                fn ($line) => $detailChildren->get($line->billing_detail_id),
                fn ($line) => TransportEvidence::additionDirection($line->serviceCodeMaster),
            ])->flatMap(fn ($directions) => $directions->map(function ($lines, $direction) use ($details) {
                $detail = $details->get($lines->first()->billing_detail_id);

                return [
                    'child_id' => $detail->child_id, 'child_name' => $detail->child?->name, 'date' => null,
                    'direction' => $direction, 'plan' => 'unavailable', 'recorded_at' => null, 'actual' => 'unlinked_record',
                    'claimed' => $lines->count(), 'alerts' => ['unmatched_usage'],
                ];
            })->values());

        return $reconciled->concat($unmatched)
            ->concat($this->aggregateMismatches($details, $transportClaims, $facility->id, $month))->values();
    }

    public function aggregateMismatches(Collection $details, Collection $daily, int $facility, string $month): Collection
    {
        $drafts = $details->whereNotIn('status', ['confirmed', 'submitted', 'corrected']);
        if ($drafts->isEmpty()) {
            return collect();
        }
        $direction = fn ($line) => TransportEvidence::additionDirection($line->serviceCodeMaster);
        $group = fn (Collection $lines) => $lines->filter(fn ($line) => $direction($line) !== null)
            ->groupBy(['billing_detail_id', $direction]);
        $byDetail = $group($daily);
        $aggregate = $group(BillingDetailLine::whereIn('billing_detail_id', $drafts->pluck('id'))
            ->with('serviceCodeMaster')->get());

        return $drafts->flatMap(function ($detail) use ($byDetail, $aggregate, $facility, $month) {
            $mismatches = collect(TransportEvidence::DIRECTIONS)->filter(fn ($direction) => !DailyClaimAggregation::matches(
                $byDetail->get($detail->id, collect())->get($direction, collect()),
                $aggregate->get($detail->id, collect())->get($direction, collect())));
            if ($mismatches->isEmpty() || TransportEvidence::paid($facility, $detail->child_id, $month)) {
                return [];
            }

            return $mismatches->map(fn ($direction) => [
                'child_id' => $detail->child_id, 'child_name' => $detail->child?->name, 'date' => null,
                'direction' => $direction, 'plan' => null, 'recorded_at' => null, 'actual' => null,
                'claimed' => $aggregate->get($detail->id, collect())->get($direction, collect())->sum('count'),
                'alerts' => ['transport_aggregate_mismatch'],
            ])->values()->all();
        })->values();
    }
}
