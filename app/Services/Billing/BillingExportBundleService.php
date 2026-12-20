<?php

namespace App\Services\Billing;

use App\Models\BillingExport;
use App\Models\BillingPeriod;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * 国保連提出用 複式CSV（請求明細・実績記録票・上限管理結果票）を
 * ZIP にまとめて出力し、履歴を残す。
 */
class BillingExportBundleService
{
    public function __construct(
        private NhifCsvExportService $csv,
        private StaffingComplianceService $staffing,
    ) {}

    /**
     * 事前バリデーション
     */
    public function validate(BillingPeriod $period): array
    {
        $period->loadMissing([
            'facility',
            'billingDetails.child',
            'billingDetails.recipientCertificate',
        ]);

        $warnings = [];
        $facility = $period->facility;

        if (!$facility->facility_code || !preg_match('/^\d{10}$/', $facility->facility_code)) {
            $warnings[] = IssueCatalog::warning('facility_code_invalid',['current'=>$facility->facility_code],'error',['month'=>$period->year_month]);
        }

        if (!$facility->area_category_code) {
            $warnings[] = IssueCatalog::warning('area_category_missing',[],'error',['month'=>$period->year_month]);
        }

        if ($period->billingDetails->isEmpty()) {
            $warnings[] = IssueCatalog::warning('details_empty',['month'=>$period->year_month],'error',['month'=>$period->year_month]);
        }

        $basis = app(\App\Services\Billing\Nhif\NhifClaimBasis::class);
        $records = app(\App\Services\Billing\Nhif\PerformanceRecordMap::class);
        foreach ($period->billingDetails as $detail) {
            $child = $detail->child;
            $cert  = $detail->recipientCertificate;


            if (!$cert) {
                $warnings[] = IssueCatalog::warning('certificate_unlinked',[],'error',['child_id'=>$detail->child_id,'month'=>$period->year_month]);
                continue;
            }
            if (!$cert->certificate_number) {
                $warnings[] = IssueCatalog::warning('certificate_number_missing',[],'error',['child_id'=>$detail->child_id,'month'=>$period->year_month]);
            }
            if (!$cert->municipality_code || !preg_match('/^\d{6}$/', $cert->municipality_code)) {
                $warnings[] = IssueCatalog::warning('municipality_code_invalid',['current'=>$cert->municipality_code],'warning',['child_id'=>$detail->child_id,'month'=>$period->year_month]);
            }
            if ($detail->total_days <= 0) {
                $warnings[] = IssueCatalog::warning('usage_days_zero',['month'=>$period->year_month],'warning',['child_id'=>$detail->child_id,'month'=>$period->year_month]);
            }
            if (!$child?->name_kana) {
                $warnings[] = IssueCatalog::warning('child_kana_missing',[],'warning',['child_id'=>$detail->child_id,'month'=>$period->year_month]);
            }

            // 支給量（月間支給日数）超過チェック
            if ($cert->monthly_limit && $detail->total_days > $cert->monthly_limit) {
                $warnings[] = IssueCatalog::warning('quantity_exceeded',['month'=>$period->year_month,'days'=>(int)$detail->total_days,'limit'=>(int)$cert->monthly_limit],'error',['child_id'=>$detail->child_id,'month'=>$period->year_month]);
            } elseif ($cert->monthly_limit && $detail->total_days === (int) $cert->monthly_limit) {
                $warnings[] = IssueCatalog::warning('quantity_at_limit',['month'=>$period->year_month,'limit'=>(int)$cert->monthly_limit],'warning',['child_id'=>$detail->child_id,'month'=>$period->year_month]);
            }

            // 受給者証の有効期間チェック
            $periodDate = \App\Models\UsageRecord::where('facility_id',$period->facility_id)->where('child_id',$detail->child_id)->where('billing_target',true)->whereIn('status',['attended','absent_notice'])->where('date','like',$period->year_month.'%')->get(['date'])->map(fn($r)=>$r->date->format('Y-m-d'))->min()??$period->year_month.'-01';
            if ($cert->valid_from && $cert->valid_from->format('Y-m-d') > $periodDate) {
                $warnings[] = IssueCatalog::warning('certificate_starts_later',['date'=>$periodDate,'valid_from'=>$cert->valid_from->format('Y-m-d')],'error',['child_id'=>$detail->child_id,'month'=>$period->year_month]);
            }
            if ($cert->valid_to && $cert->valid_to->format('Y-m') < $period->year_month) {
                $warnings[] = IssueCatalog::warning('certificate_expired_for_month',['month'=>$period->year_month,'valid_to'=>$cert->valid_to->format('Y-m-d')],'error',['child_id'=>$detail->child_id,'month'=>$period->year_month]);
            }

            // 明細書の契約情報・日数情報・決定サービスコード（確定済みは確定時の根拠）
            $detail->setRelation('billingPeriod', $period);
            foreach ($basis->forExport($detail)['issues'] as $issue) {
                $warnings[] = IssueCatalog::warning($issue['code'], $issue['values'], 'error', ['child_id' => $detail->child_id, 'month' => $period->year_month, 'certificate_id' => $detail->recipient_certificate_id]);
            }

            // 実績記録票（K611）: 算定した加算ごとの記載項目・集計方法・日ごとの実施記録
            foreach ($records->issues($detail, $period->year_month) as $issue) {
                $warnings[] = IssueCatalog::warning($issue['code'], $issue['values'] + ['month' => $period->year_month], 'error', ['child_id' => $detail->child_id, 'month' => $period->year_month, 'date' => $issue['values']['date'] ?? null]);
            }
        }

        // 同一世帯の複数児童の上限額管理（複数児童用の結果票 K421）は未対応。同じ保護者の児童が複数いれば、受給者証で確認を促す
        foreach ($this->sharedGuardianChildren($period) as $childId) {
            $warnings[] = IssueCatalog::warning('nhif_cap_household_check', ['month' => $period->year_month], 'warning', ['child_id' => $childId, 'month' => $period->year_month]);
        }

        // 上限額管理結果票の作成区分（送付・受付・審査の結果が記録されていない場合は作らない）
        foreach (app(NhifCsvExportService::class)->capResultPlan($facility->id, $period->year_month, $period->claimChildIds ?? $period->billingDetails->pluck('child_id')->all()) as $item) {
            if ($item['issue'] !== null) {
                $warnings[] = IssueCatalog::warning($item['issue'], ['month' => $period->year_month], 'error', ['child_id' => $item['management']->child_id, 'month' => $period->year_month, 'cap_management_id' => $item['management']->id]);
            }
        }

        // 人員配置基準チェック（シフト連動）
        foreach ($this->staffing->checkPeriod($period) as $w) {
            $warnings[] = $w;
        }

        return $warnings;
    }

    /** 請求対象の児童のうち、同じ事業所に同じ保護者の児童がほかにもいるもの（同一世帯の可能性） */
    private function sharedGuardianChildren(BillingPeriod $period): array
    {
        $ids = $period->billingDetails->pluck('child_id')->unique()->values()->all();
        if ($ids === []) {
            return [];
        }
        $guardians = \Illuminate\Support\Facades\DB::table('child_guardian_relations')
            ->join('children', 'children.id', '=', 'child_guardian_relations.child_id')
            ->where('children.facility_id', $period->facility_id)
            ->get(['child_guardian_relations.child_id', 'child_guardian_relations.guardian_id'])
            ->groupBy('guardian_id')
            ->filter(fn ($rows) => $rows->pluck('child_id')->unique()->count() > 1);
        return $guardians->flatten(1)->pluck('child_id')->unique()->intersect($ids)->values()->all();
    }

    public function assertExportData(array $warnings, string $field = 'billing'): void
    {
        foreach ($warnings as $warning) {
            if ($warning['level'] === 'error' && !in_array($warning['code'], BillingNoticeReview::CODES, true)) {
                IssueCatalog::raise($warning['code'], $warning['values'], $field);
            }
        }
    }

    /**
     * 複式ZIPを生成（請求・実績・上限管理を同梱）
     */
    public function generateBundle(BillingPeriod $period, ?int $userId = null): BillingExport
    {

        $period=BillingClaimScope::eligible($period);
        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertPeriod($period);
        $warnings = $this->validate($period);
        $this->assertExportData($warnings);

        $facility   = $period->facility;
        $yearMonth  = str_replace('-', '', $period->year_month);
        $facilityNo = $facility->facility_code ?: '0000000000';
        $baseName   = "JIG{$facilityNo}_{$yearMonth}";

        // 各CSVを生成（NhifCsvExportService が storage/app/billing_csv/ に出力）
        $billingCsvPath     = $this->csv->generateBillingCsv($period);
        $performanceCsvPath = $this->csv->generatePerformanceRecordCsv($period);
        $capCsvPath         = $this->csv->generateCapManagementCsv($facility->id, $period->year_month,$period->claimChildIds,$period->processingMonth);

        // 最終照合: 生成したCSVを読み直し、帳票間と元データを照合する。一致しなければ提出用ファイルを残さない
        $mismatches = app(\App\Services\Billing\Nhif\SubmissionReconciler::class)->reconcile($period, $billingCsvPath, $performanceCsvPath, $capCsvPath);
        if ($mismatches !== []) {
            Storage::disk('local')->delete(array_filter([$billingCsvPath, $performanceCsvPath, $capCsvPath]));
            \App\Models\AuditLog::record('billing.bundle_reconcile_failed', $period, null, ['checks' => array_column($mismatches, 'check'), 'child_ids' => array_values(array_unique(array_filter(array_column($mismatches, 'child_id'))))]);
            IssueCatalog::raise($mismatches[0]['code'], $mismatches[0]['values']);
        }

        // ZIP にまとめる
        $zipRelative = "billing_csv/{$baseName}_".\Illuminate\Support\Str::uuid().".zip";
        $zipAbsolute = Storage::disk('local')->path($zipRelative);

        @mkdir(dirname($zipAbsolute), 0755, true);

        $zip = new ZipArchive();
        if ($zip->open($zipAbsolute, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('ZIP ファイルを作成できませんでした。');
        }

        // ZIP 内のファイル名は電子請求受付システムの規定（英字始まり8桁以内+.CSV）のまま同梱する
        // 上限額管理を行っていない月は結果票を送信しない（事業所編 2.1.3.4 注）ため同梱しない
        $included = array_filter([
            basename($billingCsvPath)     => $billingCsvPath,
            basename($performanceCsvPath) => $performanceCsvPath,
        ] + ($capCsvPath === null ? [] : [basename($capCsvPath) => $capCsvPath]));

        foreach ($included as $localName => $srcRelative) {
            $srcAbsolute = Storage::disk('local')->path($srcRelative);
            if (file_exists($srcAbsolute)) {
                $zip->addFile($srcAbsolute, $localName);
            }
        }
        $zip->close();

        $capGenerated = $capCsvPath === null ? [] : $this->csv->capGenerated;

        $export = BillingExport::create([
            'child_ids'=>$period->claimChildIds,'content_sha256'=>hash_file('sha256',$zipAbsolute),
            'facility_id'       => $facility->id,
            'billing_period_id' => $period->id,
            'kind'              => 'bundle',
            'file_path'         => $zipRelative,
            'file_name'         => "{$baseName}.zip",
            'file_size'         => filesize($zipAbsolute) ?: 0,
            'included_files'    => array_keys($included),
            'warnings'          => $warnings,
            'created_by'        => $userId,
        ]);

        // 作成した上限額管理結果票の作成区分・内容の写し（送付・受付・審査の結果と合わせて次の作成区分を決める）
        $revision = app(\App\Services\Billing\Nhif\CapResultRevision::class);
        foreach ($capGenerated as $item) {
            $revision->recordGenerated($item['management'], $item['category'], $item['content'], $item['sha256'], $export->id, $userId);
        }

        return $export;
    }
}
