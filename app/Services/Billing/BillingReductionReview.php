<?php

namespace App\Services\Billing;

use App\Models\{BillingDetail, BillingPeriod, BillingReductionConfirmation, BillingReductionEvidence, DailyServiceRecord, ServiceCodeMaster, UsageRecord};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

final class BillingReductionReview
{
    public function forMonth(int $facility, string $month, string $type): array
    {
        $records = UsageRecord::where('facility_id', $facility)->where('date', 'like', $month.'%')
            ->where('status', 'attended')->get(['id', 'date', 'child_id', 'billing_target', 'service_type']);
        $events = BillingReductionEvidence::where('facility_id', $facility)->where('service_type', $type)
            ->where('review_month', '<=', $month)->orderByDesc('review_month')->get();
        $profile = $events->first(fn ($event) => $event->kind === 'scope' && $event->review_month === $month)?->evidence;
        $days = $records->groupBy(fn ($record) => $record->date->toDateString())
            ->map(fn ($rows) => $rows->pluck('child_id')->unique()->count())->sortKeys();
        $supported = BillingReductionRules::covers($month) && (($profile['designation'] ?? null) === 'standard' && ($profile['units'] ?? null) === 1)
            && !$records->contains(fn ($row) => $row->service_type && $row->service_type !== $type);
        $complete = ($profile['complete'] ?? false) && $days->count() <= ($profile['open_days'] ?? 0);
        $dayRows = $days->map(function ($attendance, $date) use ($supported, $profile, $complete) {
            $capacity = $profile['capacity'] ?? null;
            $limit = $supported && $capacity ? BillingReductionRules::dailyLimit($capacity) : null;
            return [
                'date' => $date, 'attendance' => $attendance, 'capacity' => $capacity,
                'above_capacity' => $capacity === null ? null : $attendance > $capacity,
                'limit' => $limit,
                'applied' => $limit !== null && $complete ? $attendance > $limit : null,
            ];
        })->values()->all();
        $rolling = $supported ? $this->rolling($facility, $month, $type, $events, $profile['capacity']) : null;
        $current = $events->where('kind', '!=', 'scope')->unique(fn ($event) => $event->kind.':'.$event->scope_id)->values();
        $findings = $this->findings($month, $supported, $current, $records->pluck('child_id')->unique());
        $monthlyRates = collect($findings)->where('scope_id', 0)->filter(fn ($finding) => $finding['rate'] !== null)->pluck('rate', 'kind')->all();
        $childRates = collect($findings)->where('kind', 'plan')->filter(fn ($finding) => $finding['rate'] !== null)->pluck('rate', 'scope_id');
        $dailyReduction = array_column($dayRows, 'applied', 'date');
        $affected = [];
        foreach ($records->where('billing_target', true) as $record) {
            $date = $record->date->toDateString();
            $rates = $monthlyRates;
            if (($dailyReduction[$date] ?? false) || ($rolling['applied'] ?? false)) {
                $rates['capacity'] = 70;
            }
            if ($childRates->has($record->child_id)) {
                $rates['plan'] = $childRates->get($record->child_id);
            }
            if ($rates) {
                $affected[$record->child_id][$date] = ['causes' => $rates] + BillingReductionRules::combine($rates);
            }
        }

        $gaps = [];
        if (!BillingReductionRules::covers($month)) {
            $gaps['scope'] = '対象月の最新の告示・通知を確認してください。';
        } elseif (!$profile) {
            $gaps['scope'] = '指定類型・提供単位数・指定定員・開所日数の登録がありません。';
        } elseif (!$supported) {
            $gaps['scope'] = '指定類型・提供単位数と利用実績のサービス種別を照合し、単一の通常類型に該当するか確認してください。';
        } elseif (!$complete) {
            $gaps['scope'] = '月末時点の開所日数と利用者全員の出席実績の照合が必要です。';
        }
        if (!$rolling) {
            foreach ([-3, -2, -1] as $offset) {
                $prior = BillingReductionRules::shiftMonth($month, $offset);
                $priorProfile = $events->first(fn ($event) => $event->kind === 'scope' && $event->review_month === $prior)?->evidence;
                if (!($priorProfile['complete'] ?? false)
                    || ($priorProfile['capacity'] ?? null) !== ($profile['capacity'] ?? null)
                    || ($priorProfile['designation'] ?? '') !== 'standard' || ($priorProfile['units'] ?? null) !== 1) {
                    $gaps['rolling_'.$prior] = $prior.'の指定定員・開所日数・出席実績の照合が不足しています。';
                }
            }
            $gaps['rolling'] = '直近3か月の開所日数と延べ利用人数を確認してください。定員が変わった場合は指定権者に確認してください。';
        }

        $billingDates = $records->where('billing_target', true)->groupBy('child_id')
            ->map(fn ($visits) => $visits->map(fn ($visit) => $visit->date->toDateString())->unique()->sort()->values()->all())->all();
        $coveredChildren = array_keys($billingDates);
        $newDesignation = BillingMonthlyReduction::covers($month) ? app(BillingNewDesignationRate::class)->office($facility, $type, $month) : null;
        return ['billing_dates' => $billingDates, 'new_designation' => $newDesignation]
            + compact('profile', 'supported', 'dayRows', 'rolling', 'findings', 'affected', 'gaps', 'coveredChildren');
    }

    public function unknowns(array $review, int $child): array
    {
        $gaps = $review['gaps'];
        foreach ($review['findings'] as $finding) {
            if ($finding['unknown'] && in_array($finding['scope_id'], [0, $child], true)) {
                $kind = $finding['kind'];
                $gaps[$kind] = BillingReductionRules::LABELS[$kind].'の根拠が不足しています。';
                if ($kind === 'staff' && ($finding['fact']['state'] ?? '') === 'deficient') {
                    $gaps[$kind] = '職員欠如の発生月の必要員数・実績員数、または猶予特例の取扱いが未確認です。';
                }
            }
        }

        return $gaps;
    }

    public function basis(int $facility, string $month, int $child, string $type, array $review): string
    {
        $since = BillingReductionRules::shiftMonth($month, -3).'-01';
        $until = BillingReductionRules::shiftMonth($month, 1).'-01';
        $visits = UsageRecord::where('facility_id', $facility)->where('date', '>=', $since)->where('date', '<', $until)
            ->orderBy('id')->get(['id', 'child_id', 'date', 'status', 'service_type', 'billing_target'])
            ->map(fn ($row) => $row->getRawOriginal())->all();
        $opening = BillingReductionEvidence::where('facility_id', $facility)->where('service_type', $type)
            ->where('kind', 'scope')->whereBetween('review_month', [substr($since, 0, 7), $month])
            ->orderBy('review_month')->get()->map(fn ($row) => [$row->review_month, $row->evidence])->all();
        $shiftRows = DB::table('shift_entries')->join('monthly_shifts', 'monthly_shifts.id', '=', 'shift_entries.monthly_shift_id')
            ->join('staff', 'staff.id', '=', 'shift_entries.staff_id')->where('monthly_shifts.facility_id', $facility)
            ->where('shift_entries.date', 'like', $month.'%')->orderBy('shift_entries.id')
            ->get(['shift_entries.id', 'shift_entries.updated_at', 'staff.updated_at as staff_updated_at', 'shift_entries.work_type']);
        $sources = [];
        foreach (['business_continuity_plans', 'prevention_committees', 'physical_restraint_records', 'self_evaluations'] as $table) {
            // Restraint records belong to a child. Include historical records
            // like the other raw evidence sources, including soft deletions.
            if ($table === 'physical_restraint_records') {
                $sources[$table] = DB::table('physical_restraint_records as r')
                    ->join('children as c', 'c.id', '=', 'r.child_id')
                    ->where('c.facility_id', $facility)->orderBy('r.id')->get(['r.id', 'r.updated_at']);
                continue;
            }
            $sources[$table] = DB::table($table)->where('facility_id', $facility)->orderBy('id')->get(['id', 'updated_at']);
        }
        $qualifications = DB::table('staff_qualifications')->join('staff', 'staff.id', '=', 'staff_qualifications.staff_id')
            ->where('staff.facility_id', $facility)->orderBy('staff_qualifications.id')
            ->get(['staff_qualifications.id', 'staff_qualifications.qualification', 'staff_qualifications.updated_at']);
        $facilityProfile = DB::table('facilities')->where('id', $facility)->first(['service_type', 'capacity_per_day']);
        $codeBasis = ServiceCodeMaster::forServiceType($type)->ofCategory('base')
            ->whereNotNull('conditions->billing_reduction')->orderBy('id')->get(['id', 'service_code', 'unit_count', 'conditions', 'valid_from', 'valid_to']);
        $plans = DB::table('support_plans')->where('child_id', $child)->orderBy('id')->get(['id', 'updated_at', 'deleted_at']);
        $findings = collect($review['findings'])->filter(fn ($entry) => in_array($entry['scope_id'], [0, $child], true))->values();

        return app(BillingWorkflow::class)->hash([
            $facility, $month, $child, $type, $this->unknowns($review, $child), $review['affected'][$child] ?? [],
            $findings, $opening, $visits, $shiftRows, $qualifications, $sources, $plans, $facilityProfile, $codeBasis,
        ]);
    }

    public function confirmation(int $facility, string $month, int $child, string $type): ?BillingReductionConfirmation
    {
        return BillingReductionConfirmation::where([
            'facility_id' => $facility, 'review_month' => $month, 'child_id' => $child, 'service_type' => $type,
        ])->latest('id')->first();
    }

    public function requiresConfirmation(string $month, array $gaps): bool
    {
        return $month >= '2026-12' && $gaps !== [];
    }

    public function decision(BillingDetail $detail, array $review, ?array $monthly = null): array
    {
        $period = $detail->billingPeriod;
        $child = $detail->child_id;
        $monthlyService = app(BillingMonthlyReduction::class);
        $monthly ??= $monthlyService->assess($detail, $review);
        $monthlyMissing = $monthlyService->missing($detail, $monthly);
        $missing = $monthlyMissing ? [$period->year_month => $monthlyMissing] : [];
        $monthlyBlock = match ($monthly['state']) {
            'designation' => 'reduction_new_designation_unverified',
            'ambiguous' => 'reduction_monthly_confirmation_required',
            default => 'reduction_claim_unmatched',
        };
        if (!in_array($child, $review['coveredChildren'], true)) {
            return ['blocking' => $missing ? $monthlyBlock : null, 'missing' => $missing,
                'status' => null, 'valid' => false, 'gaps' => []];
        }
        $known = $review['affected'][$child] ?? [];
        $daily = $detail->dailyServiceRecords()->whereHas('serviceCodeMaster', fn ($query) => $query->where('category', 'base'))
            ->with(['serviceCodeMaster', 'usageRecord'])->get()->keyBy(fn ($row) => $row->usageRecord?->date->toDateString());
        foreach ($daily as $date => $line) {
            if (!isset($known[$date]) && $line->serviceCodeMaster && BillingReductionClaimCode::variant($line->serviceCodeMaster)) {
                $missing[$date] = ['state' => 'recalculate', 'expected' => BillingReductionClaimCode::ordinaryCode($line->serviceCodeMaster)];
            }
        }
        foreach ($known as $date => $assessment) {
            $line = $daily->get($date);
            $expected = app(BillingReductionClaimCode::class)->expectedForSaved($line?->serviceCodeMaster, $date, $assessment);
            if (!$expected || $line->service_code_master_id !== $expected->id || $line->service_code !== $expected->service_code
                || (int) $line->units !== (int) $expected->unit_count) {
                $missing[$date] = ['state' => $expected ? 'recalculate' : 'code', 'expected' => $expected?->service_code];
            }
        }
        foreach ($review['findings'] as $finding) {
            if ($finding['unresolved_active'] && in_array($finding['scope_id'], [0, $child], true)) {
                $missing[$period->year_month] ??= ['state' => 'scope', 'expected' => null];
            }
        }
        $gaps = $this->unknowns($review, $child);
        $confirmation = $gaps ? $this->confirmation($period->facility_id, $period->year_month, $child, $detail->service_type) : null;
        $valid = $confirmation && hash_equals($confirmation->basis_hash,
            $this->basis($period->facility_id, $period->year_month, $child, $detail->service_type, $review));
        $blocking = $missing ? ($monthlyMissing ? $monthlyBlock : 'reduction_claim_unmatched')
            : ($this->requiresConfirmation($period->year_month, $gaps) && !$valid ? 'reduction_review_required' : null);
        return [
            'blocking' => $blocking, 'missing' => $missing,
            'status' => !$gaps ? 'automatic' : ($valid ? 'manual' : 'unknown'),
            'valid' => (bool) $valid, 'gaps' => $gaps,
        ];
    }

    public function impact(?BillingPeriod $period, array $review, string $type): array
    {
        if ($period === null || !$review['affected']) {
            return [];
        }
        $details = $period->billingDetails()->where('service_type', $type)
            ->whereIn('child_id', array_keys($review['affected']))->get()->keyBy('id');
        $rows = DailyServiceRecord::whereIn('billing_detail_id', $details->keys())
            ->whereHas('serviceCodeMaster', fn ($q) => $q->where('category', 'base'))->with(['usageRecord', 'serviceCodeMaster'])->get();
        $impact = [];
        foreach ($rows as $row) {
            $detail = $details->get($row->billing_detail_id);
            $date = $row->usageRecord?->date->toDateString();
            $judgment = $review['affected'][$detail->child_id][$date] ?? null;
            if (!$judgment) {
                continue;
            }
            $ordinary = $row->serviceCodeMaster;
            if ($ordinary && BillingReductionClaimCode::variant($ordinary)) {
                $ordinary = ServiceCodeMaster::forServiceType($type)->ofCategory('base')->validAt($date)
                    ->where('service_code', BillingReductionClaimCode::ordinaryCode($ordinary))->first();
            }
            if (!$ordinary) {
                continue;
            }
            $rates = BillingMonthlyReduction::covers($period->year_month)
                ? array_diff_key($judgment['rates'], BillingMonthlyReduction::KINDS) : $judgment['rates'];
            if (!$rates) {
                continue;
            }
            $before = (int) $ordinary->unit_count;
            $after = BillingReductionRules::estimate($before, $rates);
            $difference = $before - $after;
            $impact[$detail->child_id]['units'] = ($impact[$detail->child_id]['units'] ?? 0) + $difference;
            $impact[$detail->child_id]['yen'] = ($impact[$detail->child_id]['yen'] ?? 0) + $difference * (float) $detail->unit_price_yen;
            $impact[$detail->child_id]['days'][$date] = compact('before', 'after', 'rates');
        }

        return $impact;
    }

    private function rolling(int $facility, string $month, string $type, Collection $events, int $capacity): ?array
    {
        $months = array_map(fn ($delta) => BillingReductionRules::shiftMonth($month, $delta), [-3, -2, -1]);
        $profiles = $events->where('kind', 'scope')->whereIn('review_month', $months)->keyBy('review_month');
        $openDays = $attendance = 0;
        foreach ($months as $prior) {
            $profile = $profiles->get($prior)?->evidence;
            if (!(($profile['designation'] ?? null) === 'standard' && ($profile['units'] ?? null) === 1) || !($profile['complete'] ?? false) || $profile['capacity'] !== $capacity) {
                return null;
            }
            $rows = UsageRecord::where('facility_id', $facility)->where('date', 'like', $prior.'%')
                ->where('status', 'attended')->get(['date', 'child_id', 'service_type']);
            $dates = $rows->groupBy(fn ($row) => $row->date->toDateString());
            if ($dates->count() > $profile['open_days'] || $rows->contains(fn ($row) => $row->service_type && $row->service_type !== $type)) {
                return null;
            }
            $attendance += $dates->sum(fn ($day) => $day->pluck('child_id')->unique()->count());
            $openDays += $profile['open_days'];
        }
        if (!$openDays) {
            return null;
        }

        $limit = BillingReductionRules::rollingLimit($capacity, $openDays);
        return compact('months', 'openDays', 'attendance', 'limit') + ['applied' => $attendance > $limit];
    }

    private function findings(string $month, bool $supported, Collection $events, Collection $ids): array
    {
        $keys = collect(BillingReductionRules::LABELS)->except(['capacity', 'plan'])->keys()
            ->map(fn ($kind) => [$kind, 0])->merge($ids->map(fn ($id) => ['plan', $id]));
        $byScope = $events->keyBy(fn ($event) => $event->kind.':'.$event->scope_id);
        return $keys->map(function ($key) use ($month, $supported, $byScope) {
            [$kind, $scope] = $key;
            $event = $byScope->get($kind.':'.$scope);
            $fact = $event?->evidence;
            $active = ['start' => null, 'end' => null, 'rate' => null, 'unknown' => true];
            if ($supported && ($fact['state'] ?? '') === 'deficient') {
                $active = BillingReductionRules::period($kind, $fact, $month);
            } elseif ($supported && ($fact['state'] ?? '') === 'compliant' && $event->review_month === $month) {
                $active['unknown'] = false;
            }
            $unresolved = !$supported && ($fact['state'] ?? '') === 'deficient'
                && BillingReductionRules::period($kind, $fact, $month)['rate'] !== null;
            return ['kind' => $kind, 'scope_id' => $scope, 'fact' => $fact, 'review_month' => $event?->review_month,
                'unresolved_active' => $unresolved] + $active;
        })->all();
    }
}
