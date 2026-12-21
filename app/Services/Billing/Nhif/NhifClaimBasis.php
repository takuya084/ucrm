<?php

namespace App\Services\Billing\Nhif;

use App\Models\BillingDetail;
use App\Models\Contract;
use App\Models\NhifClaimBasisRecord;
use App\Models\UsageRecord;
use App\Services\Billing\IssueCatalog;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 明細書（K122）の受給者証・日数情報・契約情報の根拠を、サービス提供月ごとに決める。
 *
 * 仕様（インタフェース仕様書 事業所編 令和7年4月版。docs/nhif-spec-mapping.md）:
 * - 契約情報レコードは決定サービスコードごとに「サービス提供月における最新の契約内容のみ」を設定し、全項目が必須。
 * - 日数情報の開始年月日は「一連とみなされる利用契約の下で最初にサービスを提供した日付」。
 * - 終了年月日は「一連の利用契約を解消し、月の途中にサービスの提供を中止した場合に、最後にサービスを提供した日付」。
 *
 * 未確定の明細は現在の登録内容から決め、確定済みの明細は確定時に保存した根拠だけを使う。
 */
final class NhifClaimBasis
{
    public const LOCKED_STATUSES = ['confirmed', 'submitted', 'corrected'];

    /** 現在の登録内容から根拠を決める（未確定の計算・確認用）。 */
    public function resolve(BillingDetail $detail): array
    {
        $detail->loadMissing(['billingPeriod', 'recipientCertificate']);
        $month = $detail->billingPeriod->year_month;
        $facilityId = $detail->billingPeriod->facility_id;
        $monthStart = $month.'-01';
        $monthEnd = Carbon::createFromFormat('!Y-m', $month)->endOfMonth()->format('Y-m-d');
        $cert = $detail->recipientCertificate;
        $issues = [];
        $issue = function (string $code, array $values = []) use (&$issues, $month) {
            $issues[] = ['code' => $code, 'values' => $values + ['month' => $month]];
        };

        $decision = $cert?->decision_service_code;
        $known = config('nhif.decision_service_codes');
        if ($decision === null || $decision === '') {
            $issue('nhif_decision_code_missing');
        } elseif (!isset($known[$decision]) || $known[$decision][0] !== $detail->service_type || $month < $known[$decision][2]) {
            $issue('nhif_decision_code_mismatch', ['code' => $decision]);
        }

        $all = Contract::where('child_id', $detail->child_id)->where('facility_id', $facilityId)
            ->orderBy('contract_start_date')->orderBy('id')->get();
        $candidates = $all->filter(fn (Contract $c) => ($c->recipient_certificate_id === null || $c->recipient_certificate_id === $cert?->id)
            && $c->contract_start_date->format('Y-m-d') <= $monthEnd
            && ($c->contract_end_date === null || $c->contract_end_date->format('Y-m-d') >= $monthStart));
        $latest = $candidates->sortBy([fn ($a, $b) => strcmp($b->contract_start_date->format('Y-m-d'), $a->contract_start_date->format('Y-m-d')), fn ($a, $b) => $b->id <=> $a->id])->first();

        $contract = null;
        $start = null;
        $end = null;
        if (!$latest) {
            $issue('nhif_contract_missing');
        } else {
            $sameDay = $candidates->filter(fn ($c) => $c->contract_start_date->equalTo($latest->contract_start_date) && $c->id !== $latest->id);
            if ($sameDay->contains(fn ($c) => $this->contractValues($c) !== $this->contractValues($latest))) {
                $issue('nhif_contract_ambiguous', ['date' => $latest->contract_start_date->format('Y-m-d')]);
            }
            if ((int) $latest->contracted_amount <= 0 || !preg_match('/^\d{1,2}$/D', (string) $latest->record_number) || (int) $latest->record_number < 1) {
                $issue('nhif_contract_incomplete');
            } elseif ($cert?->monthly_limit && (int) $latest->contracted_amount > (int) $cert->monthly_limit) {
                $issue('nhif_contract_exceeds_decision', ['amount' => (int) $latest->contracted_amount, 'limit' => (int) $cert->monthly_limit]);
            }
            $contract = $this->contractValues($latest);

            [$seriesStart, $manual] = $this->series($all, $latest);
            $start = $manual ?? $this->firstService($facilityId, $detail->child_id, $seriesStart, $monthEnd);
            if ($manual === null && ($start === null || $seriesStart < $this->recordsBegin($facilityId))) {
                $start = null;
                $issue('nhif_first_service_unknown', ['date' => $seriesStart]);
            }
            $end = $this->serviceEnd($all, $latest, $facilityId, $detail->child_id, $monthStart, $monthEnd);
        }

        return [
            'source' => 'current',
            'decision_service_code' => $decision,
            'contract' => $contract,
            'start_date' => $start,
            'end_date' => $end,
            'certificate' => [
                'id' => $cert?->id,
                'certificate_number' => $cert?->certificate_number,
                'municipality_code' => $cert?->municipality_code,
            ],
            'issues' => $issues,
        ];
    }

    /** 出力に使う根拠。確定済みは確定時の記録だけを使い、現在の登録内容から作り直さない。 */
    public function forExport(BillingDetail $detail): array
    {
        if (!in_array($detail->status, self::LOCKED_STATUSES, true)) {
            return $this->resolve($detail);
        }
        $frozen = $this->latest($detail);
        if ($frozen) {
            return $frozen->payload + ['source' => 'confirmed', 'revision' => $frozen->revision, 'issues' => []];
        }

        return ['source' => 'confirmed', 'issues' => [['code' => 'nhif_claim_basis_missing', 'values' => ['month' => $detail->billingPeriod->year_month]]]];
    }

    /** 確定時に根拠を保存する。必須情報が欠けていれば確定させない。 */
    public function freeze(BillingDetail $detail, ?int $userId): NhifClaimBasisRecord
    {
        app(HouseholdReview::class)->assertIndividual($detail->billingPeriod->facility_id,$detail->billingPeriod->year_month,[$detail->child_id]);
        foreach (app(PerformanceRecordMap::class)->issues($detail,$detail->billingPeriod->year_month) as $issue) {
            if ($issue['code']==='nhif_addition_without_evidence') IssueCatalog::raise($issue['code'],$issue['values']);
        }
        $basis = $this->resolve($detail);
        if ($basis['issues']) {
            IssueCatalog::raise($basis['issues'][0]['code'], $basis['issues'][0]['values']);
        }
        unset($basis['issues'], $basis['source']);
        $basis['resolved_at'] = now()->toIso8601String();
        $basis['spec_edition'] = config('nhif.spec_edition');

        return DB::transaction(function () use ($detail, $basis, $userId) {
            $revision = (int) NhifClaimBasisRecord::where('billing_detail_id', $detail->id)->lockForUpdate()->max('revision') + 1;
            $record = NhifClaimBasisRecord::create([
                'facility_id' => $detail->billingPeriod->facility_id, 'billing_detail_id' => $detail->id,
                'revision' => $revision, 'payload' => $basis,
                'payload_sha256' => hash('sha256', json_encode($basis, JSON_UNESCAPED_UNICODE)), 'created_by' => $userId,
            ]);
            \App\Models\AuditLog::record('billing.nhif_claim_basis_frozen', $detail, null, ['revision' => $revision, 'sha256' => $record->payload_sha256]);

            return $record;
        });
    }

    public function latest(BillingDetail $detail): ?NhifClaimBasisRecord
    {
        return NhifClaimBasisRecord::where('billing_detail_id', $detail->id)->orderByDesc('revision')->first();
    }

    /** 確定時の根拠と現在の登録内容の差（訂正の要否を人が判断するための表示用）。 */
    public function driftFromCurrent(BillingDetail $detail): array
    {
        $frozen = $this->latest($detail)?->payload;
        if (!$frozen) {
            return [];
        }
        $current = $this->resolve($detail);
        $diff = [];
        foreach (['decision_service_code', 'start_date', 'end_date'] as $key) {
            if (($frozen[$key] ?? null) !== ($current[$key] ?? null)) {
                $diff[$key] = ['confirmed' => $frozen[$key] ?? null, 'current' => $current[$key] ?? null];
            }
        }
        foreach (['contract', 'certificate'] as $group) {
            foreach ((array) ($frozen[$group] ?? []) as $key => $value) {
                if (($current[$group][$key] ?? null) !== $value) {
                    $diff[$group.'.'.$key] = ['confirmed' => $value, 'current' => $current[$group][$key] ?? null];
                }
            }
        }

        return $diff;
    }

    private function contractValues(Contract $c): array
    {
        return [
            'id' => $c->id,
            'contracted_amount' => (int) $c->contracted_amount,
            'start' => $c->contract_start_date->format('Y-m-d'),
            'end' => $c->contract_end_date?->format('Y-m-d'),
            'record_number' => $c->record_number === null ? null : (int) $c->record_number,
        ];
    }

    /**
     * 当月の契約を含む「一連の利用契約」の開始日と、入力済みの最初の提供日。
     * 前の契約の終了日の翌日までに次の契約が始まっていれば一連とみなす（支給量の変更契約・更新を含む）。
     *
     * @return array{0:string,1:?string}
     */
    private function series(Collection $all, Contract $latest): array
    {
        $chain = [$latest];
        $current = $latest;
        while ($previous = $all->filter(fn ($c) => $c->id !== $current->id && $c->contract_start_date->lt($current->contract_start_date))
            ->sortByDesc(fn ($c) => $c->contract_start_date->format('Y-m-d').sprintf('%010d', $c->id))->first()) {
            if ($previous->contract_end_date !== null && $previous->contract_end_date->copy()->addDay()->lt($current->contract_start_date)) {
                break;
            }
            $chain[] = $previous;
            $current = $previous;
        }
        $seriesStart = end($chain)->contract_start_date->format('Y-m-d');
        $manual = collect($chain)->map(fn ($c) => $c->first_service_date?->format('Y-m-d'))->filter()->min();

        return [$seriesStart, $manual];
    }

    private function firstService(int $facilityId, int $childId, string $from, string $to): ?string
    {
        $date = UsageRecord::where('facility_id', $facilityId)->where('child_id', $childId)
            ->where('status', 'attended')->where('billing_target', true)
            ->whereBetween('date', [$from, $to])->min('date');

        return $date ? Carbon::parse($date)->format('Y-m-d') : null;
    }

    /** この事業所の利用記録が始まる月の初日。それより前に始まった一連の契約は最初の提供日を記録から決められない。 */
    private function recordsBegin(int $facilityId): string
    {
        $first = UsageRecord::withTrashed()->where('facility_id', $facilityId)->min('date');

        return $first ? Carbon::parse($first)->startOfMonth()->format('Y-m-d') : '9999-12-31';
    }

    private function serviceEnd(Collection $all, Contract $latest, int $facilityId, int $childId, string $monthStart, string $monthEnd): ?string
    {
        $endDate = $latest->contract_end_date?->format('Y-m-d');
        if ($endDate === null || $endDate > $monthEnd) {
            return null;
        }
        $next = Carbon::parse($endDate)->addDay()->format('Y-m-d');
        $continued = $all->contains(fn ($c) => $c->id !== $latest->id
            && $c->contract_start_date->format('Y-m-d') > $latest->contract_start_date->format('Y-m-d')
            && $c->contract_start_date->format('Y-m-d') <= $next);
        if ($continued) {
            return null;
        }
        $last = UsageRecord::where('facility_id', $facilityId)->where('child_id', $childId)
            ->where('status', 'attended')->where('billing_target', true)
            ->whereBetween('date', [$monthStart, $endDate])->max('date');

        return $last ? Carbon::parse($last)->format('Y-m-d') : $endDate;
    }
}
