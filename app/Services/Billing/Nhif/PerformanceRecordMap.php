<?php

namespace App\Services\Billing\Nhif;

use App\Models\BillingDetail;
use App\Models\ServiceCodeMaster;
use App\Services\Billing\ProfessionalSupportBilling;
use App\Services\Billing\ServiceCodeResolver;
use App\Services\TransportEvidence;

/**
 * 請求する基本報酬・加算・減算と、サービス提供実績記録票（K611）の項目との対応。
 *
 * 根拠: インタフェース仕様書 事業所編 2.1.3.6 サービス提供実績記録票情報
 *   (2) 基本情報レコード・(3) 明細情報レコードの項目定義と、
 *   (5)(6) 入力必須項目と様式の対応表【サービス提供年月：令和6年4月以降】の 0301（児発）・0501（放デイ）列。
 *   令和7年10月版・令和8年4月13日事務連絡でも障害児の K611 に変更なし（docs/nhif-spec-mapping.md 3章）。
 *
 * 加算の種類はサービスコード表の略称（取込時の名称）と、算定エンジンが使う条件から判定する。
 * 判定できない名称・記載方法が仕様で確認できないもの・日ごとの実施記録がないのに算定されたものは、出力しない。
 */
class PerformanceRecordMap
{
    /** この対応表を使えるサービス提供年月の始まり（令和6年4月以降の対応表） */
    public const FROM = '2024-04';

    /**
     * aggregate（集計方法）:
     *   day      … 算定した日に明細へ印（1・区分コード）。基本情報の回数＝印のある日数＝明細書の回数
     *   one_way  … 送迎。往・復を日ごとに設定。基本情報の回数＝往と復の合計（片道回数）＝明細書の回数
     *   count    … 日ごとに回数を設定。基本情報の回数＝日ごとの回数の合計＝明細書の回数
     *   status   … 明細の「サービス提供の状況」に設定。基本情報に回数欄なし
     *   none     … 実績記録票に記載欄がない（reason に根拠）
     * evidence（算定の根拠となる記録）:
     *   true  … 算定エンジンが日ごとの記録から算定する、または事業所全体に毎日算定する体制加算・月単位の計算
     *   false … 児童ごと・実施日ごとの記録が必要だが、現在のアプリにその記録欄がない（算定すると毎日自動で付く）
     */
    private const KINDS = [
        'base' => ['label' => '基本報酬', 'aggregate' => 'base'],
        'transport' => ['label' => '送迎加算', 'aggregate' => 'one_way', 'detail' => [21, 22], 'base' => 34],
        'extension' => ['label' => '延長支援加算', 'aggregate' => 'day', 'detail' => 111, 'base' => 170],
        'absence' => ['label' => '欠席時対応加算', 'aggregate' => 'status', 'detail' => 36, 'value' => '8'],
        'professional_support' => ['label' => '専門的支援実施加算', 'aggregate' => 'day', 'detail' => 101, 'value' => '1', 'base' => 161],
        'family_support' => ['label' => '家族支援加算', 'aggregate' => 'day', 'detail' => 78, 'base' => 121, 'evidence' => false],
        'medical_coordination' => ['label' => '医療連携体制加算', 'aggregate' => 'day', 'detail' => 74, 'base' => 117, 'evidence' => false],
        'bathing' => ['label' => '入浴支援加算', 'aggregate' => 'day', 'detail' => 99, 'value' => '1', 'base' => 159, 'evidence' => false],
        'commute_independence' => ['label' => '通所自立支援加算', 'aggregate' => 'count', 'detail' => 102, 'base' => 162, 'forms' => ['0501'], 'evidence' => false],
        'parenting_support' => ['label' => '子育てサポート加算', 'aggregate' => 'day', 'detail' => 103, 'value' => '1', 'base' => 163, 'evidence' => false],
        'independence_support' => ['label' => '自立サポート加算', 'aggregate' => 'day', 'detail' => 113, 'value' => '1', 'base' => 172, 'forms' => ['0501'], 'evidence' => false],
        'meal' => ['label' => '食事提供加算', 'aggregate' => 'day', 'detail' => 32, 'value' => '1', 'base' => 45, 'forms' => ['0301'], 'evidence' => false],
        // 基本情報 156「集中的支援加算 支援開始日」が必要だが、支援開始日の記録欄がない
        'intensive_support' => ['label' => '集中的支援加算', 'aggregate' => 'day', 'detail' => 107, 'value' => '1', 'base' => 167, 'evidence' => false, 'unsupported' => 'nhif_record_start_date_missing'],
        // 基本情報 140・141（移行日・移行後算定日）が必要だが、記録欄がない
        'transition_support' => ['label' => '保育・教育等移行支援加算', 'aggregate' => 'none', 'evidence' => false, 'unsupported' => 'nhif_record_transition_dates_missing'],
        'facility' => ['label' => '体制加算', 'aggregate' => 'none', 'reason' => '事業所の体制に対する加算で、0301・0501の実績記録票に記載項目がない'],
        'rate' => ['label' => '処遇改善加算', 'aggregate' => 'none', 'reason' => '総単位数に対する割合で算定し、実績記録票に記載項目がない'],
        'reduction' => ['label' => '減算', 'aggregate' => 'none', 'reason' => '実績記録票に記載項目がない（基本報酬のサービスコードまたは月単位の減算で明細書に表す）'],
        'child_specific' => ['label' => '児童ごとの加算', 'aggregate' => 'none', 'evidence' => false, 'reason' => '0301・0501の実績記録票に記載項目がない（強度行動障害児支援加算（支援実施時）106・166は0601・0701のみ）'],
        'coordination' => ['label' => '連携加算', 'aggregate' => 'none', 'evidence' => false, 'reason' => '実績記録票に記載項目がない'],
        'cap_management' => ['label' => '上限額管理加算', 'aggregate' => 'none', 'evidence' => false, 'reason' => '実績記録票に記載項目がない'],
    ];

    /** 名称（略称の先頭のサービス名を除いたもの）による判定。上から順に最初に一致したもの */
    private const NAME_RULES = [
        'transport' => '/送迎加算/u',
        'absence' => '/欠席時対応加算/u',
        'family_support' => '/家族支援加算|家庭連携加算|事業所内相談支援加算/u',
        'medical_coordination' => '/医療連携体制加算/u',
        'bathing' => '/入浴支援加算/u',
        'commute_independence' => '/通所自立支援加算/u',
        'parenting_support' => '/子育てサポート加算/u',
        'intensive_support' => '/集中的支援加算/u',
        'independence_support' => '/自立サポート加算/u',
        'meal' => '/食事提供加算/u',
        'transition_support' => '/保育・?教育等移行支援加算/u',
        'rate' => '/処遇改善加算/u',
        'facility' => '/児童指導員等加配加算|専門的支援体制加算|看護職員加配加算|福祉専門職員配置等加算|共生型サービス体制強化加算|中核機能強化(事業所)?加算|栄養士配置加算/u',
        'child_specific' => '/個別サポート加算|強度行動障害児支援加算|人工内耳装用児支援加算|視覚聴覚言語機能障害児支援加算|共生型サービス医療的ケア児支援加算/u',
        'coordination' => '/関係機関連携加算|事業所間連携加算/u',
        'cap_management' => '/上限額管理加算/u',
        'reduction' => '/減算$/u',
    ];

    /** 家族支援加算の区分（サービスコード表 Ⅰ１〜Ⅰ４＝（Ⅰ）イ〜ニ、Ⅱ１・Ⅱ２＝（Ⅱ）イ・ロ）→ 明細 78 の設定値 */
    private const FAMILY_SUPPORT_CODES = ['Ⅰ1' => '1', 'Ⅰ2' => '2', 'Ⅰ3' => '3', 'Ⅰ4' => '4', 'Ⅱ1' => '5', 'Ⅱ2' => '6'];

    /** 医療連携体制加算の区分 → 明細 74 の設定値（令和3年4月以降、（Ⅵ）の設定値はない） */
    private const MEDICAL_CODES = ['Ⅰ' => '1', 'Ⅱ' => '2', 'Ⅲ' => '3', 'Ⅳ' => '4', 'Ⅴ' => '5', 'Ⅶ' => '7'];

    /** 様式種別番号（事業所編 2.1.3.6(4): 児発=0301, 放デイ=0501） */
    public const FORM_TYPES = ['jidou' => '0301', 'houday' => '0501'];

    /** 請求ボード・出力前の確認用。明細の加算ごとの問題をまとめて返す */
    public function issues(BillingDetail $detail, string $yearMonth): array
    {
        $detail->loadMissing(['dailyServiceRecords.usageRecord', 'dailyServiceRecords.serviceCodeMaster', 'billingDetailLines.serviceCodeMaster']);
        $form = self::FORM_TYPES[$detail->service_type] ?? '';
        $built = $this->build($detail, $yearMonth, $form);
        return $this->unique(array_merge($built['issues'], $yearMonth < self::FROM ? [] : $this->lineIssues($detail, $form)));
    }

    /**
     * サービスコードの種類を判定する。
     *
     * @return array{kind: ?string, label: string, aggregate: ?string, evidence: bool, value: ?string, issue: ?string, reason: ?string, detail: int|array|null, base: ?int}
     */
    public function classify(?ServiceCodeMaster $master, string $formType): array
    {
        $kind = $this->kindOf($master);
        if ($kind === null) {
            return ['kind' => null, 'label' => (string) $master?->service_name, 'aggregate' => null, 'evidence' => false,
                'value' => null, 'issue' => 'nhif_record_item_unknown', 'reason' => null, 'detail' => null, 'base' => null];
        }
        $def = self::KINDS[$kind];
        $issue = null;
        $value = $def['value'] ?? null;
        if (isset($def['forms']) && !in_array($formType, $def['forms'], true)) {
            $issue = 'nhif_record_item_unsupported';
        } elseif (isset($def['unsupported'])) {
            $issue = 'nhif_record_item_unsupported';
        } elseif ($kind === 'family_support') {
            $value = self::FAMILY_SUPPORT_CODES[$this->tier($master)] ?? null;
            $issue = $value === null ? 'nhif_record_item_unsupported' : null;
        } elseif ($kind === 'medical_coordination') {
            preg_match('/医療連携体制加算(Ⅰ|Ⅱ|Ⅲ|Ⅳ|Ⅴ|Ⅵ|Ⅶ)/u', $this->name($master), $m);
            $value = self::MEDICAL_CODES[$m[1] ?? ''] ?? null;
            $issue = $value === null ? 'nhif_record_item_unsupported' : null;
        }

        return [
            'kind' => $kind,
            'label' => $def['label'],
            'aggregate' => $def['aggregate'],
            'evidence' => $this->hasEvidence($kind, $master),
            'value' => $value,
            'issue' => $issue,
            'reason' => $def['reason'] ?? null,
            'detail' => $def['detail'] ?? null,
            'base' => $def['base'] ?? null,
        ];
    }

    /**
     * 明細の算定結果から、実績記録票の日ごとの加算欄と基本情報の回数を作る。
     *
     * 日ごとの値は算定した日別サービス実績（daily_service_records）から作る。明細書の明細情報（billing_detail_lines）は
     * 同じ日別サービス実績を集計したものなので、加算ごとに集計方法に応じて回数を照合する。
     *
     * @return array{days: array<int, array<int, string|int>>, totals: array<int, int>, issues: list<array{code: string, values: array}>}
     */
    public function build(BillingDetail $detail, string $yearMonth, string $formType): array
    {
        $issues = [];
        if ($yearMonth < self::FROM) {
            return ['days' => [], 'totals' => [], 'issues' => [['code' => 'nhif_record_spec_unavailable', 'values' => ['month' => $yearMonth]]]];
        }

        // Keep unassessed settings visible even when the calculator correctly omitted the charge.
        if ($detail->exists && !in_array($detail->status,NhifClaimBasis::LOCKED_STATUSES,true)) {
            $resolver = app(ServiceCodeResolver::class);
            $usages = $detail->dailyServiceRecords->pluck('usageRecord')->filter()->unique('id');
            foreach ($usages as $usage) {
                $date = $usage->date->format('Y-m-d');
                $active = $resolver->getActiveCodesForFacility($usage->facility_id,$date);
                foreach ($active->where('category','addition')->where('service_type',$detail->service_type) as $master) {
                    $class = $this->classify($master,$formType);
                    if (in_array($class['kind'],['transport','absence','extension','professional_support','rate'],true) && $class['evidence']) continue;
                    if ($yearMonth >= '2026-04' && ProfessionalSupportBilling::legacyCode($master)) continue;
                    if (ServiceCodeResolver::dailyFacilityCode($master) || DailyAdditionEvidence::verified($master,$usage)) continue;
                    $issues[] = ['code'=>$class['issue']??'nhif_addition_without_evidence',
                        'values'=>['addition'=>$master->service_name,'date'=>$date]];
                }
            }
        }
        $days = [];
        $counted = [];
        foreach ($detail->dailyServiceRecords->filter(fn ($r) => $r->usageRecord !== null) as $record) {
            $class = $this->classify($record->serviceCodeMaster, $formType);
            if ($record->serviceCodeMaster?->service_code === '635705' && DailyAdditionEvidence::verified($record->serviceCodeMaster,$record->usageRecord)) {
                $class = ['kind'=>'child_specific','aggregate'=>'none','evidence'=>true,'issue'=>null];
            }
            $key = $class['kind'] ?? 'unknown';
            $usageId = (int) $record->usage_record_id;
            $date = $record->usageRecord->date->format('Y-m-d');
            if ($class['issue'] !== null) {
                $issues[] = ['code' => $class['issue'], 'values' => ['addition' => $class['label'], 'date' => $date]];
                continue;
            }
            if (!$class['evidence']) {
                $issues[] = ['code' => 'nhif_addition_without_evidence', 'values' => ['addition' => $class['label'], 'date' => $date]];
                continue;
            }
            $counted[$key] = ($counted[$key] ?? 0) + 1;
            $day = &$days[$usageId];
            $day ??= [];
            switch ($class['aggregate']) {
                case 'one_way':
                    $direction = TransportEvidence::additionDirection($record->serviceCodeMaster);
                    $item = $direction === 'pickup' ? 21 : 22;
                    if (isset($day[$item])) {
                        $issues[] = ['code' => 'nhif_record_day_conflict', 'values' => ['addition' => $class['label'], 'date' => $date]];
                    }
                    $day[$item] = 1;
                    break;
                case 'count':
                    $day[$class['detail']] = (int) ($day[$class['detail']] ?? 0) + 1;
                    break;
                case 'day':
                case 'status':
                    $value = $key === 'extension' ? self::extensionTier($record) : $class['value'];
                    if (isset($day[$class['detail']])) {
                        $issues[] = ['code' => 'nhif_record_day_conflict', 'values' => ['addition' => $class['label'], 'date' => $date]];
                    }
                    $day[$class['detail']] = $value;
                    break;
            }
            unset($day);
        }

        // 基本情報の回数（集計方法ごと）
        $totals = [];
        foreach (self::KINDS as $kind => $def) {
            if (!isset($def['base']) || $def['aggregate'] === 'none') {
                continue;
            }
            $total = 0;
            foreach ($days as $day) {
                $total += match ($def['aggregate']) {
                    'one_way' => (int) isset($day[21]) + (int) isset($day[22]),
                    'count' => (int) ($day[$def['detail']] ?? 0),
                    default => (int) isset($day[$def['detail']]),
                };
            }
            if ($total > 0) {
                $totals[$def['base']] = $total;
            }
            // 明細書の回数（同じ種類のサービスコードの回数の合計）と照合
            if ($total !== ($counted[$kind] ?? 0)) {
                $issues[] = ['code' => 'nhif_record_count_mismatch', 'values' => ['addition' => $def['label'], 'month' => $yearMonth]];
            }
        }

        return ['days' => $days, 'totals' => $totals, 'issues' => $this->unique($issues)];
    }

    /** 明細書の明細情報に、日別の記録から作られていない加算（月単位の行）を含めて、種類が判定できるか確認する */
    public function lineIssues(BillingDetail $detail, string $formType): array
    {
        $issues = [];
        $daily = $detail->dailyServiceRecords->pluck('service_code_master_id')->unique();
        foreach ($detail->billingDetailLines as $line) {
            if ($daily->contains($line->service_code_master_id)) {
                continue;
            }
            $class = $this->classify($line->serviceCodeMaster, $formType);
            if ($class['issue'] !== null) {
                $issues[] = ['code' => $class['issue'], 'values' => ['addition' => $class['label'] ?: $line->service_name, 'date' => '']];
            } elseif (!in_array($class['aggregate'], ['none'], true)) {
                // 実績記録票に記載する加算が、日ごとの記録なしで明細書にだけある
                $issues[] = ['code' => 'nhif_record_count_mismatch', 'values' => ['addition' => $class['label'], 'month' => '']];
            } elseif (!$class['evidence']) {
                $issues[] = ['code' => 'nhif_addition_without_evidence', 'values' => ['addition' => $class['label'], 'date' => '']];
            }
        }
        return $this->unique($issues);
    }

    /** @return list<array{kind: string, label: string, aggregate: string, detail: mixed, base: mixed, evidence: bool, reason: ?string}> 対応表（文書・テスト用） */
    public static function table(): array
    {
        $rows = [];
        foreach (self::KINDS as $kind => $def) {
            $rows[] = ['kind' => $kind, 'label' => $def['label'], 'aggregate' => $def['aggregate'], 'detail' => $def['detail'] ?? null,
                'base' => $def['base'] ?? null, 'forms' => $def['forms'] ?? ['0301', '0501'], 'evidence' => $def['evidence'] ?? true,
                'reason' => $def['reason'] ?? null, 'unsupported' => $def['unsupported'] ?? null];
        }
        return $rows;
    }

    public static function extensionTier($dailyRecord): string
    {
        if ($dailyRecord->calculation_snapshot && isset($dailyRecord->calculation_snapshot['extension_tier'])) {
            return match ($dailyRecord->calculation_snapshot['extension_tier']) {'long' => '3', 'standard' => '2', default => '1'};
        }
        $name = mb_convert_kana($dailyRecord->serviceCodeMaster?->service_name ?? '', 'n');
        return str_contains($name, '2時間以上') ? '3' : (str_contains($name, '1時間以上') ? '2' : '1');
    }

    private function kindOf(?ServiceCodeMaster $master): ?string
    {
        if ($master === null) {
            return null;
        }
        if ($master->category === 'base') {
            return 'base';
        }
        if ($master->category === 'subtraction') {
            return 'reduction';
        }
        if ($master->category !== 'addition') {
            return null;
        }
        $conditions = $master->conditions ?? [];
        if (ProfessionalSupportBilling::currentCode($master)) {
            return 'professional_support';
        }
        if (ProfessionalSupportBilling::legacyCode($master)) {
            // 令和3年改定の専門的支援加算（体制。令和6年4月に専門的支援体制加算へ）
            return 'facility';
        }
        if (ServiceCodeResolver::isExtensionCode($master)) {
            return 'extension';
        }
        if (TransportEvidence::additionDirection($master) !== null) {
            return 'transport';
        }
        if (!empty($conditions['absent_with_notice'])) {
            return 'absence';
        }
        if (!empty($conditions['rate_based'])) {
            return 'rate';
        }
        if (!empty($conditions['home_visit']) || !empty($conditions['in_facility_consultation'])) {
            return 'family_support';
        }
        if (in_array($conditions['requires_qualification'] ?? null, ['pt_ot_st', 'child_welfare'], true)) {
            return 'facility';
        }
        $name = $this->name($master);
        foreach (self::NAME_RULES as $kind => $pattern) {
            if (preg_match($pattern, $name)) {
                return $kind;
            }
        }
        return null;
    }

    /** 日ごとの記録から算定されたものか（送迎は方向、欠席時対応は欠席の連絡の条件がないと出席日に毎日付く） */
    private function hasEvidence(string $kind, ?ServiceCodeMaster $master): bool
    {
        return match ($kind) {
            'transport' => TransportEvidence::additionDirection($master) !== null,
            'absence' => !empty($master?->conditions['absent_with_notice']),
            default => self::KINDS[$kind]['evidence'] ?? true,
        };
    }

    private function name(?ServiceCodeMaster $master): string
    {
        $name = mb_convert_kana(preg_replace('/[\s　]+/u', '', (string) $master?->service_name), 'n');
        return preg_replace('/^(基準該当|共生型)?(難|重)?(児発|放デイ|児童発達支援|放課後等デイサービス)/u', '', $name);
    }

    private function tier(?ServiceCodeMaster $master): string
    {
        return preg_match('/家族支援加算(Ⅰ|Ⅱ)([1-4])/u', $this->name($master), $m) ? $m[1].$m[2] : '';
    }

    private function unique(array $issues): array
    {
        $seen = [];
        $out = [];
        foreach ($issues as $issue) {
            $key = $issue['code'].'|'.($issue['values']['addition'] ?? '');
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $issue;
            }
        }
        return $out;
    }
}
