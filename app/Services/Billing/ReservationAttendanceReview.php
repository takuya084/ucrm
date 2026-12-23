<?php

namespace App\Services\Billing;

use App\Models\{AuditLog, BillingReservationReason, BillingReservationSnapshot, Child, Facility};
use App\Services\{YoyakuApiService, YoyakuLinkGuard};
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

final class ReservationAttendanceReview
{
    public const ATTENTION = [
        'missing_actual', 'missing_booking', 'time_difference', 'booking_time_unconfirmed',
        'actual_time_unconfirmed', 'ambiguous_actual', 'ambiguous_booking', 'account_unconfirmed',
    ];

    public function __construct(private BillingWorkflow $workflow, private ReservationAttendanceDifference $difference) {}

    public function scope(Facility $facility): ?string
    {
        $business = (int) $facility->yoyaku_business_id;
        $endpoint = rtrim((string) config('services.houkago_plus.base_url'), '/');
        if (!$business || !$endpoint || !trim((string) $facility->yoyaku_api_token)
            || Facility::where('yoyaku_business_id', $business)->count() !== 1) {
            return null;
        }

        return hash('sha256', serialize([$facility->id, $business, $endpoint, $facility->yoyaku_api_token]));
    }

    public function snapshot(Facility $facility, string $month): ?BillingReservationSnapshot
    {
        return BillingReservationSnapshot::where('facility_id', $facility->id)->where('year_month', $month)->first();
    }

    public function refresh(Facility $facility, string $month, YoyakuApiService $api): array
    {
        $scope = $this->scope($facility);
        if (!$scope) {
            throw ValidationException::withMessages(['month' => 'P-YOYAKUとの事業所連携設定を確認してください。']);
        }
        $first = CarbonImmutable::parse($month.'-01', 'Asia/Tokyo');
        $last = min($first->endOfMonth(), CarbonImmutable::today('Asia/Tokyo'));
        $dates = [];
        for ($day = $first; $day <= $last; $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }
        if (!$dates) {
            throw ValidationException::withMessages(['month' => '当日までの利用月を選んでください。']);
        }
        $previous = $this->snapshot($facility, $month);
        $source = $api->getBillingReservationEvidence($dates, (int) $facility->yoyaku_business_id, $facility->id, hash('sha256', (string) $facility->yoyaku_api_token));
        $linked = Child::where('facility_id', $facility->id)->whereNotNull('yoyaku_user_id')->pluck('yoyaku_user_id')
            ->map(fn ($id) => (int) $id)->unique();
        $accounts = $this->accountIds($source['accounts'], 'id') ?? [];
        $verified = $linked->intersect($accounts)->values()->all();
        $days = [];
        foreach ($source['days'] as $date => $rows) {
            $ids = $this->accountIds($rows, 'user_id');
            if ($ids === null) {
                $days[$date] = ['status' => 'failed', 'cause' => in_array($date, $source['offline'] ?? [], true) ? 'connection' : 'fetch'];
                continue;
            }
            $bookings = [];
            foreach ($ids as $index => $id) {
                if ($linked->containsStrict($id)) {
                    $bookings[$id][] = $this->serviceTimes($rows[$index]);
                }
            }
            $days[$date] = ['status' => 'loaded', 'bookings' => $bookings, 'verified_accounts' => $verified];
        }
        $this->saveSnapshot($facility, $month, $scope, $previous, $days);
        return array_count_values(array_column($days, 'status'));
    }

    private function serviceTimes(array $booking): array
    {
        $start = $booking['service_start_time'] ?? null;
        $end = $booking['service_end_time'] ?? null;
        $from = ReservationAttendanceDifference::minute($start);
        $to = ReservationAttendanceDifference::minute($end);
        if ($from === null || $to === null || $to <= $from) {
            return ['start' => null, 'end' => null];
        }

        return ['start' => substr($start, 0, 5), 'end' => substr($end, 0, 5)];
    }

    private function accountIds(?array $rows, string $key): ?array
    {
        if ($rows === null) return null;
        $ids = [];
        foreach ($rows as $row) {
            $value = is_array($row) ? ($row[$key] ?? null) : null;
            $id = is_int($value) || (is_string($value) && ctype_digit($value))
                ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($id === false) return null;
            $ids[] = $id;
        }
        return $ids;
    }

    /** Replace the checked days after the remote fetch. A slower request cannot overwrite a newer one. */
    public function saveSnapshot(Facility $facility, string $month, string $scope, ?BillingReservationSnapshot $previous, array $days): void
    {
        DB::transaction(function () use ($facility, $month, $scope, $previous, $days) {
            $locked = YoyakuLinkGuard::lockFacility($facility->id);
            YoyakuLinkGuard::assertConfiguration($locked, $facility);
            $snapshot = $this->snapshot($locked, $month);
            if ($this->scope($locked) !== $scope || $snapshot?->getRawOriginal('evidence') !== $previous?->getRawOriginal('evidence')) {
                throw ValidationException::withMessages(['month' => '連携設定または取得結果が更新されました。最新の画面で再取得してください。']);
            }
            $snapshot ??= new BillingReservationSnapshot(['facility_id' => $locked->id, 'year_month' => $month]);
            $saved = $snapshot->evidence ?? [];
            $existingDays = ($saved['scope'] ?? null) === $scope ? $saved['days'] : [];
            $snapshot->fill(['evidence' => ['scope' => $scope, 'days' => array_replace($existingDays, $days)]])->save();
            AuditLog::record('billing.reservation_snapshot_loaded', $snapshot, null, ['month' => $month, 'days' => count($days)], facilityId: $locked->id);
        }, 3);
    }

    public function forMonth(Facility $facility, string $month, ?array $overview = null, ?int $focus = null, bool $includeCurrentReasons = false): array
    {
        $scope = $this->scope($facility);
        if (($overview !== null && $scope === null) || !Schema::hasTable('billing_reservation_snapshots')) {
            return ['configured' => false, 'coverage' => [], 'checked_at' => null, 'rows' => []];
        }
        $snapshot = $scope ? $this->snapshot($facility, $month) : null;
        $evidence = $snapshot?->evidence ?? [];
        $days = ($evidence['scope'] ?? null) === $scope ? $evidence['days'] ?? [] : [];
        $overview ??= $this->workflow->overview($facility->id, $month, false);
        $today = now('Asia/Tokyo')->toDateString();
        $actual = collect($overview['actual_children'])->flatMap(fn ($row) => $row['snapshot'][0])
            ->filter(fn ($row) => $row['date'] <= $today)
            ->groupBy('child_id');
        $children = Child::where('facility_id', $facility->id)
            ->where(fn ($query) => $query->whereIn('id', $actual->keys())->orWhereNotNull('yoyaku_user_id'))
            ->get(['id', 'name', 'name_kana', 'yoyaku_user_id']);
        $linked = $children->whereNotNull('yoyaku_user_id')->countBy('yoyaku_user_id');
        $reasons = $this->reasons($facility->id, $month, $focus, $includeCurrentReasons);
        $rows = $children->flatMap(function (Child $child) use ($scope, $linked, $days, $actual, $reasons, $focus) {
            $account = $child->yoyaku_user_id;
            $unique = $account && $linked->get($account) === 1;
            $records = $actual->get($child->id, collect())->groupBy('date');
            $dates = $records->keys()->merge(array_keys(array_filter($days, fn ($day) => $unique && isset($day['bookings'][$account]))))->unique()->sort();

            return $dates->map(function (string $date) use ($scope, $child, $account, $unique, $days, $records, $reasons, $focus) {
                $day = $days[$date] ?? null;
                $matches = $day['bookings'][$account] ?? [];
                $entries = $records->get($date, collect());
                $record = $entries->count() === 1 ? $entries->first() : null;
                $state = match (true) {
                    $scope === null => 'unavailable',
                    !$account => 'unlinked',
                    !$unique || count($matches) > 1 => 'ambiguous_booking',
                    $day === null => 'not_checked',
                    ($day['status'] ?? null) !== 'loaded' => 'unavailable',
                    count($matches) === 1 => 'reserved',
                    !in_array($account, $day['verified_accounts'] ?? [], true) => 'account_unconfirmed',
                    default => 'no_booking',
                };
                $result = $this->difference->assess($state, $state === 'reserved' ? $matches[0] : null, $record);
                if ($entries->count() > 1) {
                    $result['status'] = 'ambiguous_actual';
                    $result['billing_review'] = $entries->contains('billing_target', true);
                }
                $basis = hash('sha256', serialize([$scope, $account, $state, $matches, $record ? array_intersect_key($record, array_flip([
                    'id', 'status', 'check_in_time', 'check_out_time', 'billing_target', 'billing_context', 'service_type',
                ])) : null]));
                $history = $reasons->get($child->id.'|'.$date, collect());
                $reason = $history->first();
                $current = $reason && hash_equals($basis, $reason->basis_hash);

                return $result + [
                    'date' => $date, 'child_id' => $child->id, 'name' => $child->name, 'name_kana' => $child->name_kana,
                    'reason' => $current ? $reason->evidence['reason'] : null,
                    'reason_stale' => $reason !== null && !$current, 'revision' => $reason?->id ?? 0,
                    'basis' => $basis, 'history' => $focus === $child->id ? $history->map(fn ($entry) => [
                        'id' => $entry->id, 'actor' => $entry->actor?->name, 'at' => $entry->created_at->timezone('Asia/Tokyo')->format('Y/m/d H:i'),
                    ] + $entry->evidence)->values()->all() : [],
                ];
            });
        })->filter(fn ($row) => $row['status'] !== 'no_usage')->sortBy(['date', 'name_kana', 'child_id'])->values()->all();
        $coverage = array_map(fn ($day) => $day['status'], $days);

        $offline = array_keys(array_filter($days, fn ($day) => ($day['cause'] ?? null)==='connection'));
        return ['configured' => $scope !== null, 'offline' => $offline, 'coverage' => $coverage, 'checked_at' => $days ? $snapshot->updated_at?->timezone('Asia/Tokyo')->format('Y/m/d H:i') : null, 'rows' => $rows];
    }

    public function recordReason(Facility $facility, string $month, array $input, int $actor): void
    {
        DB::transaction(function () use ($facility, $month, $input, $actor) {
            $locked = YoyakuLinkGuard::lockFacility($facility->id);
            Child::where('facility_id', $facility->id)->findOrFail($input['child_id']);
            $row = collect($this->forMonth($locked, $month, focus: (int) $input['child_id'])['rows'])
                ->where('child_id', (int) $input['child_id'])->firstWhere('date', $input['date']);
            if (!$row || $row['status'] !== 'time_difference' || !hash_equals($row['basis'], $input['basis']) || $row['revision'] !== (int) $input['revision']) {
                throw ValidationException::withMessages(['reason' => '予約・実績・理由の記録が変更されました。最新の内容を確認してください。']);
            }
            $entry = BillingReservationReason::create([
                'facility_id' => $facility->id, 'child_id' => $row['child_id'], 'service_date' => $row['date'],
                'basis_hash' => $row['basis'], 'actor_id' => $actor,
                'evidence' => ['reason' => $input['reason']] + array_intersect_key($row, array_flip([
                    'booked_start', 'booked_end', 'actual_start', 'actual_end', 'start_offset', 'end_offset',
                ])),
            ]);
            AuditLog::record('billing.reservation_difference_recorded', $entry, null, ['child_id' => $row['child_id'], 'service_date' => $row['date']]);
        }, 3);
    }

    private function reasons(int $facility, string $month, ?int $focus, bool $includeCurrentReasons): Collection
    {
        if ($focus === null && !$includeCurrentReasons) {
            return collect();
        }
        $last = CarbonImmutable::parse($month.'-01')->endOfMonth()->toDateString();
        $query = BillingReservationReason::where('facility_id', $facility)
            ->whereBetween('service_date', [$month.'-01', $last]);
        if ($focus !== null) {
            $query->where('child_id', $focus)->with('actor:id,name');
        } else {
            $latest = (clone $query)->selectRaw('MAX(id)')->groupBy('child_id', 'service_date');
            $query->whereIn('id', $latest);
        }

        return $query->latest('id')->get()->groupBy(fn ($entry) => $entry->child_id.'|'.$entry->service_date);
    }
}
