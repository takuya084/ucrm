<?php

namespace App\Services\Billing;

use App\Models\{AuditLog, BillingDetail, BillingPeriod, BillingPreflightRecord, Child, Facility, GuardianInvoice};
use App\Services\ChildServiceType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Projects the existing billing checks. Finalization still runs the shared billing guard. */
final class BillingPreflight
{
    private const LEVELS = ['clear' => 0, 'review' => 1, 'unknown' => 2, 'blocked' => 3];

    public function __construct(private BillingWorkflow $workflow) {}

    public function assess(Facility $facility, string $month, ?array $selected = null, ?BillingPeriod $period = null): Collection
    {
        $facilityId = $facility->id;
        $focus = count($selected ?? []) === 1 ? (int) reset($selected) : null;
        $overview = $this->workflow->overview($facilityId, $month, false);
        $period ??= BillingPeriod::where('facility_id', $facilityId)->where('year_month', $month)->first();
        $actual = collect($overview['actual_children'])->keyBy('child_id');
        $roles = collect($overview['roles'])->keyBy('child_id');
        $tasks = collect(array_slice($overview['steps'], 1, 2))->flatMap(fn ($step) => $step['tasks'])->groupBy('child_id');
        $details = $period?->billingDetails()->with('billingPeriod')->get()->keyBy('child_id') ?? collect();
        $invoices = GuardianInvoice::where('facility_id', $facilityId)->where('year_month', $month)->get()->keyBy('child_id');
        $cases = BillingClaimScope::cases($facilityId, $month);
        $guardian = app(PerformanceGuardianConfirmation::class)->forMonth($facilityId, $month, $focus)->groupBy('child_id');
        $transport = app(TransportBillingReconciliation::class)->forMonth($facility, $month, $period, $focus)->groupBy('child_id');
        $extension = app(ExtensionSupportReview::class)->forMonth($facility, $month, $focus, $period)->groupBy('child_id');
        $partners = app(InterofficeBillingReview::class)->forMonth($facilityId, $month, $overview, $focus);
        $reservation = app(ReservationAttendanceReview::class)->forMonth($facility, $month, $overview, $focus, includeCurrentReasons: true);
        $bookings = collect($reservation['rows'])->groupBy('child_id');
        $childIds = $actual->keys()->merge($bookings->keys())->merge($guardian->keys())->merge($partners->keys())
            ->merge($transport->keys())->merge($extension->keys())->unique();
        $children = Child::where('facility_id', $facilityId)->whereIn('id', $selected ?? $childIds)
            ->with('recipientCertificates')->get()->sortBy(fn (Child $child) => [$child->name_kana ?: $child->name, $child->id]);

        $reductions = [];
        return $children->mapWithKeys(function (Child $child) use (
            $actual, $roles, $tasks, $details, $invoices, $cases, $guardian, $transport, $extension, $partners,
            $reservation, $bookings, $period, $facilityId, $month, &$reductions
        ) {
            $id = $child->id;
            $detail = $details->get($id);
            $case = $cases->get($id);
            $past = in_array($detail?->status, ['confirmed', 'submitted', 'corrected'], true) || $case?->finalized_at !== null
                || BillingBoardPresentation::hasPayment($invoices->get($id));
            $visits = collect($actual->get($id)['snapshot'][0] ?? []);
            $days = $visits->pluck('date')->merge($bookings->get($id, collect())->pluck('date'))
                ->merge($guardian->get($id, collect())->pluck('date'))->filter()->unique()->sort()->values();
            $checks = [];
            $reductionKeys = [];
            $type = $detail?->service_type;
            $monthlySnapshot = null;
            $designationSnapshot = null;
            if (!$past) {
                $childTasks = $tasks->get($id, collect());
                array_push($checks,
                    ...$this->cap($childTasks),
                    ...$this->guardian($guardian->get($id, collect())),
                    ...$this->transport($transport->get($id, collect())),
                    ...$this->professional($facilityId, $month, $id, $detail),
                    ...$this->partners($partners->get($id, [])),
                    ...$this->reservations($bookings->get($id, collect()), $reservation['configured'], $visits),
                    ...$this->extension($extension->get($id, collect()))
                );

                $billable = $visits->where('billing_target', true)->where('status', 'attended');
                if ($detail || $billable->isNotEmpty()) {
                    $type ??= ChildServiceType::fromCertificates($child->recipientCertificates, $billable->min('date'))['type'];
                    $service = app(BillingReductionReview::class);
                    $review = $type ? ($reductions[$type] ??= $service->forMonth($facilityId, $month, $type)) : null;
                    $designation = null;
                    if ($detail && ($review['new_designation'] ?? null) && in_array($id, $review['coveredChildren'], true)) {
                        $designation = app(BillingNewDesignationRate::class)->assess($detail, $review['new_designation']);
                        if ($designation['state'] !== 'outside') {
                            $designationSnapshot = $this->designationSnapshot($designation, $review['new_designation']);
                        }
                    }
                    $monthly = $detail && $review ? app(BillingMonthlyReduction::class)->assess($detail, $review, $designation) : null;
                    array_push($checks, ...$this->reduction($id, $month, $type, $review, $detail, $monthly, $reductionKeys));
                    if ($monthly && $monthly['state'] !== 'none') {
                        $monthlySnapshot = [
                            'state' => $monthly['state'],
                            'basis' => $monthly['basis'] ?? null,
                            'resolution_id' => $monthly['state'] === 'manual' ? $monthly['revision'] : null,
                            'zero_line_actions' => $monthly['zero_line_actions'] ?? [],
                            'units' => array_map(fn ($row) => $row['units'], $monthly['rows']),
                        ];
                    }
                }
            }
            $days = $days->merge(array_column($checks, 'date'))->filter()->unique()->sort()->values()->all();
            $inputs = [
                $id, $month, $actual->get($id)['hash'] ?? null, $roles->get($id)['token'] ?? null,
                $tasks->get($id, collect())->map(fn ($task) => [$task['token'], $task['done']])->all(),
                $bookings->get($id, collect())->pluck('basis')->all(), $case?->revision, $past, $checks, $days,
            ];
            if ($monthlySnapshot !== null) {
                $inputs[] = $monthlySnapshot;
            }

            if ($designationSnapshot !== null) {
                $inputs[] = $designationSnapshot;
            }

            return [$id => ['id' => $id, 'name' => $child->name, 'past' => $past, 'basis' => $this->workflow->hash($inputs),
                'reductionKeys' => $reductionKeys, 'service_type' => $type, 'days' => $days, 'checks' => $checks, 'monthly_reduction' => $monthlySnapshot,
                'new_designation' => $designationSnapshot]];
        });
    }

    public function recordReview(int $facility, string $month, int $child, string $basis, int $actor): void
    {
        DB::transaction(function () use ($facility, $month, $child, $basis, $actor) {
            $office = Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
            $row = $this->assess($office, $month, [$child])->get($child);
            abort_unless($row && ($row['days'] || $row['checks']), 404);
            abort_if($row['past'], 423);
            if (!hash_equals($row['basis'], $basis)) {
                throw ValidationException::withMessages(['preflight' => BillingGuide::text('preflight.stale')]);
            }
            $this->save($facility, $month, $row, 'review', $actor);
        }, 3);
    }

    /** Called inside the confirmation transaction, after the shared guard has accepted current data. */
    public function recordFinalization(BillingPeriod $scope, int $actor): array
    {
        $selected = $scope->billingDetails()->whereNotIn('status', ['confirmed', 'submitted', 'corrected'])->pluck('child_id')->all();
        if (!$selected) {
            return [];
        }
        $assessed = $this->assess($scope->facility, $scope->year_month, $selected, $scope);
        foreach ($assessed as $row) {
            if (!$row['past']) {
                $this->save($scope->facility_id, $scope->year_month, $row, 'finalize', $actor);
            }
        }
        return $assessed->all();
    }

    public function history(int $facility, string $month, int $child): array
    {
        return BillingPreflightRecord::where(['facility_id' => $facility, 'year_month' => $month, 'child_id' => $child])
            ->with('actor:id,name')->latest('id')->limit(20)->get()->map(fn ($entry) => [
                'id' => $entry->id, 'kind' => $entry->kind, 'actor' => $entry->actor?->name,
                'at' => $entry->created_at->timezone('Asia/Tokyo')->format('Y/m/d H:i'),
                'basis' => $entry->basis_hash, 'result' => $entry->result,
            ])->all();
    }

    public static function level(array $checks): string
    {
        $level = 'clear';
        foreach ($checks as $check) {
            if (self::LEVELS[$check['level']] > self::LEVELS[$level]) {
                $level = $check['level'];
            }
        }
        return $level;
    }

    private function save(int $facility, string $month, array $row, string $kind, int $actor): void
    {
        $entry = BillingPreflightRecord::create([
            'facility_id' => $facility, 'child_id' => $row['id'], 'year_month' => $month, 'actor_id' => $actor,
            'kind' => $kind, 'basis_hash' => $row['basis'], 'result' => [
                'days' => $row['days'], 'checks' => $row['checks'], 'level' => self::level($row['checks']),
                'monthly_reduction' => $row['monthly_reduction'],
                'new_designation' => $row['new_designation'],
            ],
        ]);
        AuditLog::record('billing.preflight_'.$kind, $entry, null, ['child_id' => $row['id'], 'year_month' => $month], $facility);
    }

    private function designationSnapshot(array $decision, array $office): array
    {
        $child = in_array($decision['state'], ['applies', 'excluded'], true) ? ($decision['fact'] ?? null) : null;

        return [
            'state' => $decision['state'],
            'office_revision' => $office['revision'],
            'child_revision' => $decision['revision'] ?? null,
            'configured_date' => $office['configured_date'],
            'office_month' => $office['effective_month'],
            'office' => $office['fact'],
            'child' => $child === null ? null : array_diff_key($child, ['basis' => true]),
        ];
    }

    private function finding(string $area, string $level, string $code, ?string $date = null, array $values = [], ?string $reason = null): array
    {
        return ['area' => $area, 'level' => $level, 'code' => $code, 'date' => strlen($date ?? '') === 10 ? $date : null,
            'values' => $values, 'reason' => $reason];
    }

    private function cap(Collection $tasks): array
    {
        return $tasks->reject(fn ($task) => $task['done'])->map(function ($task) {
            $code = $task['allocation_issue'] ?? 'cap_task';
            $level = match (true) {
                !config('billing_workflow.required', true) => 'review',
                in_array($code, ['cap_priority_tie', 'cap_external_amounts_unrecorded', 'cap_service_priority_unknown'], true),
                $task['action'] === 'setup' => 'unknown',
                default => 'blocked',
            };
            return $this->finding('cap', $level, $code, values: ['task' => $task['label'], 'partner' => $task['party_name'] ?? null],
                reason: $task['reason'] ?? null);
        })->values()->all();
    }

    private function guardian(Collection $days): array
    {
        return $days->filter(fn ($row) => $row['billing_target'] && ($row['blocks'] || $row['status'] === 'unconfirmed'))
            ->map(fn ($row) => $this->finding('guardian', $row['blocks'] ? 'blocked' : 'review',
                $row['blocks'] ? 'guardian_performance_disputed' : 'guardian_pending', $row['date']))->values()->all();
    }

    private function transport(Collection $legs): array
    {
        return $legs->flatMap(fn ($row) => array_map(fn ($code) => $this->finding('transport',
            match ($code) {
                'unconfirmed' => 'unknown',
                'unsupported_claim', 'multiple_claims', 'unmatched_usage', 'transport_aggregate_mismatch' => 'blocked',
                default => 'review',
            }, $code, $row['date'], ['direction' => BillingGuide::text('preflight.directions.'.$row['direction'])]), $row['alerts']))->all();
    }

    private function professional(int $facility, string $month, int $child, ?BillingDetail $detail): array
    {
        $service = app(ProfessionalSupportBilling::class);
        $review = $service->assessMonth($facility, $month, $child);
        $checks = [];
        foreach ($review['issues'] as $date => $code) {
            $checks[] = $this->finding('professional', in_array($code, ['rules', 'service', 'planned_days', 'different_limits', 'code'], true) ? 'unknown' : 'review', $code, $date);
        }
        foreach ($detail ? $service->differences($detail, $review['charges']) : [] as $date => $code) {
            $checks[] = $this->finding('professional', 'blocked', $code, $date);
        }
        return $checks;
    }

    private function reduction(int $child, string $month, ?string $type, ?array $review, ?BillingDetail $detail, ?array $monthly, array &$keys): array
    {
        if (!$type) {
            return [$this->finding('reduction', 'unknown', 'reduction_service_unknown')];
        }
        $service = app(BillingReductionReview::class);
        $decision = $detail ? $service->decision($detail, $review, $monthly) : null;
        $checks = [];
        if (!($decision['valid'] ?? false)) {
            foreach ($service->unknowns($review, $child) as $key => $reason) {
                // Presentation only. Keep review hashes and archived findings unchanged.
                $keys[$reason] = $key;
                $checks[] = $this->finding('reduction', 'unknown', 'reduction_review_required', values: ['date' => $month], reason: $reason);
            }
        }
        foreach ($decision['missing'] ?? [] as $date => $finding) {
            $checks[] = $this->finding('reduction', 'blocked', match ($finding['state']) {
                'monthly_review' => 'reduction_monthly_confirmation_required',
                'designation' => 'reduction_new_designation_unverified',
                'recalculate' => isset($finding['monthly_lines']) ? 'reduction_monthly_recalculate' : 'reduction_claim_unmatched',
                default => 'reduction_claim_unmatched',
            }, $date, ['date' => $date]);
        }
        return $checks;
    }

    private function partners(array $source): array
    {
        $checks = [];
        foreach ($source['usage'] ?? [] as $provider) {
            if ($provider['status'] !== 'complete') {
                $checks[] = $this->finding('interoffice', 'unknown', 'provider_incomplete', values: ['partner' => $provider['name']]);
            }
        }
        foreach ($source['same_day'] ?? [] as $day) {
            if ($day['status'] !== 'exception') {
                $checks[] = $this->finding('interoffice', in_array($day['status'], ['time_unknown', 'type_unknown'], true) ? 'unknown' : 'review',
                    $day['status'], $day['date']);
            }
        }
        foreach ($source['unknown_types'] ?? [] as $visit) {
            $checks[] = $this->finding('interoffice', 'unknown', 'type_unknown', $visit['date']);
        }
        foreach ($source['quotas'] ?? [] as $quota) {
            if ($quota['status'] !== 'within_limit') {
                $checks[] = $this->finding('interoffice', $quota['status'] === 'exceeded' ? 'review' : 'unknown', $quota['status'],
                    values: ['days' => $quota['days'], 'limit' => $quota['limit']]);
            }
        }
        foreach ($source['documents'] ?? [] as $document) {
            if (in_array($document['status'], ['missing', 'stale'], true)) {
                $code = match (true) {
                    $document['days'] < 0 => 'document_overdue',
                    $document['alert'] => 'document_due_soon',
                    default => 'document_pending',
                };
                $checks[] = $this->finding('interoffice', 'review', $code, values: [
                    'document' => $document['document'], 'partner' => $document['provider'], 'due' => $document['deadline'],
                ], reason: $document['reason']);
            }
        }
        foreach ($source['corrections'] ?? [] as $correction) {
            foreach ($correction['providers'] as $provider) {
                if (!in_array($provider['status'], ['completed', 'unaffected'], true)) {
                    $checks[] = $this->finding('interoffice', 'review', 'correction_contact', values: ['partner' => $provider['name']]);
                }
            }
        }
        return $checks;
    }

    private function reservations(Collection $rows, bool $configured, Collection $visits): array
    {
        if (!$configured && $rows->isEmpty() && $visits->isNotEmpty()) {
            return [$this->finding('reservation', 'unknown', 'unavailable')];
        }
        return $rows->reject(fn ($row) => $row['status'] === 'matches' || ($row['status'] === 'time_difference' && $row['reason'] && !$row['billing_review']))
            ->map(function (array $row) {
                $status = $row['status'];
                if ($status === 'time_difference' && $row['billing_review']) {
                    return $this->finding('reservation', 'review', 'billing_time_difference', $row['date'], [
                        'start' => sprintf('%+d', $row['start_offset']),
                        'end' => sprintf('%+d', $row['end_offset']),
                    ], $row['reason']);
                }
                return $this->finding('reservation', in_array($status, ['booked_absent', 'missing_actual', 'missing_booking', 'time_difference', 'ambiguous_actual'], true)
                    ? 'review' : 'unknown', $status, $row['date']);
            })->values()->all();
    }

    private function extension(Collection $rows): array
    {
        return $rows->flatMap(fn ($row) => array_map(fn ($code) => $this->finding('extension',
            match ($code) {
                'extension_charge_not_selected', 'extension_record_review' => 'review',
                'extension_model_unsupported', 'extension_side_unplanned', 'school_day_time_unknown', 'extension_staffing_actual_missing',
                'extension_plan_missing', 'extension_actual_missing', 'billing_time_unconfirmed', 'certificate_service_type' => 'unknown',
                default => 'blocked',
            }, $code, $row['date'], $row['date'] ? ['date' => $row['date']] : []), $row['issues']))->all();
    }
}
