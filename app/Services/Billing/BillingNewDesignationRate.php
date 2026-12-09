<?php

namespace App\Services\Billing;

use App\Models\{AuditLog, BillingDetail, BillingNewDesignationRecord, BillingReductionEvidence, Facility, User};
use Illuminate\Support\Collection;

final class BillingNewDesignationRate
{
    public const KIND = 'new_designation';
    public const LABEL = '新規指定事業所の応急的な報酬単価';
    public const FROM = '2026-06-01';
    public const RATES = ['jidou' => 1.2, 'houday' => 1.8];
    public const OFFICE_EXCEPTIONS = [
        'none' => '配慮措置・継続扱いなし',
        'severe' => '主として重症心身障害児を通わせる事業所',
        'region' => '特別地域加算の対象地域',
        'local_need' => '自治体が地域に必要と認めた設置',
        'continuity' => '合併・事業譲渡等による継続扱い',
        'former_medical' => '旧医療型児童発達支援からの変更',
    ];
    public const CHILD_EXCEPTIONS = [
        'none' => '当月の配慮措置なし',
        'medical' => '医療的ケア区分の基本報酬',
        'behavior' => '強度行動障害児支援加算',
        'cochlear' => '人工内耳装用児支援加算',
        'sensory' => '視覚・聴覚・言語機能障害児支援加算',
    ];
    private const CHILD_ADDITIONS = [
        'jidou' => [
            'behavior' => ['616225', '615612'], 'cochlear' => ['615504', '615505', '615506', '615507', '615508'],
            'sensory' => ['615705'],
        ],
        'houday' => ['behavior' => ['636225', '635611', '635612'], 'cochlear' => ['635501'], 'sensory' => ['635705']],
    ];

    public function office(int $facility, string $type, string $month): array
    {
        $record = BillingReductionEvidence::where(['facility_id' => $facility, 'service_type' => $type,
            'kind' => self::KIND, 'scope_id' => 0])->where('review_month', '<=', $month)->latest('review_month')->first();
        $fact = $record?->evidence;
        $profile = !$fact ? Facility::find($facility, ['service_type', 'designated_date']) : null;
        $configuredDate = $profile?->service_type === $type ? $profile->designated_date?->toDateString() : null;
        $state = match (true) {
            $configuredDate !== null && $configuredDate < self::FROM => 'excluded',
            !$fact => 'unverified',
            $fact['designated_on'] < self::FROM, $fact['opened_on'] < self::FROM, $fact['exception'] !== 'none' => 'excluded',
            default => 'candidate',
        };

        return ['state' => $state, 'fact' => $fact, 'effective_month' => $record?->review_month,
            'configured_date' => $configuredDate, 'revision' => app(BillingWorkflow::class)->hash([$record?->review_month, $fact, $configuredDate])];
    }

    public function assess(BillingDetail $detail, ?array $office = null): array
    {
        $period = $detail->billingPeriod;
        $month = $period->year_month;
        if (!BillingMonthlyReduction::covers($month) || !isset(self::RATES[$detail->service_type])) {
            return ['state' => 'outside'];
        }

        $office ??= $this->office($period->facility_id, $detail->service_type, $month);
        if ($office['state'] !== 'candidate') {
            return ['state' => $office['state'], 'office_revision' => $office['revision'], 'office_fact' => $office['fact']];
        }

        $record = BillingReductionEvidence::where([
            'facility_id' => $period->facility_id, 'service_type' => $detail->service_type, 'review_month' => $month,
            'kind' => self::KIND, 'scope_id' => $detail->child_id,
        ])->first();
        $fact = $record?->evidence;
        $workflow = app(BillingWorkflow::class);
        $records = $detail->dailyServiceRecords()->with('serviceCodeMaster:id,category')->orderBy('usage_record_id')->orderBy('service_code')
            ->get(['usage_record_id', 'service_code', 'units', 'calculation_snapshot', 'service_code_master_id']);
        $rows = $records->map(fn ($row) => [$row->usage_record_id, $row->service_code, $row->units, $row->calculation_snapshot['evidence_hash'] ?? null])->all();
        $basis = $workflow->hash([
            $period->facility_id, $detail->service_type, $month, $detail->child_id, $office['revision'], $rows,
        ]);
        $eligibleCodes = $this->matchingChildCodes($detail, $records);
        $current = $fact && hash_equals($fact['basis'], $basis)
            && $this->matchesException($eligibleCodes, $fact['exception'], $fact['claim_code'] ?? null);
        $state = match (true) {
            !$current => 'child_unverified',
            $fact['exception'] !== 'none' => 'excluded',
            default => 'applies',
        };

        return ['state' => $state, 'basis' => $basis, 'fact' => $fact, 'revision' => $workflow->hash($fact),
            'office_revision' => $office['revision'], 'eligible_codes' => $eligibleCodes];
    }

    public function supportsChildException(BillingDetail $detail, string $exception, ?string $code): bool
    {
        $records = $detail->dailyServiceRecords()->with('serviceCodeMaster:id,category')
            ->get(['service_code', 'units', 'service_code_master_id']);

        return $this->matchesException($this->matchingChildCodes($detail, $records), $exception, $code);
    }

    public function history(int $facility, string $type, string $month, int $scope): array
    {
        return BillingNewDesignationRecord::where(['facility_id' => $facility, 'service_type' => $type, 'scope_id' => $scope])
            ->where('review_month', $scope === 0 ? '<=' : '=', $month)
            ->orderByDesc('review_month')->latest('id')->limit(20)->get()
            ->map(fn (BillingNewDesignationRecord $row) => [
                'id' => $row->id, 'month' => $row->review_month,
                'fact' => array_intersect_key($row->evidence, array_flip([
                    'designated_on', 'opened_on', 'exception', 'claim_code', 'reference', 'reason', 'reviewer', 'recorded_at',
                ])),
            ])->all();
    }

    /** The caller holds the facility lock for the current projection and its history. */
    public function record(int $facility, string $type, string $month, int $scope, User $actor, array $fact): void
    {
        $key = ['facility_id' => $facility, 'service_type' => $type, 'review_month' => $month, 'scope_id' => $scope];
        $current = BillingReductionEvidence::firstOrNew($key + ['kind' => self::KIND]);

        if ($current->exists && !BillingNewDesignationRecord::where($key)->exists()) {
            BillingNewDesignationRecord::create($key + ['evidence' => $current->evidence]);
        }

        $evidence = $fact + ['reviewer' => $actor->name, 'recorded_at' => now('Asia/Tokyo')->toDateTimeString()];
        $revision = BillingNewDesignationRecord::create($key + ['actor_id' => $actor->id, 'evidence' => $evidence]);
        // The dedicated audit event references the encrypted, append-only record.
        $current->fill(['evidence' => $evidence])->saveQuietly();
        AuditLog::record('billing.new_designation_rate_reviewed', $revision, null,
            ['child_id' => $scope, 'month' => $month, 'service_type' => $type], $facility);
    }

    private function matchingChildCodes(BillingDetail $detail, Collection $records): array
    {
        $positive = $records->where('units', '>', 0);
        $codes = $positive->pluck('service_code')->all();
        $matching = array_map(fn ($options) => array_values(array_intersect($options, $codes)),
            self::CHILD_ADDITIONS[$detail->service_type]);
        $matching['medical'] = $positive->filter(fn ($row) => $row->serviceCodeMaster?->category === 'base'
            && BillingMedicalCareBaseCode::matches($row->service_code, $detail->billingPeriod->year_month, $detail->service_type))
            ->pluck('service_code')->unique()->sort()->values()->all();

        return $matching;
    }

    private function matchesException(array $matching, string $exception, ?string $code): bool
    {
        return $exception === 'none' ? !array_filter($matching) : in_array($code, $matching[$exception] ?? [], true);
    }
}
