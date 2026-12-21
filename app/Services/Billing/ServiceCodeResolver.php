<?php

namespace App\Services\Billing;

use App\Models\Facility;
use App\Models\FacilityServiceSetting;
use App\Models\ServiceCodeMaster;
use App\Models\UsageRecord;
use App\Services\TransportEvidence;
use Illuminate\Support\Collection;

/**
 * サービス種別・学校日/休業日・時間帯からサービスコードを特定
 */
class ServiceCodeResolver
{
    /**
     * 基本サービスコードを特定
     */
    public function resolveBaseCode(
        string $serviceType,
        bool $isSchoolDay,
        ?string $checkInTime,
        ?string $checkOutTime,
        string $yearMonth,
        ?int $capacityPerDay = null,
        ?int $plannedMinutes = null,
        ?array $rules = null
    ): ServiceCodeMaster {
        if ($plannedMinutes === null || $plannedMinutes <= 0) {
            throw new \App\Exceptions\BaseCodeResolutionException('planned_time_missing', \App\Services\Billing\BillingGuide::text('php_f96faba2bf'));
        }

        $query = ServiceCodeMaster::forServiceType($serviceType)
            ->ofCategory('base')
            ->validAt($yearMonth);

        // 学校日/休業日の条件で絞り込み
        $dayType = $isSchoolDay ? 'school_day' : 'holiday';

        $codes = $query->get()->reject(BillingReductionClaimCode::variant(...));
        if ($codes->isEmpty()) {
            $exists = ServiceCodeMaster::forServiceType($serviceType)->ofCategory('base')->exists();
            throw new \App\Exceptions\BaseCodeResolutionException(
                $exists ? 'base_code_period_mismatch' : 'base_code_missing',
                $exists ? \App\Services\Billing\BillingGuide::text('php_07662878f3') : \App\Services\Billing\BillingGuide::text('php_ca6fecfe40')
            );
        }

        // R6改定: 個別支援計画に定めた支援時間から時間区分を算出
        $rules ??= config('billing_rules.defaults');
        $plannedMinutes=min($plannedMinutes,$serviceType==='houday'&&$isSchoolDay?$rules['school_max_minutes']:$rules['holiday_max_minutes']);
        $timeCategory = $this->resolveTimeCategory($plannedMinutes,$rules);

        // 条件JSONからマッチするものを探す
        $matches = $codes->filter(function ($code) use ($dayType, $checkInTime, $checkOutTime, $capacityPerDay, $timeCategory, $plannedMinutes) {
            $conditions = $code->conditions ?? [];

            // day_type条件のチェック
            if (isset($conditions['day_type']) && $conditions['day_type'] !== $dayType) {
                return false;
            }

            // 時間区分条件のチェック（R6改定: 計画上の支援時間で判定）
            if (isset($conditions['time_category'])) {
                if ($timeCategory === null || (int) $conditions['time_category'] !== $timeCategory) {
                    return false;
                }
            }

            if ($capacityPerDay === null && (isset($conditions['max_capacity']) || isset($conditions['min_capacity']))) {
                return false;
            }

            // 定員条件のチェック
            if ($capacityPerDay !== null) {
                if (isset($conditions['max_capacity']) && $capacityPerDay > $conditions['max_capacity']) {
                    return false;
                }
                if (isset($conditions['min_capacity']) && $capacityPerDay < $conditions['min_capacity']) {
                    return false;
                }
            }

            // 時間帯条件のチェック（設定があれば）
            if (isset($conditions['min_hours'])) {
                $duration = $plannedMinutes / 60;
                if ($duration < $conditions['min_hours']) {
                    return false;
                }
            }

            if (isset($conditions['max_hours'])) {
                $duration = $plannedMinutes / 60;
                if ($duration > $conditions['max_hours']) {
                    return false;
                }
            }

            return true;
        });

        if ($matches->count() !== 1) {
            throw new \App\Exceptions\BaseCodeResolutionException(
                $matches->isEmpty() ? 'base_code_conditions_mismatch' : 'base_code_ambiguous',
                $matches->isEmpty() ? \App\Services\Billing\BillingGuide::text('php_851a3f1c23')
                    : \App\Services\Billing\BillingGuide::text('php_30e0f7e198')
            );
        }
        return $matches->first();
    }

    /**
     * 利用記録に適用可能な加算コードを特定
     */
    public function resolveAdditions(
        UsageRecord $record,
        Facility $facility,
        string $yearMonth
    ): Collection {
        $additions = collect();
        if(!$record->billing_target)return $additions;
        $type=\App\Services\ChildServiceType::forDate($facility->id,$record->child_id,$record->date->format('Y-m-d'))['type'];

        // 事業所で有効な加算コードを取得
        $enabledCodes = $this->getActiveCodesForFacility($facility->id, $record->date->format('Y-m-d'))
            ->where('category', 'addition')->where('service_type',$type);

        $assessment=null;
        foreach ($enabledCodes as $code) {
            if (ProfessionalSupportBilling::currentCode($code)
                || ($yearMonth >= '2026-04' && ProfessionalSupportBilling::legacyCode($code))) {
                continue;
            }
            $mapping=$code->calculation_rule??[];
            if(self::isExtensionCode($code)){
                if($record->status!=='attended'||!($record->billing_context['extension_requested']??false))continue;
                $assessment??=app(BillingTimeAssessment::class)->assess($record,$type);
                $tier=$mapping['extension_tier']??$code->conditions['extension_tier']??null;
                $band=$mapping['band']??$code->conditions['extension_band']??'ordinary';
                if($tier===$assessment['extension_tier']&&$band===$assessment['band'])$additions->push($code);
                continue;
            }
            if ($this->isAdditionApplicable($code, $record)) {
                $additions->push($code);
            }
        }

        if($record->status==='attended'&&($record->billing_context['extension_requested']??false)){
            $assessment??=app(BillingTimeAssessment::class)->assess($record,$type);
            $matches=$additions->filter(fn($code)=>isset($code->calculation_rule['extension_tier'])||isset($code->conditions['extension_tier']));
            if($matches->count()!==1)throw new \App\Exceptions\BaseCodeResolutionException('extension_code_unresolved',\App\Services\Billing\BillingGuide::text('php_4b50942818'));
        }
        return $additions;
    }

    public static function isExtensionCode(?ServiceCodeMaster $code): bool
    {
        return $code !== null && (isset($code->calculation_rule['extension_tier']) || isset($code->conditions['extension_tier'])
            || isset($code->conditions['extension_after']) || str_contains($code->service_name, '延長支援'));
    }

    public function limitedAdditions(UsageRecord $record,Facility $facility,string $month,array &$counts): Collection {
        return $this->resolveAdditions($record,$facility,$month)->filter(function($code)use(&$counts){
            $limit=$code->conditions['monthly_limit']??null;
            if($limit!==null&&($counts[$code->service_code]??0)>=(int)$limit)return false;
            $counts[$code->service_code]=($counts[$code->service_code]??0)+1;return true;
        })->values();
    }

    /**
     * 事業所に有効なサービスコード一覧を取得
     */
    public function getActiveCodesForFacility(int $facilityId, string $yearMonth): Collection
    {
        $settings=FacilityServiceSetting::enabledForDate($facilityId,$yearMonth)->keyBy('service_code_master_id');
        return ServiceCodeMaster::validAt($yearMonth)
            ->whereIn('id',$settings->keys())
            ->get()->each(fn($code)=>$code->setAttribute('calculation_rule',$settings->get($code->id)?->calculation_rule));
    }

    /**
     * 減算コードを特定
     */
    public function resolveSubtractions(
        Facility $facility,
        string $yearMonth
    ): Collection {
        return $this->getActiveCodesForFacility($facility->id, $yearMonth)
            ->where('category', 'subtraction');
    }

    /**
     * 加算の適用判定
     */
    private function isAdditionApplicable(ServiceCodeMaster $code, UsageRecord $record): bool
    {
        $conditions = $code->conditions ?? [];

        // 率ベース加算（処遇改善加算等）は日次ではなく月次で別計算
        if (!empty($conditions['rate_based'])) {
            return false;
        }

        // 欠席時対応加算: 連絡ありの欠席のみ
        if (isset($conditions['absent_with_notice']) && $conditions['absent_with_notice']) {
            return app(AbsenceBillingEligibility::class)->allows($record);
        }

        // 欠席時対応加算以外の加算は出席日のみ算定（欠席日への算定は過請求となる）
        if ($record->status !== 'attended') {
            return false;
        }

        // 送迎加算: 送迎実施の場合に適用
        $direction = TransportEvidence::additionDirection($code);
        if ($direction !== null) {
            return TransportEvidence::performed($record, $direction);
        }

        // A service setting is not proof that an individual intervention occurred.
        if (Nhif\DailyAdditionEvidence::verified($code,$record)) return true;
        return self::dailyFacilityCode($code);
    }

    public static function dailyFacilityCode(ServiceCodeMaster $code): bool
    {
        // Only explicitly reviewed facility-wide settings qualify, never a bare name.
        $rule = $code->calculation_rule ?? [];
        return ($rule['scope']??null)==='facility_daily' && filled($rule['notification_reference']??null)
            && preg_match('/児童指導員等加配加算|専門的支援体制加算|福祉専門職員配置等加算/u',$code->service_name)===1
            && app(Nhif\PerformanceRecordMap::class)->classify($code,Nhif\PerformanceRecordMap::FORM_TYPES[$code->service_type]??'')['kind']==='facility';
    }

    /**
     * 計画上の支援時間（分）から R6 の時間区分を算出
     *
     *   区分1: 30分以上1時間30分以下
     *   区分2: 1時間30分超3時間以下
     *   区分3: 3時間超5時間以下（休業日・児童発達支援）
     *   30分未満は原則算定不可（市町村が認めた場合を除く）→ null
     */
    private function resolveTimeCategory(?int $plannedMinutes,array $rules): ?int
    {
        if ($plannedMinutes === null) {
            return null;
        }

        return match (true) {
            $plannedMinutes < $rules['minimum_base_minutes']   => null,
            $plannedMinutes <= $rules['category_one_max']  => 1,
            $plannedMinutes <= $rules['category_two_max'] => 2,
            $plannedMinutes <= $rules['holiday_max_minutes'] => 3,
            default                => 3, // 5時間超は区分3＋延長支援加算で対応
        };
    }

    /**
     * 来所・退所時間から利用時間（時間単位）を計算
     */
    private function calculateDurationHours(string $checkIn, string $checkOut): float
    {
        $in  = strtotime($checkIn);
        $out = strtotime($checkOut);

        if ($out <= $in) {
            return 0;
        }

        return ($out - $in) / 3600;
    }
}
