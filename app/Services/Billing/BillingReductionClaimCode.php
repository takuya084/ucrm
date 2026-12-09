<?php

namespace App\Services\Billing;

use App\Models\{DailyServiceRecord, ServiceCodeMaster};

final class BillingReductionClaimCode
{
    public static function variant(ServiceCodeMaster $code): bool
    {
        return isset($code->conditions['billing_reduction']);
    }

    public static function ordinaryCode(ServiceCodeMaster $code): string
    {
        return $code->conditions['billing_reduction']['ordinary_code'] ?? $code->service_code;
    }

    public function replacement(ServiceCodeMaster $ordinary, string $date, ?array $assessment): ?ServiceCodeMaster
    {
        if ($assessment && BillingMonthlyReduction::covers(substr($date, 0, 7))) {
            $assessment['rates'] = array_diff_key($assessment['rates'], BillingMonthlyReduction::KINDS);
            if (!$assessment['rates']) {
                return $ordinary;
            }
        }
        if (!$assessment
            || (isset($assessment['causes']['staff'], $assessment['causes']['manager']))
            || array_intersect(array_keys($assessment['rates']), ['bcp', 'abuse', 'restraint', 'publication'])) {
            return null;
        }
        $allowed = [$assessment['rates']];
        foreach ($assessment['alternatives'] as [$left, $right]) {
            foreach ($allowed as $rates) {
                if (isset($rates[$left]) xor isset($rates[$right])) {
                    $active = isset($rates[$left]) ? $left : $right;
                    $other = $active === $left ? $right : $left;
                    unset($rates[$active]);
                    $rates[$other] = $assessment['causes'][$other];
                    $allowed[] = $rates;
                }
            }
        }
        $allowed = array_map(function (array $rates) {
            ksort($rates);
            return $rates;
        }, $allowed);
        $variants = ServiceCodeMaster::forServiceType($ordinary->service_type)->ofCategory('base')->validAt($date)
            ->where('conditions->billing_reduction->ordinary_code', $ordinary->service_code)->get()
            ->filter(function (ServiceCodeMaster $code) use ($ordinary, $allowed) {
                $mapping = $code->conditions['billing_reduction'];
                $candidate = $mapping['rates'] ?? [];
                ksort($candidate);
                return in_array($candidate, $allowed, true) && $code->service_code !== $ordinary->service_code
                    && $code->unit_type === $ordinary->unit_type && filled($mapping['reference'] ?? null)
                    && (int) $code->unit_count === BillingReductionRules::estimate((int) $ordinary->unit_count, $candidate);
            });
        return $variants->count() === 1 ? $variants->first() : null;
    }

    public function expectedForSaved(?ServiceCodeMaster $saved, string $date, array $assessment): ?ServiceCodeMaster
    {
        $ordinary = $saved && self::variant($saved)
            ? ServiceCodeMaster::forServiceType($saved->service_type)->ofCategory('base')->validAt($date)
                ->where('service_code', self::ordinaryCode($saved))->first()
            : $saved;

        return $ordinary ? $this->replacement($ordinary, $date, $assessment) : null;
    }

    public function archived(ServiceCodeMaster $ordinary, ?DailyServiceRecord $line): ServiceCodeMaster
    {
        $saved = $line?->serviceCodeMaster;
        if ($saved && self::variant($saved) && $saved->service_type === $ordinary->service_type
            && self::ordinaryCode($saved) === $ordinary->service_code) {
            return $saved;
        }

        return $ordinary;
    }

    public static function fromImport(string $json): ?array
    {
        $map = json_decode($json, true);
        if (!is_array($map) || !is_string($map['ordinary_code'] ?? null)
            || !preg_match('/^(61|63)[A-Z0-9]{4}$/D', $map['ordinary_code'])
            || !is_string($map['reference'] ?? null) || blank($map['reference']) || mb_strlen($map['reference']) > 500
            || !is_array($map['rates'] ?? null) || !$map['rates']) {
            return null;
        }
        $valid = [
            'capacity' => [70], 'staff' => [70, 50], 'manager' => [70, 50],
            'plan' => [70, 50], 'evaluation' => [85], 'programme' => [85],
        ];
        foreach ($map['rates'] as $kind => $rate) {
            if (!in_array($rate, $valid[$kind] ?? [], true)) {
                return null;
            }
        }

        return ['ordinary_code' => $map['ordinary_code'], 'rates' => $map['rates'], 'reference' => $map['reference']];
    }
}
