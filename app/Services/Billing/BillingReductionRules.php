<?php

namespace App\Services\Billing;

use Carbon\CarbonImmutable;

final class BillingReductionRules
{
    public const LABELS = [
        'capacity' => '定員超過利用',
        'staff' => 'サービス提供職員の欠如',
        'manager' => '児童発達支援管理責任者の欠如',
        'plan' => '個別支援計画未作成等',
        'bcp' => '業務継続計画未策定等',
        'abuse' => '虐待防止措置未実施',
        'restraint' => '身体拘束廃止未実施',
        'evaluation' => '自己評価結果等の未公表・未届出',
        'programme' => '支援プログラムの未公表・未届出',
        'publication' => '障害児通所支援情報の未報告',
    ];

    public static function covers(string $month): bool
    {
        return $month >= '2026-04' && $month <= '2027-03';
    }

    public static function dailyLimit(int $capacity): int
    {
        // The count must strictly exceed the threshold. Flooring only the threshold
        // preserves the comparison with a whole-number count.
        return $capacity <= 50 ? intdiv($capacity * 150, 100) : $capacity + 25 + intdiv($capacity - 50, 4);
    }

    public static function rollingLimit(int $capacity, int $openDays): int
    {
        return $capacity <= 11 ? ($capacity + 3) * $openDays : intdiv($capacity * $openDays * 125, 100);
    }

    public static function shiftMonth(string $month, int $delta): string
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month)->addMonthsNoOverflow($delta)->format('Y-m');
    }

    public static function period(string $kind, array $fact, string $month): array
    {
        $origin = $fact['first_month'];
        $resolved = $fact['resolved_month'] ?? null;
        $offset = match ($kind) {
            'staff' => self::staffOffset($fact),
            'manager' => 2,
            'plan', 'evaluation', 'programme' => 0,
            default => 1,
        };
        if ($offset === null) {
            return ['start' => null, 'end' => null, 'rate' => null, 'unknown' => true];
        }
        $start = self::shiftMonth($origin, $offset);
        $end = $kind === 'plan' && $resolved ? self::shiftMonth($resolved, -1) : $resolved;
        $active = $month >= $start && ($end === null || $month <= $end);
        $elapsed = ((int) substr($month, 0, 4) - (int) substr($start, 0, 4)) * 12
            + (int) substr($month, 5, 2) - (int) substr($start, 5, 2);
        $rate = !$active ? null : match ($kind) {
            'staff', 'plan' => $elapsed < 2 ? 70 : 50,
            'manager' => $elapsed < 4 ? 70 : 50,
            'evaluation', 'programme' => 85,
            'publication' => 95,
            default => 99,
        };

        return compact('start', 'end', 'rate') + ['unknown' => false];
    }

    private static function staffOffset(array $fact): ?int
    {
        if (($fact['staff_kind'] ?? null) === 'assignment') {
            return 2;
        }
        $needed = (int) ($fact['required_fte'] ?? 0);
        $actual = (int) ($fact['actual_fte'] ?? 0);
        if ($needed <= $actual) {
            return null;
        }
        if (($needed - $actual) * 10 > $needed) {
            return 1;
        }
        return match ($fact['staff_exception'] ?? null) {
            'standard' => 2,
            'granted' => 3,
            default => null,
        };
    }

    /**
     * Remove only established double counting. An equal rate has the same impact;
     * retain the equal candidates for the official code decision.
     */
    public static function combine(array $rates): array
    {
        $alternatives = [];
        foreach ([['manager', 'plan'], ['capacity', 'staff'], ['capacity', 'manager']] as [$a, $b]) {
            if (!isset($rates[$a], $rates[$b])) {
                continue;
            }
            if ($rates[$a] === $rates[$b]) {
                $alternatives[] = [$a, $b];
            }
            unset($rates[$rates[$a] > $rates[$b] ? $a : $b]);
        }
        $ordered = array_replace(array_intersect_key(self::LABELS, $rates), $rates);
        return ['rates' => $ordered, 'alternatives' => $alternatives];
    }

    public static function estimate(int $baseUnits, array $rates): int
    {
        foreach (array_keys(self::LABELS) as $kind) {
            if (isset($rates[$kind])) {
                $baseUnits = intdiv($baseUnits * $rates[$kind] + 50, 100);
            }
        }
        return $baseUnits;
    }
}
