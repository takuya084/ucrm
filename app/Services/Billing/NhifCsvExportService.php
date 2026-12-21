<?php

namespace App\Services\Billing;

use App\Models\BillingDetail;
use App\Models\BillingPeriod;
use App\Models\CopaymentCapManagement;
use App\Models\ExternalFacility;
use App\Models\Facility;
use App\Services\Billing\Nhif\NhifClaimBasis;
use App\Services\Billing\Nhif\NhifExchangeFileBuilder;
use App\Services\Billing\Nhif\PerformanceRecordMap;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * 国保連 電子請求受付システム向け 交換情報CSV出力
 *
 * 準拠仕様: 障害者自立支援給付支払等システム インタフェース仕様書（令和7年4月版）
 * - 事業所編 2.1.3.1 障害児給付費等 請求書情報（K112）
 * - 事業所編 2.1.3.2 障害児給付費等 明細書情報（K122）
 * - 事業所編 2.1.3.4 利用者負担上限額管理結果票情報（K411）
 * - 事業所編 2.1.3.6 サービス提供実績記録票情報（K611。様式: 児発=0301/放デイ=0501）
 * - 共通編 1.2 交換情報の仕様（コントロール/データ/エンドレコード・Shift_JIS・CRLF）
 *
 * 注意: 提出前に国保中央会「取込送信システム」等でのフォーマット検証を推奨。
 */
class NhifCsvExportService
{
    private bool $inspection = false;

    public function forInspection(): self
    {
        $copy=clone $this;
        $copy->inspection=true;
        return $copy;
    }

    private function checkEvidence(BillingPeriod $period): void
    {
        foreach ($period->billingDetails as $detail) {
            foreach (app(PerformanceRecordMap::class)->issues($detail,$period->year_month) as $issue) {
                if (in_array($issue['code'],['nhif_addition_without_evidence','nhif_record_item_unknown'],true)) {
                    IssueCatalog::raise($issue['code'],$issue['values']);
                }
            }
        }
    }

    /** サービス種類コード（共通編1.4 コード一覧: 61=児童発達支援, 63=放課後等デイサービス） */
    private const SERVICE_TYPE_CODES = ['jidou' => '61', 'houday' => '63'];

    /** 実績記録票 様式種別番号（事業所編 2.1.3.6(4): 児発=0301, 放デイ=0501） */
    private const FORM_TYPE_CODES = ['jidou' => '0301', 'houday' => '0501'];

    /** @var array<int, array> 明細ID => 明細書の根拠（受給者証・日数情報・契約情報） */
    private array $bases = [];

    /**
     * 請求書・明細書情報（K112+K122）を生成
     */
    public function generateBillingCsv(BillingPeriod $period): string
    {
        $period=BillingClaimScope::eligible($period);
        if (!$this->inspection) app(Nhif\HouseholdReview::class)->assertIndividual($period->facility_id,$period->year_month,$period->billingDetails->pluck('child_id')->all());
        $this->checkEvidence($period);

        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertPeriod($period);
        $period->load([
            'facility',
            'billingDetails.child.guardians',
            'billingDetails.recipientCertificate',
            'billingDetails.billingDetailLines',
        ]);
        $this->loadBases($period);

        $facility  = $period->facility;
        $serviceYm = str_replace('-', '', $period->year_month);
        $builder   = new NhifExchangeFileBuilder('K11', $facility->facility_code ?? '', $period->processingMonth??$this->processingYm($period->year_month));

        // 市町村（都道府県等番号）ごとに請求書を作成し、続けて明細書を編綴する
        $byMunicipality = $period->billingDetails
            ->sortBy(fn (BillingDetail $d) => $this->cert($d)['certificate_number'] ?? '')
            ->groupBy(fn (BillingDetail $d) => $this->cert($d)['municipality_code'] ?? '');

        foreach ($byMunicipality as $municipality => $details) {
            $this->addInvoiceRecords($builder, $details->values(), (string) $municipality, $facility, $serviceYm);
        }

        foreach ($byMunicipality as $municipality => $details) {
            foreach ($details->sortBy(fn ($d) => $this->cert($d)['certificate_number'] ?? '') as $detail) {
                $this->addStatementRecords($builder, $detail, (string) $municipality, $facility, $serviceYm);
            }
        }

        return $this->store($facility, 'K11', $serviceYm, $builder);
    }

    /**
     * サービス提供実績記録票情報（K611）を生成
     */
    public function generatePerformanceRecordCsv(BillingPeriod $period): string
    {
        $period=BillingClaimScope::eligible($period);
        if (!$this->inspection) app(Nhif\HouseholdReview::class)->assertIndividual($period->facility_id,$period->year_month,$period->billingDetails->pluck('child_id')->all());
        $this->checkEvidence($period);

        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertPeriod($period);
        $period->load([
            'facility',
            'billingDetails.child.supportPlans',
            'billingDetails.recipientCertificate',
            'billingDetails.dailyServiceRecords.usageRecord',
            'billingDetails.dailyServiceRecords.serviceCodeMaster',
        ]);
        $this->loadBases($period);

        $facility  = $period->facility;
        $serviceYm = str_replace('-', '', $period->year_month);
        $builder   = new NhifExchangeFileBuilder('K61', $facility->facility_code ?? '', $period->processingMonth??$this->processingYm($period->year_month));

        foreach ($period->billingDetails->sortBy(fn ($d) => $this->cert($d)['certificate_number'] ?? '') as $detail) {
            $this->addPerformanceRecords($builder, $detail, $facility, $serviceYm, $period->year_month);
        }

        return $this->store($facility, 'K61', $serviceYm, $builder);
    }

    /**
     * 利用者負担上限額管理結果票情報（K411）を生成
     *
     * 上限額管理を行っていない月（対象なし・上限月額0円）は結果票を送信しないため null を返す（事業所編 2.1.3.4 注）。
     */
    public function generateCapManagementCsv(int $facilityId, string $yearMonth, ?array $childIds=null, ?string $processingMonth=null): ?string
    {
        $facility = Facility::findOrFail($facilityId);
        $plan = $this->capResultPlan($facilityId, $yearMonth, $childIds);
        app(Nhif\HouseholdReview::class)->assertIndividual($facilityId,$yearMonth,array_map(fn($x)=>$x['management']->child_id,$plan));
        foreach ($plan as $item) {
            if ($item['issue'] !== null) {
                IssueCatalog::raise($item['issue'], ['month' => $yearMonth]);
            }
        }
        $this->capGenerated = array_values(array_filter($plan, fn ($item) => $item['category'] !== null));
        if ($this->capGenerated === []) {
            return null;
        }

        $serviceYm = str_replace('-', '', $yearMonth);
        $builder   = new NhifExchangeFileBuilder('K41', $facility->facility_code ?? '', $processingMonth??$this->processingYm($yearMonth));

        foreach ($this->capGenerated as $item) {
            $this->addCapManagementRecords($builder, $item['management'], $facility, $serviceYm, $item['category'], $item['content']);
        }

        return $this->store($facility, 'K41', $serviceYm, $builder);
    }

    /** @var list<array> 直前に作成した結果票（作成区分・内容の写し）。作成の記録に使う */
    public array $capGenerated = [];

    /**
     * 上限額管理結果票を作る対象と作成区分（新規・修正・取消・送付しない）を決める。
     * 上限額管理を行っていない月（対象なし・上限月額0円）は送信しない（事業所編 2.1.3.4 注）。
     *
     * @return list<array{management: CopaymentCapManagement, category: ?string, issue: ?string, state: string, content: array, sha256: string}>
     */
    public function capResultPlan(int $facilityId, string $yearMonth, ?array $childIds = null): array
    {
        $facility = Facility::findOrFail($facilityId);
        $revision = app(\App\Services\Billing\Nhif\CapResultRevision::class);
        $plan = [];
        $managements = CopaymentCapManagement::where('managing_facility_id', $facilityId)
            ->where('year_month', $yearMonth)
            ->when($childIds!==null,fn($q)=>$q->whereIn('child_id',$childIds))
            ->with(['child.recipientCertificates', 'child.guardians', 'details'])
            ->get()
            ->filter(fn (CopaymentCapManagement $m) => (int) $m->cap_amount > 0);
        foreach ($managements as $mgmt) {
            $content = $this->capContent($mgmt, $facility, $yearMonth);
            $sha = hash('sha256', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $plan[] = ['management' => $mgmt, 'content' => $content, 'sha256' => $sha] + $revision->decide($mgmt, $sha);
        }
        return $plan;
    }

    /** 帳票の事業所名称欄: 結果票に記載する事業所番号 => この事業所が記録した事業所名（電子請求データには名称がない） */
    public function capFacilityNames(int $facilityId, string $yearMonth): array
    {
        $facility = Facility::findOrFail($facilityId);
        $names = [];
        $managements = CopaymentCapManagement::where('managing_facility_id', $facilityId)->where('year_month', $yearMonth)->with('details')->get();
        foreach ($managements as $mgmt) {
            foreach ($mgmt->details as $capDetail) {
                $code = $this->capDetailFacilityCode($capDetail, $facility);
                if ($code !== '') {
                    $names[$code] = $capDetail->is_managing_facility ? $facility->name : (string) $capDetail->facility_name;
                }
            }
        }
        return $names;
    }

    /** 1件の上限額管理の作成区分（画面表示用。受給者証が選べないなどの問題は表示しない） */
    public function capResultPlanSafe(CopaymentCapManagement $management): array
    {
        try {
            return array_values(array_filter($this->capResultPlan($management->managing_facility_id, $management->year_month, [$management->child_id]),
                fn ($item) => $item['management']->id === $management->id));
        } catch (\Illuminate\Validation\ValidationException) {
            return [];
        }
    }

    /** 結果票に書く内容（作成区分・処理年月を除く）。決定済みの内容と比べて修正の要否を判断する */
    private function capContent(CopaymentCapManagement $mgmt, Facility $facility, string $yearMonth): array
    {
        $cert = $this->capCertificate($mgmt, $facility, $yearMonth);
        $child = $mgmt->child;
        $guardian = $child->guardians->firstWhere('pivot.is_primary', true) ?? $child->guardians->first();
        $details = [];
        foreach ($mgmt->details->sortByDesc('is_managing_facility')->values() as $capDetail) {
            $details[] = [
                'facility_code' => $this->capDetailFacilityCode($capDetail, $facility),
                'total_amount' => (int) $capDetail->total_amount,
                'copayment_amount' => (int) $capDetail->copayment_amount,
                'adjusted_amount' => (int) $capDetail->adjusted_amount,
            ];
        }
        return [
            'municipality_code' => (string) $cert->municipality_code,
            'certificate_number' => (string) $cert->certificate_number,
            'guardian_kana' => NhifExchangeFileBuilder::kana($guardian?->name_kana, 25),
            'child_kana' => NhifExchangeFileBuilder::kana($child->name_kana, 25),
            'cap_amount' => (int) $mgmt->cap_amount,
            'result' => (string) $mgmt->management_result,
            'total_amount' => array_sum(array_column($details, 'total_amount')),
            'copayment_amount' => array_sum(array_column($details, 'copayment_amount')),
            'adjusted_amount' => array_sum(array_column($details, 'adjusted_amount')),
            'details' => $details,
        ];
    }

    private function addInvoiceRecords($builder, $details, string $municipality, Facility $facility, string $serviceYm): void
    {
        $count     = $details->count();
        $units     = (int) $details->sum('total_units');
        $amount    = (int) $details->sum('total_amount');
        $insurance = (int) $details->sum('insurance_amount');
        $copayment = (int) $details->sum(fn ($d) => $this->decidedCopayment($d));

        // 基本情報レコード（01・全23項目）
        $builder->addRecord($this->record(23, [
            1  => 'K112',
            2  => '01',
            3  => $serviceYm,
            4  => $municipality,
            5  => $facility->facility_code,
            6  => $insurance,          // 請求金額＝合計給付費請求額（特別対策費・自治体助成なし）
            7  => $count,              // 小計 障害児給付費
            8  => $units,
            9  => $amount,
            10 => $insurance,
            12 => $copayment,
            17 => $count,              // 合計
            18 => $units,
            19 => $amount,
            20 => $insurance,
            22 => $copayment,
        ]));

        // 明細情報レコード（02・全14項目）: サービス種類ごと
        foreach ($details->groupBy('service_type') as $serviceType => $group) {
            $builder->addRecord($this->record(14, [
                1  => 'K112',
                2  => '02',
                3  => $serviceYm,
                4  => $municipality,
                5  => $facility->facility_code,
                6  => '1', // 給付種別: 1=障害児通所給付費
                7  => self::SERVICE_TYPE_CODES[$serviceType] ?? '',
                8  => $group->count(),
                9  => (int) $group->sum('total_units'),
                10 => (int) $group->sum('total_amount'),
                11 => (int) $group->sum('insurance_amount'),
                13 => (int) $group->sum(fn ($d) => $this->decidedCopayment($d)),
            ]));
        }
    }

    // ── K122 明細書 ──

    private function addStatementRecords($builder, BillingDetail $detail, string $municipality, Facility $facility, string $serviceYm): void
    {
        $cert       = $detail->recipientCertificate;
        $basis      = $this->bases[$detail->id];
        $certNo     = $basis['certificate']['certificate_number'] ?? null;
        $child      = $detail->child;
        $typeCode   = self::SERVICE_TYPE_CODES[$detail->service_type] ?? '';
        $capManaged = $detail->cap_management_result_code !== null;
        $decided    = $this->decidedCopayment($detail);
        $guardian   = $child->guardians->firstWhere('pivot.is_primary', true) ?? $child->guardians->first();

        // 無償化対象で受給者証の負担上限月額欄に記載がない場合は 0（令和7年4月以降の規定）
        $capMonthly = $cert?->is_free_of_charge && !$cert?->copayment_cap_monthly
            ? 0
            : (int) $detail->copayment_cap;

        // 基本情報レコード（01・全35項目）
        $builder->addRecord($this->record(35, [
            1  => 'K122',
            2  => '01',
            3  => $serviceYm,
            4  => $municipality,
            5  => $facility->facility_code,
            6  => $certNo,
            8  => NhifExchangeFileBuilder::kana($guardian?->name_kana, 25),
            9  => NhifExchangeFileBuilder::kana($child->name_kana, 25),
            10 => $facility->area_category_code,
            12 => $capMonthly,
            15 => $capManaged ? $detail->cap_managing_facility_code : null,
            16 => $capManaged ? $detail->cap_management_result_code : null,
            17 => $capManaged ? (int) $detail->cap_result_amount : null,
            20 => (int) $detail->total_units,
            21 => (int) $detail->total_amount,
            22 => (int) $detail->copayment_cap_applied,   // 上限月額調整（①②の内少ない数）
            26 => $capManaged ? (int) $detail->cap_result_amount : null,
            27 => $decided,
            28 => (int) $detail->insurance_amount,
        ]));

        // 日数情報レコード（02・全12項目）: 開始＝一連の契約の下で最初に提供した日、終了＝契約解消月の最後の提供日
        $contract = $basis['contract'];

        $builder->addRecord($this->record(12, [
            1  => 'K122',
            2  => '02',
            3  => $serviceYm,
            4  => $municipality,
            5  => $facility->facility_code,
            6  => $certNo,
            7  => $typeCode,
            8  => str_replace('-', '', $basis['start_date']),
            9  => $basis['end_date'] ? str_replace('-', '', $basis['end_date']) : null,
            10 => (int) $detail->total_days,
        ]));

        // 明細情報レコード（03・全11項目）: サービスコードごと
        foreach ($detail->billingDetailLines as $line) {
            $builder->addRecord($this->record(11, [
                1  => 'K122',
                2  => '03',
                3  => $serviceYm,
                4  => $municipality,
                5  => $facility->facility_code,
                6  => $certNo,
                7  => $line->service_code,
                8  => (int) $line->units_per_count,
                9  => (int) $line->count,
                10 => (int) $line->total_units,
            ]));
        }

        // 集計情報レコード（04・全33項目）
        $builder->addRecord($this->record(33, [
            1  => 'K122',
            2  => '04',
            3  => $serviceYm,
            4  => $municipality,
            5  => $facility->facility_code,
            6  => $certNo,
            7  => $typeCode,
            8  => '1', // 集計欄分類番号
            9  => (int) $detail->total_days,
            10 => (int) $detail->total_units,
            11 => (int) round(((float) $detail->unit_price_yen) * 1000), // 単位数単価: 整数2桁+小数3桁（10円→10000）
            12 => '0', // 給付率（平成24年4月以降は0）
            13 => (int) $detail->total_amount,
            14 => (int) floor($detail->total_amount / 10),  // 1割相当額
            15 => (int) $detail->copayment_amount,          // 利用者負担額②
            16 => (int) $detail->copayment_cap_applied,     // 上限月額調整
            20 => $capManaged ? (int) $detail->cap_result_amount : null,
            21 => $decided,
            22 => (int) $detail->insurance_amount,
        ]));

        // 契約情報レコード（05・全11項目）: 決定サービスコードごとにサービス提供月の最新の契約内容（全項目必須）
        $builder->addRecord($this->record(11, [
            1  => 'K122',
            2  => '05',
            3  => $serviceYm,
            4  => $municipality,
            5  => $facility->facility_code,
            6  => $certNo,
            7  => $basis['decision_service_code'],
            8  => $contract['contracted_amount'] * 100, // 契約支給量: 整数3桁+小数2桁（12日→1200）
            9  => str_replace('-', '', $contract['start']),
            10 => $contract['end'] ? str_replace('-', '', $contract['end']) : null,
            11 => $contract['record_number'],
        ]));
    }

    // ── K611 実績記録票 ──

    private function addPerformanceRecords($builder, BillingDetail $detail, Facility $facility, string $serviceYm, string $yearMonth): void
    {
        $cert     = $this->cert($detail);
        $formType = self::FORM_TYPE_CODES[$detail->service_type] ?? '';
        $houday   = $formType === '0501';

        // 加算ごとの記載項目・集計方法（PerformanceRecordMap）。判定できない加算・実施記録のない加算は出力しない
        $map = app(PerformanceRecordMap::class);
        $issues = $map->issues($detail, $yearMonth);
        if ($issues !== []) {
            IssueCatalog::raise($issues[0]['code'], $issues[0]['values'] + ['month' => $yearMonth]);
        }
        $record = $map->build($detail, $yearMonth, $formType);

        // 日単位にまとめる（daily_service_records はサービスコード単位のため usage_record でグループ化）
        $byUsage = $detail->dailyServiceRecords
            ->filter(fn ($r) => $r->usageRecord !== null)
            ->groupBy('usage_record_id')
            ->sortBy(fn ($rows) => $rows->first()->usageRecord->date);

        $totalHours = 0.0;
        $dailyRows  = [];

        foreach ($byUsage as $usageId => $rows) {
            $usage    = $rows->first()->usageRecord;
            $isAbsent = $usage->status === 'absent_notice';
            $snapshot = $rows->first(fn ($r) => $r->calculation_snapshot !== null)?->calculation_snapshot;
            $hours    = $isAbsent ? null : round(($snapshot['base_minutes'] ?? app(BillingTimeAssessment::class)->assess($usage, $detail->service_type)['base_minutes']) / 60, 2);
            $items    = $record['days'][$usageId] ?? [];

            if (!$isAbsent) {
                $totalHours += $hours ?? 0;
            }

            // 明細情報レコード（02・全113項目）。0301・0501 で「空白（不要）」の項目は設定しない（対応表(6)）
            $dailyRows[] = $this->record(113, [
                1   => 'K611',
                2   => '02',
                3   => $serviceYm,
                4   => $cert['municipality_code'],
                5   => $facility->facility_code,
                6   => $cert['certificate_number'],
                7   => $formType,
                9   => (int) $usage->date->format('j'),
                14  => $isAbsent ? null : NhifExchangeFileBuilder::hhmm($usage->check_in_time),
                15  => $isAbsent ? null : NhifExchangeFileBuilder::hhmm($usage->check_out_time),
                16  => $hours !== null ? NhifExchangeFileBuilder::scaled($hours, 2) : null,
                // 提供形態: 1=授業終了後, 2=休業日（0501のみ）
                34  => $isAbsent || !$houday ? null : ((\App\Services\SchoolDayCalendar::value($usage->facility_id, $usage->child_id, $usage->date->format('Y-m-d'))) ? '1' : '2'),
            ] + $items);
        }

        // 基本情報レコード（01・全172項目）。算定日数(37)・施設種類(111)は 0301・0501 で「空白（不要）」（対応表(5)）
        $builder->addRecord($this->record(172, [
            1   => 'K611',
            2   => '01',
            3   => $serviceYm,
            4   => $cert['municipality_code'],
            5   => $facility->facility_code,
            6   => $cert['certificate_number'],
            7   => $formType,
            19  => NhifExchangeFileBuilder::scaled($totalHours, 2), // 算定時間数計
        ] + $record['totals']));

        foreach ($dailyRows as $row) {
            $builder->addRecord($row);
        }
    }

    // ── K411 上限管理結果票 ──

    private function addCapManagementRecords($builder, CopaymentCapManagement $mgmt, Facility $facility, string $serviceYm, string $category, array $content): void
    {
        // 基本情報レコード（01・全14項目）
        $builder->addRecord($this->record(14, [
            1  => 'K411',
            2  => '01',
            3  => $serviceYm,
            4  => $category, // 作成区分: 1=新規 2=修正 3=取消（Nhif\CapResultRevision）
            5  => $content['municipality_code'],
            6  => $facility->facility_code,
            7  => $content['certificate_number'],
            8  => $content['guardian_kana'],
            9  => $content['child_kana'],
            10 => $content['cap_amount'],
            11 => $content['result'],
            12 => $content['total_amount'],
            13 => $content['copayment_amount'],
            14 => $content['adjusted_amount'],
        ]));

        // 取消は基本情報レコードのみ（事業所編 2.1.3.4 (7)③）
        if ($category === \App\Services\Billing\Nhif\CapResultRevision::CANCEL) {
            return;
        }

        // 明細情報レコード（02・全11項目）: 事業所ごと
        foreach ($content['details'] as $index => $capDetail) {
            $builder->addRecord($this->record(11, [
                1  => 'K411',
                2  => '02',
                3  => $serviceYm,
                4  => $content['municipality_code'],
                5  => $facility->facility_code,
                6  => $content['certificate_number'],
                7  => $index + 1,
                8  => $capDetail['facility_code'],
                9  => $capDetail['total_amount'],
                10 => $capDetail['copayment_amount'],
                11 => $capDetail['adjusted_amount'],
            ]));
        }
    }

    private function loadBases(BillingPeriod $period): void
    {
        $resolver = app(NhifClaimBasis::class);
        $this->bases = [];
        foreach ($period->billingDetails as $detail) {
            $detail->setRelation('billingPeriod', $period);
            $basis = $resolver->forExport($detail);
            if ($basis['issues']) {
                IssueCatalog::raise($basis['issues'][0]['code'], $basis['issues'][0]['values']);
            }
            $this->bases[$detail->id] = $basis;
        }
    }

    /** @return array{id:?int,certificate_number:?string,municipality_code:?string} */
    private function cert(BillingDetail $detail): array
    {
        return $this->bases[$detail->id]['certificate'];
    }

    /** 上限額管理結果票の受給者証: 同じ月の明細と同じ証、明細がなければサービス提供月に有効な証。 */
    private function capCertificate(CopaymentCapManagement $mgmt, Facility $facility, string $yearMonth): \App\Models\RecipientCertificate
    {
        $billed = BillingDetail::where('child_id', $mgmt->child_id)
            ->whereHas('billingPeriod', fn ($q) => $q->where('facility_id', $facility->id)->where('year_month', $yearMonth))
            ->value('recipient_certificate_id');
        $cert = \App\Services\RecipientCertificateSelection::forMonth($mgmt->child->recipientCertificates, $yearMonth, $billed);
        if (!$cert) {
            IssueCatalog::raise('certificate_unlinked', ['month' => $yearMonth]);
        }

        return $cert;
    }

    /**
     * 項目番号→値のマップから固定項目数のレコード配列（1始まり→0始まり）を作る
     *
     * @param array<int, string|int|null> $values
     * @return array<int, string|null>
     */
    private function record(int $itemCount, array $values): array
    {
        $fields = array_fill(0, $itemCount, null);
        foreach ($values as $itemNo => $value) {
            $fields[$itemNo - 1] = $value === null ? null : (string) $value;
        }

        return $fields;
    }

    /**
     * 決定利用者負担額（上限額管理を行った場合は管理結果額）
     */
    private function decidedCopayment(BillingDetail $detail): int
    {
        return (int) ($detail->cap_result_amount ?? $detail->copayment_cap_applied);
    }

    /**
     * 算定時間数（時間）: 個別支援計画の計画時間を優先し、なければ実利用時間
     */
    private function calculatedHours(?int $plannedMinutes, $usage): ?float
    {
        if ($plannedMinutes) {
            return round($plannedMinutes / 60, 2);
        }

        if ($usage->check_in_time && $usage->check_out_time) {
            $minutes = Carbon::parse($usage->check_in_time)->diffInMinutes(Carbon::parse($usage->check_out_time), true);

            return round($minutes / 60, 2);
        }

        return null;
    }

    /**
     * 延長支援加算の区分（1: 30分〜1時間未満等 / 2: 1時間以上2時間未満 / 3: 2時間以上）
     */
    private function capDetailFacilityCode($capDetail, Facility $managingFacility): string
    {
        if ($capDetail->is_managing_facility) {
            return $managingFacility->facility_code ?? '';
        }

        if ($capDetail->billable_facility_type === ExternalFacility::class) {
            return ExternalFacility::find($capDetail->billable_facility_id)?->facility_number ?? '';
        }

        if ($capDetail->billable_facility_type === Facility::class) {
            return Facility::find($capDetail->billable_facility_id)?->facility_code ?? '';
        }

        return '';
    }

    /**
     * 処理対象年月＝サービス提供月の翌月（提出月）
     */
    private function processingYm(string $yearMonth): string
    {
        return Carbon::createFromFormat('Y-m', $yearMonth)->addMonth()->format('Ym');
    }

    /**
     * ファイル保存。ファイル名は仕様（英字始まり8桁以内+.CSV）に従い、
     * 事業所間の衝突を避けるため事業所番号のサブディレクトリに置く。
     */
    private function store(Facility $facility, string $dataType, string $serviceYm, NhifExchangeFileBuilder $builder): string
    {
        $fileName = $dataType . substr($serviceYm, 2) . '.CSV'; // 例: データ種別K11+提供年月202607 → K112607.CSV
        $dir      = 'billing_csv/' . ($facility->facility_code ?: 'F' . $facility->id);
        if ($this->inspection) $dir = 'nhif-drafts/'.\Illuminate\Support\Str::uuid();
        $filePath = "{$dir}/{$fileName}";

        Storage::disk('local')->put($filePath, $builder->render());

        return $filePath;
    }
}
