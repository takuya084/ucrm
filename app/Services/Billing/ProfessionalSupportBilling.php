<?php

namespace App\Services\Billing;

use App\Models\{BillingDetail, BillingPeriod, Facility, ProfessionalSupportMonth, ProfessionalSupportPlan, ProfessionalSupportSession, ServiceCodeMaster, Staff, UsageRecord};
use App\Services\ChildServiceType;

final class ProfessionalSupportBilling
{
    public const QUALIFICATIONS = ['pt', 'ot', 'st', 'hoikushi', 'jidou_shidouin', 'shinrishi', 'visual_support'];
    public const DOMAINS = ['health' => '健康・生活', 'motor' => '運動・感覚', 'cognition' => '認知・行動', 'language' => '言語・コミュニケーション', 'social' => '人間関係・社会性'];

    public function __construct(private ServiceCodeResolver $codes, private BillingTimeAssessment $time) {}

    public static function covers(string $month): bool
    {
        return $month >= '2026-04' && $month <= '2027-03';
    }

    public static function limit(string $month, string $type, int $days): ?int
    {
        if (!self::covers($month) || !in_array($type, ['jidou', 'houday'], true)) {
            return null;
        }

        return match (true) {
            $days === 0 => 0,
            $days >= 12 => 6,
            $type === 'houday' && $days < 6 => 2,
            default => 4,
        };
    }

    public static function currentCode(ServiceCodeMaster $code): bool
    {
        $name = preg_replace('/^(児発|児童発達支援|放デイ|放デ|放課後等デイサービス)/u', '',
            preg_replace('/[\s　]+/u', '', $code->service_name));
        return $code->category === 'addition'
            && (in_array($name, ['専門的支援実施加算', '専門的支援実施'], true)
                || ($code->conditions['professional_support_implementation'] ?? false) === true);
    }

    public static function legacyCode(ServiceCodeMaster $code): bool
    {
        return $code->category === 'addition' && $code->service_name === '専門的支援加算'
            && ($code->conditions['requires_qualification'] ?? null) === 'specialist';
    }

    public static function qualifies(int $facility, ?int $staff, array $evidence): bool
    {
        $qualification = $evidence['qualification'] ?? null;
        return $staff !== null && in_array($qualification, self::QUALIFICATIONS, true)
            && filled($evidence['qualification_reference'] ?? null)
            && (!in_array($qualification, ['hoikushi', 'jidou_shidouin'], true) || ($evidence['five_years_verified'] ?? false))
            && Staff::where('facility_id', $facility)->whereKey($staff)
                ->whereHas('qualifications', fn ($query) => $query->where('qualification', $qualification))->exists();
    }

    public static function activePlan(int $supportPlan, string $date): ?ProfessionalSupportPlan
    {
        return ProfessionalSupportPlan::where('support_plan_id', $supportPlan)->where('valid_from', '<=', $date)
            ->orderByDesc('valid_from')->orderByDesc('id')->first();
    }

    public function assess(UsageRecord $usage, ProfessionalSupportSession $session): ?string
    {
        $date = $usage->date->toDateString();
        $record = $session->supportRecord;
        if ($usage->trashed() || $usage->status !== 'attended' || !$usage->billing_target || !$record
            || $record->child_id !== $usage->child_id || $record->usage_record_id !== $usage->id || $record->date->toDateString() !== $date) {
            return 'record';
        }

        $plan = $session->plan;
        $supportPlan = $this->time->plan($usage);
        if (!$plan || !$supportPlan || $supportPlan->id !== $plan->support_plan_id
            || self::activePlan($supportPlan->id, $date)?->id !== $plan->id
            || $plan->valid_to < $date || !isset($plan->evidence['authored_on']) || $plan->evidence['authored_on'] > $plan->explained_on
            || $plan->explained_on > $plan->consented_on || $plan->consented_on > $date
            || empty($plan->evidence['domains']) || blank($plan->evidence['content'] ?? null)) {
            return 'plan';
        }
        if (!self::qualifies($usage->facility_id, $plan->staff_id, $plan->evidence)
            || !self::qualifies($usage->facility_id, $session->staff_id, $session->evidence)) {
            return 'qualification';
        }
        $start = BillingTimeAssessment::minute($session->evidence['start'] ?? null);
        $end = BillingTimeAssessment::minute($session->evidence['end'] ?? null);
        $arrival = BillingTimeAssessment::minute($usage->check_in_time);
        $departure = BillingTimeAssessment::minute($usage->check_out_time);
        if ($start === null || $end === null || $arrival === null || $departure === null
            || $end - $start < 30 || $start < $arrival || $end > $departure || blank($session->evidence['content'] ?? null)) {
            return 'duration';
        }

        if (!in_array($session->evidence['delivery'] ?? null, ['individual', 'small_group', 'combined_groups'], true)
            || ($session->evidence['delivery'] !== 'individual' && !($session->evidence['group_verified'] ?? false))) {
            return 'group';
        }

        return null;
    }

    /** Expected daily charge and issues, computed with the same sources at calculation and confirmation. */
    public function assessMonth(int $facility, string $month, int $child): array
    {
        $usage = UsageRecord::withTrashed()->where('facility_id', $facility)->where('child_id', $child)
            ->where('date', 'like', $month.'%');
        $sessions = ProfessionalSupportSession::whereIn('usage_record_id', (clone $usage)->select('id'))
            ->with(['plan', 'supportRecord'])->get()->keyBy('usage_record_id');
        if ($sessions->isEmpty()) {
            return ['charges' => [], 'issues' => [], 'limits' => []];
        }
        $company = Facility::findOrFail($facility);
        $records = $usage->orderBy('date')->get();
        $typeByUsage = $records->filter(fn ($row) => !$row->trashed() && $row->status === 'attended')
            ->mapWithKeys(fn ($row) => [$row->id => ChildServiceType::forDate($facility, $child, $row->date->toDateString())['type']]);
        $planned = ProfessionalSupportMonth::where(['facility_id' => $facility, 'child_id' => $child, 'month' => $month])->value('planned_days');
        $eligible = $issues = $charges = $limits = [];
        $mixedOrUnknown = $typeByUsage->containsStrict(null) || $typeByUsage->unique()->count() > 1;

        foreach ($records as $row) {
            $session = $sessions->get($row->id);
            if (!$session) {
                continue;
            }
            $date = $row->date->toDateString();
            $reason = !self::covers($month) ? 'rules' : $this->assess($row, $session);
            $type = $typeByUsage->get($row->id);
            $limit = $type ? self::limit($month, $type, $typeByUsage->filter(fn ($value) => $value === $type)->count()) : null;
            if (!$reason && ($mixedOrUnknown || $limit === null)) {
                $reason = 'service';
            }
            if (!$mixedOrUnknown && $limit !== null) {
                $limits[$type] = $limit;
            }
            if (!$reason && ($planned === null || self::limit($month, $type, (int) $planned) !== $limit)) {
                $reason = $planned === null ? 'planned_days' : 'different_limits';
            }
            if ($reason) {
                $issues[$date] = $reason;
                continue;
            }
            $matches = $this->codes->getActiveCodesForFacility($company->id, $date)
                ->filter(fn ($code) => $code->service_type === $type && self::currentCode($code));
            $code = $matches->count() === 1 ? $matches->first() : null;
            if (!$code || (int) $code->unit_count !== 150 || !empty($code->conditions['rate_based'])) {
                $issues[$date] = 'code';
                continue;
            }
            $eligible[$type][] = ['date' => $date, 'usage' => $row->id, 'choice' => $session->claim_choice, 'code' => $code];
        }

        foreach ($eligible as $type => $days) {
            $over = count($days) > $limits[$type];
            $selected = collect($days)->where('choice', 'include')->count();
            $pending = $over && collect($days)->contains('choice', 'auto');
            foreach ($days as $day) {
                if ($selected > $limits[$type] || $pending) {
                    $issues[$day['date']] = $selected > $limits[$type] ? 'over_limit' : 'selection';
                } elseif ($day['choice'] === 'include' || (!$over && $day['choice'] === 'auto')) {
                    $charges[$day['usage']] = $day['code'];
                }
            }
        }

        return compact('charges', 'issues', 'limits');
    }

    public function differences(BillingDetail $detail, array $expected): array
    {
        $month = $detail->billingPeriod->year_month;
        $daily = $detail->dailyServiceRecords()->with(['serviceCodeMaster', 'usageRecord'])->get()
            ->filter(fn ($line) => $line->serviceCodeMaster && (self::currentCode($line->serviceCodeMaster)
                || ($month >= '2026-04' && self::legacyCode($line->serviceCodeMaster))));
        $issues = [];
        foreach ($daily->groupBy('usage_record_id') as $id => $rows) {
            $date = $rows->first()->usageRecord?->date->toDateString() ?? $month;
            $code = $expected[$id] ?? null;
            if ($rows->count() !== 1 || !$code || $rows->first()->service_code_master_id !== $code->id
                || $rows->first()->service_code !== $code->service_code || (int) $rows->first()->units !== (int) $code->unit_count) {
                $issues[$date] = 'unmatched_claim';
            }
        }
        foreach (array_diff_key($expected, $daily->groupBy('usage_record_id')->all()) as $id => $code) {
            $date = UsageRecord::find($id)?->date->toDateString() ?? $month;
            $issues[$date] = 'missing_claim';
        }
        $aggregate = $detail->billingDetailLines()->with('serviceCodeMaster')->get()
            ->filter(fn ($line) => $line->serviceCodeMaster && (self::currentCode($line->serviceCodeMaster)
                || ($month >= '2026-04' && self::legacyCode($line->serviceCodeMaster))));
        $summaries = $daily->groupBy('service_code_master_id');
        $linesByMaster = $aggregate->groupBy('service_code_master_id');
        if ($aggregate->count() !== $summaries->count() || $summaries->contains(function ($records, $masterId) use ($linesByMaster) {
            $lines = $linesByMaster->get($masterId, collect());
            $line = $lines->first();
            $code = $records->first()->serviceCodeMaster;

            return $lines->count() !== 1 || $line->service_code !== $code->service_code
                || (int) $line->units_per_count !== (int) $code->unit_count
                || (int) $line->count !== $records->count()
                || (int) $line->total_units !== (int) $records->sum('units');
        })) {
            $issues[$month] = 'unmatched_aggregate';
        }

        return $issues;
    }
}
