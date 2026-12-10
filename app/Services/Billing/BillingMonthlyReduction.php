<?php

namespace App\Services\Billing;

use App\Models\{BillingDetail, BillingMonthlyReductionResolution, BillingPreflightRecord, ServiceCodeMaster};

/** Separate monthly adjustment rows for standard R8 child development and after-school services. */
final class BillingMonthlyReduction
{
    public const FROM = '2026-06-01';
    public const THROUGH = '2027-03-31';
    public const ZERO_LINE_ACTIONS = ['omit', 'include'];

    // MHLW R8 June service-code table, PDF pages 118 and 462.
    private const TABLE = 'https://www.mhlw.go.jp/content/12200000/001696435.pdf';
    private const SERVICE = [
        'jidou' => ['61', '児発', 118],
        'houday' => ['63', '放デイ', 462],
    ];

    public const KINDS = [
        'restraint' => ['Z031', 1, '身体拘束廃止未実施減算'],
        'abuse' => ['Z051', 1, '虐待防止措置未実施減算'],
        'bcp' => ['Z061', 1, '業務継続計画未策定減算'],
        'publication' => ['Z081', 5, '情報公表未報告減算'],
    ];

    public static function covers(string $month): bool
    {
        return $month >= substr(self::FROM, 0, 7) && $month <= substr(self::THROUGH, 0, 7);
    }

    public static function code(string $type, string $kind): ?string
    {
        if ($kind === BillingNewDesignationRate::KIND && isset(self::SERVICE[$type])) {
            return self::SERVICE[$type][0].'Z006';
        }
        return isset(self::SERVICE[$type], self::KINDS[$kind]) ? self::SERVICE[$type][0].self::KINDS[$kind][0] : null;
    }

    public static function codesFor(string $type): array
    {
        return isset(self::SERVICE[$type])
            ? array_map(fn ($kind) => self::code($type, $kind), [...array_keys(self::KINDS), BillingNewDesignationRate::KIND])
            : [];
    }

    public static function masterRows(): array
    {
        $rows = [];
        foreach (self::SERVICE as $type => [$prefix, $name, $page]) {
            foreach (self::KINDS as $kind => [$suffix, $percent, $label]) {
                $rows[] = [
                    'revision_date' => self::FROM, 'valid_from' => self::FROM, 'valid_to' => self::THROUGH,
                    'service_type' => $type, 'service_code' => $prefix.$suffix, 'service_name' => $name.$label,
                    'category' => 'subtraction', 'unit_type' => 'per_month', 'unit_count' => 0,
                    'conditions' => json_encode(['monthly_reduction' => ['kind' => $kind, 'percent' => $percent,
                        'reference' => self::TABLE.'#page='.$page]], JSON_THROW_ON_ERROR),
                ];
            }
        }
        return $rows;
    }

    public static function newDesignationMasterRows(): array
    {
        $rows = [];
        foreach (self::SERVICE as $type => [$prefix, $name, $page]) {
            $rows[] = [
                'revision_date' => self::FROM, 'valid_from' => self::FROM, 'valid_to' => self::THROUGH,
                'service_type' => $type, 'service_code' => $prefix.'Z006', 'service_name' => $name.BillingNewDesignationRate::LABEL,
                'category' => 'subtraction', 'unit_type' => 'per_month', 'unit_count' => 0,
                'conditions' => json_encode(['monthly_reduction' => ['kind' => BillingNewDesignationRate::KIND,
                    'percent' => BillingNewDesignationRate::RATES[$type], 'reference' => self::TABLE.'#page='.$page]], JSON_THROW_ON_ERROR),
            ];
        }

        return $rows;
    }

    public function assess(BillingDetail $detail, array $review, ?array $designation = null): array
    {
        $month = $detail->billingPeriod->year_month;
        $known = $review['affected'][$detail->child_id] ?? [];
        $rates = [];
        foreach ($known as $day) {
            $rates += array_intersect_key($day['rates'], self::KINDS);
        }
        if (!self::covers($month)) {
            return ['state' => 'none', 'rows' => []];
        }

        $designation ??= in_array($detail->child_id, $review['coveredChildren'], true)
            ? app(BillingNewDesignationRate::class)->assess($detail, $review['new_designation'])
            : ['state' => 'outside'];
        if (in_array($designation['state'], ['unverified', 'child_unverified'], true)) {
            return ['state' => 'designation', 'rows' => [], 'basis' => $designation['basis'] ?? $designation['office_revision']];
        }
        $designationApplies = $designation['state'] === 'applies';
        if (!$rates && !$designationApplies) {
            return ['state' => 'none', 'rows' => []];
        }

        $kinds = array_intersect_key(self::KINDS, $rates);
        if ($designationApplies) {
            $kinds[BillingNewDesignationRate::KIND] = ['Z006', BillingNewDesignationRate::RATES[$detail->service_type], BillingNewDesignationRate::LABEL];
            foreach ($review['billing_dates'][$detail->child_id] ?? [] as $date) {
                $known[$date] ??= BillingReductionRules::combine([]) + ['causes' => []];
            }
            ksort($known);
        }
        $codes = [];
        $monthEnd = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $month)->endOfMonth()->toDateString();
        $masters = ServiceCodeMaster::forServiceType($detail->service_type)->ofCategory('subtraction')
            ->validAt($month)->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $monthEnd))
            ->where('unit_type', 'per_month')->where('unit_count', 0)
            ->whereIn('service_code', self::codesFor($detail->service_type))->get()->groupBy('service_code');
        foreach ($kinds as $kind => [, $percent, $label]) {
            $code = self::code($detail->service_type, $kind);
            $matches = $masters->get($code, collect());
            $official = $matches->filter(fn (ServiceCodeMaster $item) =>
                ($item->conditions['monthly_reduction']['reference'] ?? null) === self::TABLE.'#page='.self::SERVICE[$detail->service_type][2]);
            $ids = ($official->count() === 1 ? $official : $matches)->pluck('id')->all();
            $codes[$code] = compact('label', 'percent', 'ids');
        }
        $result = ['codes' => $codes, 'rows' => [], 'days' => [], 'candidates' => [], 'differences' => [], 'basis' => null];
        if (!$codes || collect($codes)->contains(fn ($code) => count($code['ids']) !== 1)) {
            return ['state' => 'code'] + $result;
        }

        $daily = $detail->dailyServiceRecords()->whereHas('serviceCodeMaster', fn ($query) => $query->ofCategory('base'))
            ->with(['serviceCodeMaster', 'usageRecord'])->orderBy('usage_record_id')->get();
        $dailyCodes = app(BillingReductionClaimCode::class);
        $overlap = [];
        foreach ($daily as $line) {
            $usage = $line->usageRecord;
            $date = $usage?->date->toDateString();
            if (!isset($known[$date]) || $usage->child_id !== $detail->child_id
                || $usage->facility_id !== $detail->billingPeriod->facility_id
                || count(array_intersect_key($known[$date]['rates'], self::KINDS)) !== count($rates)
                || (int) $line->units !== (int) $line->serviceCodeMaster->unit_count) {
                return ['state' => 'base'] + $result;
            }
            $expected = $known[$date]['rates'] === [] && !$dailyCodes::variant($line->serviceCodeMaster)
                ? $line->serviceCodeMaster : $dailyCodes->expectedForSaved($line->serviceCodeMaster, $date, $known[$date]);
            if ($expected?->id !== $line->service_code_master_id || $expected?->service_code !== $line->service_code) {
                return ['state' => 'base'] + $result;
            }
            $result['days'][$date] = ['date' => $date, 'code' => $line->service_code, 'units' => (int) $line->units,
                'usage' => $usage->id, 'basis' => $line->calculation_snapshot['evidence_hash'] ?? null];
            if ($dailyCodes::variant($line->serviceCodeMaster)) {
                $overlap[$date] = $dailyCodes::ordinaryCode($line->serviceCodeMaster);
            }
        }
        if ($daily->isEmpty() || $daily->count() !== count($known) || count($result['days']) !== count($known)) {
            return ['state' => 'base'] + $result;
        }
        ksort($result['days']);
        $facility = $detail->billingPeriod->facility_id;
        $facts = collect($review['findings'])->filter(fn ($finding) => in_array($finding['scope_id'], [0, $detail->child_id], true))->values()->all();
        $basis = [
            $facility, $month, $detail->child_id, $detail->service_type, $codes, $result['days'], $known, $review['profile'], $facts,
        ];
        if (isset($designation['fact']) || isset($designation['office_fact'])) {
            $basis[] = array_diff_key($designation, ['eligible_codes' => true]);
        }
        $result['basis'] = app(BillingWorkflow::class)->hash($basis);
        foreach ($overlap as $date => $ordinaryCode) {
            $result['days'][$date]['ordinary_code'] = $ordinaryCode;
        }
        $result['days'] = array_values($result['days']);
        $units = array_column($result['days'], 'units');
        $result['base_units'] = array_sum($units);
        $result['candidates'] = $this->compare($units, array_map(fn ($code) => $code['percent'], $codes));
        foreach ($codes as $code => $metadata) {
            $amounts = array_map(fn ($candidate) => $candidate['amounts'][$code], $result['candidates']);
            $result['differences'][$code] = ['min' => min($amounts), 'max' => max($amounts)];
        }

        $manual = $this->history($detail)->first();
        $result['uncertainty'] = [];
        if ($designationApplies) {
            $result['uncertainty'][] = 'designation_units';
        }
        if ($overlap) {
            $result['uncertainty'][] = 'daily_overlap';
        }
        if (count($result['candidates']) > 1) {
            $result['uncertainty'][] = 'different_units';
        }
        if (collect($result['candidates'])->contains(fn ($option) => in_array(0, $option['amounts'], true))) {
            $result['uncertainty'][] = 'zero_line';
        }
        $unique = $result['uncertainty'] === [];
        $matchingBasis = !$unique && $manual && hash_equals($manual->basis_hash, $result['basis']);
        $recordedAmounts = $manual?->evidence['amounts'] ?? [];
        $zeroActions = $manual?->evidence['zero_line_actions'] ?? [];
        $current = $matchingBasis;
        foreach ($recordedAmounts as $code => $amount) {
            if ($matchingBasis && $amount === 0 && !in_array($zeroActions[$code] ?? null, self::ZERO_LINE_ACTIONS, true)) {
                $current = false;
                $result['uncertainty'][] = 'zero_line_unrecorded';
                break;
            }
        }
        $result['revision'] = $manual?->id ?? 0;
        $result['stale'] = !$unique && $manual !== null && !$matchingBasis;
        $result['state'] = $unique ? 'automatic' : ($current ? 'manual' : 'ambiguous');
        $result['zero_line_actions'] = $current ? $zeroActions : [];
        $amounts = $unique ? $result['candidates'][0]['amounts'] : ($current ? $recordedAmounts : []);
        foreach ($amounts as $code => $amount) {
            if ($amount > 0 || ($current && ($zeroActions[$code] ?? null) === 'include')) {
                $result['rows'][$code] = ['id' => $codes[$code]['ids'][0], 'name' => $masters->get($code)->firstWhere('id', $codes[$code]['ids'][0])->service_name, 'units' => -$amount];
            }
        }

        return $result;
    }

    public function history(BillingDetail $detail): \Illuminate\Database\Eloquent\Builder
    {
        return BillingMonthlyReductionResolution::where(['facility_id' => $detail->billingPeriod->facility_id,
            'year_month' => $detail->billingPeriod->year_month, 'child_id' => $detail->child_id, 'service_type' => $detail->service_type])
            ->latest('id');
    }

    public function finalizedResolutionId(BillingDetail $detail): ?int
    {
        $period = $detail->billingPeriod;
        $record = BillingPreflightRecord::where([
            'facility_id' => $period->facility_id, 'child_id' => $detail->child_id,
            'year_month' => $period->year_month, 'kind' => 'finalize',
        ])->latest('id')->first(['result']);
        $snapshot = $record?->result['monthly_reduction'] ?? [];

        return ($snapshot['state'] ?? null) === 'manual' ? ($snapshot['resolution_id'] ?? null) : null;
    }

    public function apply(BillingDetail $detail, array $review): void
    {
        foreach ($this->assess($detail, $review)['rows'] as $code => $row) {
            $detail->billingDetailLines()->create([
                'service_code_master_id' => $row['id'], 'service_code' => $code, 'service_name' => $row['name'],
                'count' => 1, 'units_per_count' => $row['units'], 'total_units' => $row['units'],
            ]);
        }
    }

    public function missing(BillingDetail $detail, array $assessment): ?array
    {
        if (!self::covers($detail->billingPeriod->year_month)) {
            return null;
        }
        if (in_array($assessment['state'], ['ambiguous', 'base', 'code', 'designation'], true)) {
            return ['state' => match ($assessment['state']) {
                'ambiguous' => 'monthly_review',
                'designation' => 'designation',
                default => 'code',
            }, 'expected' => null];
        }
        $actual = $detail->billingDetailLines()->whereIn('service_code', self::codesFor($detail->service_type))->get()->groupBy('service_code');
        $expected = $assessment['rows'];
        $differences = [];
        foreach (array_unique([...array_keys($expected), ...$actual->keys()->all()]) as $code) {
            $entry = $expected[$code] ?? null;
            $lines = $actual->get($code, collect());
            $line = $lines->first();
            $wrongMaster = $entry && $line && (int) $line->service_code_master_id !== $entry['id'];
            if ($entry && $lines->count() === 1 && !$wrongMaster && (int) $line->count === 1
                && (int) $line->units_per_count === $entry['units'] && (int) $line->total_units === $entry['units']) {
                continue;
            }
            $differences[$code] = [
                'units_if_recalculated' => $entry['units'] ?? null,
                'saved_rows' => $lines->map(fn ($row) => [
                    'units' => (int) $row->units_per_count, 'count' => (int) $row->count, 'total' => (int) $row->total_units,
                ])->all(),
                'wrong_master' => $wrongMaster,
            ];
        }

        return $differences ? ['state' => 'recalculate',
            'expected' => $actual->count() === count($expected) ? array_key_first($differences) : null,
            'monthly_lines' => $differences] : null;
    }

    /**
     * Compare the plausible applications of the published rates and rounding. An
     * equivalent set of line amounts is safe to apply; alternatives are evidence
     * for a review, not selectable calculation rules.
     */
    private function compare(array $units, array $percentages): array
    {
        $groups = [];
        foreach ($this->orders(array_keys($percentages)) as $order) {
            foreach (['daily' => $units, 'monthly' => [array_sum($units)]] as $basis => $values) {
                foreach (['deduction', 'remaining'] as $rounding) {
                    $remaining = $values;
                    $amounts = $steps = [];
                    foreach ($order as $code) {
                        $percent = $percentages[$code];
                        $permille = (int) round($percent * 10);
                        $before = array_sum($remaining);
                        $remaining = array_map(fn ($value) => $rounding === 'deduction'
                            ? $value - intdiv($value * $permille + 500, 1000)
                            : intdiv($value * (1000 - $permille) + 500, 1000), $remaining);
                        $after = array_sum($remaining);
                        $amounts[$code] = $before - $after;
                        $steps[] = compact('code', 'percent', 'before', 'after');
                    }
                    ksort($amounts);
                    $key = implode('/', $amounts);
                    if (!isset($groups[$key])) {
                        $groups[$key] = compact('amounts', 'basis', 'rounding', 'steps') + ['equivalent' => 0, 'approaches' => []];
                    }
                    $groups[$key]['equivalent']++;
                    $groups[$key]['approaches'][$basis.'_'.$rounding] = compact('basis', 'rounding');
                }
            }
        }

        return array_values(array_map(fn ($group) => array_replace($group, ['approaches' => array_values($group['approaches'])]), $groups));
    }

    private function orders(array $codes): array
    {
        if (count($codes) === 1) {
            return [$codes];
        }
        $orders = [];
        foreach ($codes as $code) {
            foreach ($this->orders(array_values(array_diff($codes, [$code]))) as $tail) {
                $orders[] = [$code, ...$tail];
            }
        }
        return $orders;
    }
}
