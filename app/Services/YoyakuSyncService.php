<?php

namespace App\Services;

use App\Exceptions\BillingPeriodLockedException;
use App\Models\BillingPeriod;
use App\Models\Child;
use App\Models\Facility;
use App\Models\UsageRecord;
use App\Observers\UsageRecordObserver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class YoyakuSyncService
{
    public function __construct(private YoyakuApiService $api) {}

    /**
     * Import transport flags into existing attended records, the source for billing.
     * Never create attendance, restore cancellations, or directly modify billing rows.
     *
     * @return array{imported:int, skipped:int}
     */
    public function importActuals(int $facilityId, string $date): array
    {
        Validator::make(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']])->validate();
        $facility = Facility::findOrFail($facilityId);
        if (!$facility->yoyaku_business_id) {
            return ['imported' => 0, 'skipped' => 0];
        }
        $this->assertUniqueFacility($facility);

        // Do not hold database locks during the HTTP request.
        $actuals = $this->api->getActuals($date, (int) $facility->yoyaku_business_id, $facilityId);
        $schedule = $this->api->getDailySchedule($date, (int) $facility->yoyaku_business_id, $facilityId);
        if ($actuals === null || $schedule === null) {
            throw new \RuntimeException('Transport actuals could not be retrieved');
        }
        if (!array_is_list($actuals) || !array_is_list($schedule)) {
            throw new \RuntimeException('Invalid transport actuals response');
        }
        $plans = [];
        foreach ($schedule as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('Invalid transport schedule response');
            }
            Validator::make($row, [
                'user_id' => ['required', 'integer', 'min:1'],
                'pickup_time' => ['present', 'nullable', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D'],
                'dropoff_time' => ['present', 'nullable', 'regex:/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D'],
                'pickup_location' => ['present', 'nullable', 'string'],
                'dropoff_location' => ['present', 'nullable', 'string'],
            ])->validate();
            $userId = (int) $row['user_id'];
            if (isset($plans[$userId])) {
                throw new \RuntimeException('Ambiguous transport schedule');
            }
            $plans[$userId] = $row;
        }
        $rows = [];
        foreach ($actuals as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('Invalid transport actuals response');
            }
            Validator::make($row, [
                'user_id' => ['required', 'integer', 'min:1'],
                'date' => ['required', 'in:'.$date],
                'actual_pickup_at' => ['present', 'nullable', 'date'],
                'actual_dropoff_at' => ['present', 'nullable', 'date'],
            ])->validate();
            $userId = (int) $row['user_id'];
            if (isset($rows[$userId]) || !isset($plans[$userId])) {
                throw new \RuntimeException('Transport schedule and actuals do not match');
            }
            foreach (TransportEvidence::DIRECTIONS as $direction) {
                $plan = $plans[$userId];
                $timeKey = $direction.'_time';
                if (array_key_exists($timeKey, $row) && substr((string) $row[$timeKey], 0, 5) !== substr((string) $plan[$timeKey], 0, 5)) {
                    throw new \RuntimeException('Transport schedule changed during import');
                }
                $at = $row['actual_'.$direction.'_at'];
                if ($at !== null && (!is_string($at) || trim($at) === ''
                    || \Carbon\Carbon::parse($at, 'Asia/Tokyo')->setTimezone('Asia/Tokyo')->toDateString() !== $date)) {
                    throw new \RuntimeException('Invalid transport actuals response');
                }
                $rows[$userId][$direction] = [
                    'plan' => $plan[$direction.'_location'] === 'parents' ? 'guardian' : ($plan[$timeKey] === null ? 'none' : 'facility'),
                    'at' => $at,
                ];
            }
        }
        if (count($plans) !== count($rows)) {
            throw new \RuntimeException('Transport schedule and actuals do not match');
        }

        return DB::transaction(function () use ($facility, $facilityId, $date, $rows) {
            $current = Facility::whereKey($facilityId)->lockForUpdate()->firstOrFail();
            if ((string) $current->yoyaku_business_id !== (string) $facility->yoyaku_business_id
                || $current->yoyaku_api_token !== $facility->yoyaku_api_token) {
                throw new \RuntimeException('Facility integration changed during import');
            }
            $this->assertUniqueFacility($current);
            $period = BillingPeriod::where('facility_id', $facilityId)
                ->where('year_month', substr($date, 0, 7))->lockForUpdate()->first();
            if ($period?->isLocked() || $period?->status === 'calculating') {
                throw new BillingPeriodLockedException('Transport actuals cannot modify a locked or calculating billing period');
            }

            $previous = UsageRecord::where('facility_id', $facilityId)->whereDate('date', $date)
                ->where('status', 'attended')->whereNotNull('transport_evidence')->get()
                ->filter(fn ($record) => isset($record->transport_evidence['remote']));
            $children = Child::where('facility_id', $facilityId)->whereNotNull('yoyaku_user_id')
                ->where(fn ($q) => $q->whereIn('yoyaku_user_id', array_keys($rows))->orWhereIn('id', $previous->pluck('child_id')))
                ->lockForUpdate()->get()->groupBy('yoyaku_user_id');
            foreach ($children as $matches) {
                if ($matches->count() !== 1) {
                    throw new \RuntimeException('Ambiguous child integration mapping');
                }
            }
            foreach ($children->keys() as $userId) {
                $rows[$userId] ??= array_fill_keys(TransportEvidence::DIRECTIONS, ['plan' => 'missing', 'at' => null]);
            }

            $imported = 0;
            $skipped = 0;
            return UsageRecordObserver::withoutPush(function () use ($rows, $children, $facilityId, $date, &$imported, &$skipped) {
                foreach ($rows as $userId => $row) {
                    $child = $children->get($userId)?->first();
                    $record = $child ? UsageRecord::where('facility_id', $facilityId)
                        ->where('child_id', $child->id)->whereDate('date', $date)
                        ->lockForUpdate()->first() : null;
                    // Missing, deleted, absent and cancelled attendance stays untouched.
                    if (!$record || $record->status !== 'attended') {
                        $skipped++;
                        continue;
                    }
                    $cancelled = DB::table('yoyaku_booking_states')->where([
                        'facility_id' => $facilityId, 'yoyaku_user_id' => $userId, 'date' => $date,
                    ])->value('cancelled');
                    if ($cancelled) {
                        $skipped++;
                        continue;
                    }
                    if (TransportEvidence::paid($facilityId, $child->id, substr($date, 0, 7))) {
                        $skipped++;
                        continue;
                    }
                    $record->update(TransportEvidence::imported($record, $row));
                    $imported++;
                }
                return compact('imported', 'skipped');
            });
        });
    }

    private function assertUniqueFacility(Facility $facility): void
    {
        if (Facility::where('yoyaku_business_id', $facility->yoyaku_business_id)->count() !== 1) {
            throw new \RuntimeException('Ambiguous facility integration mapping');
        }
    }
}
