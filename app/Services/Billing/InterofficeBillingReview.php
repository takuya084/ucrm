<?php

namespace App\Services\Billing;

use App\Models\{AuditLog, BillingInterofficeEvidence, Child, ClaimReturn, CopaymentCapDetail, ErrorClaim, ExternalFacility};
use App\Services\{ChildServiceType, RecipientCertificateSelection};
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

final class InterofficeBillingReview
{
    public const SERVICES = [
        'jidou' => '児童発達支援', 'houday' => '放課後等デイサービス',
        'home_visit' => '居宅訪問型児童発達支援', 'visit_support' => '保育所等訪問支援', 'unknown' => '確認中',
    ];

    public const CONTACT_STATES = [
        'affected' => '影響あり・未連絡', 'contacted' => '連絡済み', 'awaiting' => '回答待ち',
        'completed' => '対応完了', 'unaffected' => '影響なし',
    ];

    private const DOCUMENTS = [
        'list_received' => '利用者負担額一覧表の受領', 'list_sent' => '利用者負担額一覧表の送付',
        'result_other' => '利用者負担上限額管理結果票の受領', 'result_sent' => '利用者負担上限額管理結果票の送付',
    ];

    public function __construct(private BillingWorkflow $workflow) {}

    public function forMonth(int $facility, string $month, ?array $overview = null, ?int $focus = null): Collection
    {
        if (!Schema::hasTable('billing_interoffice_evidence')) {
            return collect();
        }

        $overview ??= $this->workflow->overview($facility, $month, false);
        $documents = $this->documents($overview);
        $cases = $this->cases($facility, $month)->groupBy('child_id');
        $evidence = $this->evidence($facility, $month);
        $latestIds = (clone $evidence)->selectRaw('MAX(id)')->groupBy('child_id', 'external_facility_id', 'kind', 'case_id');
        $latest = $evidence->whereIn('id', $latestIds)->get()->groupBy('child_id');
        $actual = collect($overview['actual_children'])->keyBy('child_id');
        $ids = $actual->keys()->merge($cases->keys())->merge($latest->keys())->unique();
        $children = Child::where('facility_id', $facility)->where(fn ($query) => $query->whereIn('id', $ids)
            ->orWhereHas('recipientCertificates.externalFacilities', fn ($offices) => $offices->where('external_facilities.facility_id', $facility)))
            ->with('recipientCertificates.externalFacilities')->get()->sortBy(fn (Child $child) => [$child->name_kana ?: $child->name, $child->id]);
        $from = $month.'-01';
        $through = CarbonImmutable::parse($from, 'Asia/Tokyo')->endOfMonth()->toDateString();
        $today = now('Asia/Tokyo')->toDateString();
        $offices = ExternalFacility::where('facility_id', $facility)->get(['id', 'name', 'facility_number'])->keyBy('id');
        $capProviders = $cases->isEmpty() ? collect() : CopaymentCapDetail::query()
            ->join('copayment_cap_managements as cap', 'cap.id', '=', 'copayment_cap_details.copayment_cap_management_id')
            ->where('cap.managing_facility_id', $facility)->where('cap.year_month', $month)->whereIn('cap.child_id', $cases->keys())
            ->where('billable_facility_type', ExternalFacility::class)->get(['cap.child_id', 'billable_facility_id'])->groupBy('child_id');
        $history = $focus ? $this->evidence($facility, $month)->where('child_id', $focus)
            ->with('actor:id,name')->latest('id')->get()->groupBy(fn ($entry) => $this->evidenceKey($entry->kind, $entry->case_id, $entry->external_facility_id)) : collect();

        return $children->mapWithKeys(function (Child $child) use ($from, $through, $offices, $documents, $cases, $latest, $actual, $today, $capProviders, $focus, $history) {
            $id = $child->id;
            $records = $latest->get($id, collect());
            $certificates = $this->certificates($child, $from, $through);
            $linked = $certificates->flatMap(fn ($certificate) => $certificate->externalFacilities->pluck('id'))->unique();
            $usage = $this->usage($linked, $offices, $records->where('kind', 'usage')->keyBy('external_facility_id'), $id === $focus ? $history : collect());
            $visits = collect($actual->get($id)['snapshot'][0] ?? [])->where('status', 'attended')->where('date', '<=', $today)
                ->map(fn (array $record) => $this->ownVisit($record, $certificates))
                ->concat(collect($usage)->flatMap(fn ($provider) => array_map(fn ($visit) => $visit + ['provider_id' => $provider['id'], 'provider' => $provider['name']], $provider['visits'])));
            $sameDay = $this->sameDay($visits);
            $quotas = $usage ? $this->quotas($certificates, $visits, $usage) : [];
            $unknownTypes = $usage ? $visits->where('type', 'unknown')->values()->all() : [];
            $childDocuments = $documents->get($id, collect())->values()->all();
            $contactProviders = $linked->merge($certificates->pluck('cap_managing_external_facility_id'))
                ->merge($capProviders->get($id, collect())->pluck('billable_facility_id'))
                ->merge(array_column($usage, 'id'))->merge(array_column($childDocuments, 'provider_id'))->filter();
            $corrections = $cases->get($id, collect())->map(fn ($case) => $this->correction($case, $contactProviders, $records, $offices, $id === $focus ? $history : collect()))->all();
            $usageAlerts = count(array_filter($usage, fn ($provider) => $provider['status'] !== 'complete'));
            $sameDayAlerts = count(array_filter($sameDay, fn ($finding) => $finding['status'] !== 'exception'));
            $quotaAlerts = count(array_filter($quotas, fn ($finding) => in_array($finding['status'], ['exceeded', 'certificate_unknown'], true)));
            $documentAlerts = count(array_filter($childDocuments, fn ($document) => $document['alert']));
            $contactAlerts = collect($corrections)->sum(fn ($case) => count(array_filter($case['providers'], fn ($provider) => !in_array($provider['status'], ['completed', 'unaffected'], true))));
            return [$id => [
                'id' => $id, 'name' => $child->name, 'count' => $usageAlerts + $sameDayAlerts + $quotaAlerts + count($unknownTypes) + $documentAlerts + $contactAlerts,
                'usage' => $usage, 'same_day' => $sameDay, 'quotas' => $quotas, 'unknown_types' => $unknownTypes,
                'documents' => $childDocuments, 'corrections' => $corrections,
            ]];
        })->filter(fn ($child) => $child['usage'] || $child['documents'] || $child['corrections']);
    }

    public function record(int $facility, string $month, int $childId, int $actor, string $kind, array $input): void
    {
        DB::transaction(function () use ($facility, $month, $childId, $actor, $kind, $input) {
            Child::where('facility_id', $facility)->lockForUpdate()->findOrFail($childId);
            $row = $this->forMonth($facility, $month)->get($childId);
            $caseId = $input['case_id'] ?? 0;
            $providers = $row['usage'] ?? [];
            if ($kind !== 'usage') {
                $case = collect($row['corrections'] ?? [])->first(fn ($case) => $case['id'] === (int) $caseId && $case['kind'] === $kind);
                $providers = $case['providers'] ?? [];
            }
            $provider = collect($providers)->firstWhere('id', $input['provider_id']);
            abort_unless($provider && $provider['registered'], 404);
            if ($provider['revision'] !== (int) $input['revision']) {
                throw ValidationException::withMessages(['revision' => '別の担当者が更新しました。保存済みの記録を確認してから入力し直してください。']);
            }

            $evidence = array_intersect_key($input, array_flip(['status', 'reference', 'visits', 'contact_date'])) + [
                'provider_name' => $provider['name'], 'provider_number' => $provider['facility_number'],
            ];
            if ($kind === 'usage') {
                $evidence['visits'] = collect($input['visits'] ?? [])->map(fn ($visit) => $visit + ['start' => null, 'end' => null])
                    ->sortBy(['date', 'type'])->values()->all();
            }
            $entry = BillingInterofficeEvidence::create([
                'facility_id' => $facility, 'child_id' => $childId, 'external_facility_id' => $provider['id'],
                'year_month' => $month, 'kind' => $kind, 'case_id' => $caseId, 'actor_id' => $actor, 'evidence' => $evidence,
            ]);
            AuditLog::record('billing.interoffice_'.$kind.'_recorded', $entry, null, [
                'child_id' => $childId, 'external_facility_id' => $provider['id'], 'year_month' => $month, 'case_id' => $caseId,
            ]);
        }, 3);
    }

    private function evidence(int $facility, string $month): \Illuminate\Database\Eloquent\Builder
    {
        return BillingInterofficeEvidence::where('facility_id', $facility)->where('year_month', $month);
    }

    private function evidenceKey(string $kind, int $caseId, int $providerId): string
    {
        return "$kind:$caseId:$providerId";
    }

    private function certificates(Child $child, string $from, string $through): Collection
    {
        return $child->recipientCertificates->filter(fn ($certificate) => RecipientCertificateSelection::eligible($certificate)
            && (!$certificate->valid_from || $certificate->valid_from->toDateString() <= $through)
            && (!$certificate->valid_to || $certificate->valid_to->toDateString() >= $from));
    }

    private function usage(Collection $ids, Collection $offices, Collection $entries, Collection $history): array
    {
        return $this->providers($ids, $offices, $entries)->map(function (array $office) use ($entries, $history) {
            $entry = $entries->get($office['id']);
            return $office + [
                'revision' => $entry?->id ?? 0, 'status' => $entry?->evidence['status'] ?? 'unknown',
                'reference' => $entry?->evidence['reference'] ?? '', 'visits' => $entry?->evidence['visits'] ?? [],
                'history' => $this->history($history, 'usage', 0, $office['id']),
            ];
        })->values()->all();
    }

    private function providers(Collection $ids, Collection $offices, Collection $entries): Collection
    {
        return $ids->merge($entries->keys())->filter()->unique()->map(function ($id) use ($offices, $entries) {
            $office = $offices->get($id);
            if ($office) {
                return $office->only(['id', 'name', 'facility_number']) + ['registered' => true];
            }
            $snapshot = $entries->get($id)?->evidence;
            return $snapshot ? ['id' => (int) $id, 'name' => $snapshot['provider_name'], 'facility_number' => $snapshot['provider_number'], 'registered' => false] : null;
        })->filter();
    }

    private function time(?string $value): ?string
    {
        return $value !== null && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $value) ? str_pad($value, 8, ':00') : null;
    }

    private function ownVisit(array $record, Collection $certificates): array
    {
        $date = $record['date'];
        // Older actuals do not carry the service type. Use the same unique certificate as billing.
        $type = $record['service_type'] ?? ChildServiceType::fromCertificates($certificates, $date)['type'];
        return [
            'date' => $date, 'type' => isset(self::SERVICES[$type]) ? $type : 'unknown',
            'start' => $this->time($record['check_in_time']), 'end' => $this->time($record['check_out_time']),
            'provider_id' => 0, 'provider' => '自事業所',
        ];
    }

    private function sameDay(Collection $visits): array
    {
        $findings = [];
        foreach ($visits->groupBy('date')->sortKeys() as $date => $group) {
            $rows = $group->values();
            foreach ($rows as $index => $left) {
                foreach ($rows->slice($index + 1) as $right) {
                    if ($left['provider_id'] === $right['provider_id']) {
                        continue;
                    }
                    $types = [$left['type'], $right['type']];
                    $status = 'same_day';
                    if (in_array('unknown', $types, true)) {
                        $status = 'type_unknown';
                    } elseif (in_array('visit_support', $types, true) && array_intersect(['jidou', 'houday'], $types)) {
                        $leftStart = $this->time($left['start']);
                        $leftEnd = $this->time($left['end']);
                        $rightStart = $this->time($right['start']);
                        $rightEnd = $this->time($right['end']);
                        if (!$leftStart || !$rightStart || $leftEnd <= $leftStart || $rightEnd <= $rightStart) {
                            $status = 'time_unknown';
                        } else {
                            $status = ($leftEnd <= $rightStart || $rightEnd <= $leftStart) ? 'exception' : 'time_overlap';
                        }
                    }
                    $findings[] = compact('date', 'left', 'right', 'status');
                }
            }
        }
        return $findings;
    }

    private function quotas(Collection $certificates, Collection $visits, array $providers): array
    {
        $complete = !collect($providers)->contains(fn ($provider) => $provider['status'] !== 'complete') && !$visits->contains('type', 'unknown');
        return $visits->where('type', '!=', 'unknown')->groupBy('type')->map(function ($rows, $type) use ($certificates, $complete) {
            $dates = $rows->pluck('date')->unique()->sort()->values();
            $typed = $certificates->where('service_type', $type);
            $limits = $typed->pluck('monthly_limit')->unique();
            $limit = $limits->count() === 1 && $limits->first() !== null
                && $dates->every(fn ($date) => RecipientCertificateSelection::onDate($typed, $date)->count() === 1) ? (int) $limits->first() : null;
            $days = $dates->count();
            $status = match (true) {
                $limit === null => 'certificate_unknown',
                $days > $limit => 'exceeded',
                !$complete => 'usage_unknown',
                default => 'within_limit',
            };
            return compact('type', 'limit', 'days', 'status') + ['dates' => $dates->all()];
        })->values()->all();
    }

    private function documents(array $overview): Collection
    {
        $today = CarbonImmutable::today('Asia/Tokyo');
        $documents = [];
        foreach (array_slice($overview['steps'], 1, 2) as $step) {
            foreach ($step['tasks'] as $task) {
                if (!isset(self::DOCUMENTS[$task['action']], $task['party_id'])) {
                    continue;
                }
                $days = (int) $today->diffInDays(CarbonImmutable::parse($step['deadline'], 'Asia/Tokyo'), false);
                $documents[] = [
                    'child_id' => $task['child_id'], 'key' => $task['key'], 'provider' => $task['party_name'], 'provider_id' => $task['party_id'],
                    'document' => self::DOCUMENTS[$task['action']], 'deadline' => $step['deadline'], 'days' => $days,
                    'status' => $task['done'] ? (($task['record']['waived'] ?? false) ? 'waived' : 'recorded') : ($task['stale'] ? 'stale' : 'missing'),
                    'alert' => !$task['done'] && $days <= 2,
                    'reason' => $task['stale_reason'] ?? $task['reason'] ?? null,
                ];
            }
        }
        return collect($documents)->groupBy('child_id');
    }

    private function cases(int $facility, string $month): Collection
    {
        $returns = ClaimReturn::where('facility_id', $facility)->where('year_month', $month)->get();
        return collect($returns->all())->merge(ErrorClaim::where('facility_id', $facility)->where('original_year_month', $month)->get());
    }

    private function correction(ClaimReturn|ErrorClaim $case, Collection $ids, Collection $entries, Collection $offices, Collection $history): array
    {
        $kind = $case instanceof ClaimReturn ? 'return' : 'error_claim';
        $contacts = $entries->where('kind', $kind)->where('case_id', $case->id)->keyBy('external_facility_id');
        $providers = $this->providers($ids, $offices, $contacts)->map(function (array $office) use ($contacts, $kind, $case, $history) {
            $entry = $contacts->get($office['id']);
            return $office + [
                'revision' => $entry?->id ?? 0, 'status' => $entry?->evidence['status'] ?? 'pending',
                'reference' => $entry?->evidence['reference'] ?? '', 'contact_date' => $entry?->evidence['contact_date'] ?? null,
                'history' => $this->history($history, $kind, $case->id, $office['id']),
            ];
        })->values()->all();
        return [
            'id' => $case->id, 'kind' => $kind, 'status' => $case instanceof ClaimReturn ? $case->status_label : $case->displayStatus(),
            'reason' => $case instanceof ClaimReturn ? $case->return_reason : $case->reason, 'providers' => $providers,
        ];
    }

    private function history(Collection $history, string $kind, int $caseId, int $providerId): array
    {
        return $history->get($this->evidenceKey($kind, $caseId, $providerId), collect())->map(fn ($entry) => [
            'id' => $entry->id, 'actor' => $entry->actor?->name, 'recorded_at' => $entry->created_at->timezone('Asia/Tokyo')->format('Y/m/d H:i'),
        ] + $entry->evidence)->all();
    }
}
