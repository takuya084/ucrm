<?php

namespace App\Services\Billing;

final class BillingPreflightPresentation
{
    public static function child(array $row, string $month, array $history): array
    {
        $final = collect($history)->firstWhere('kind', 'finalize');
        // Match the board: only the latest review of the same basis counts.
        $review = collect($history)->firstWhere('kind', 'review');
        $result = $row['past'] ? ($final['result'] ?? null) : ['checks' => $row['checks'], 'days' => $row['days']];
        $checks = $result['checks'] ?? [];
        $status = fn (array $findings) => BillingPreflight::level($findings);
        $format = fn ($check) => self::finding($check, $row['id'], $month, $row['service_type'], $row['reductionKeys'] ?? []);

        return [
            'id' => $row['id'], 'name' => $row['name'], 'past' => $row['past'], 'has_result' => $result !== null, 'basis' => $row['basis'],
            'review_current' => !$row['past'] && $review && hash_equals($row['basis'], $review['basis']),
            'can_record' => !$row['past'] && ($row['days'] || $checks),
            'areas' => collect(BillingGuide::all()['ui']['preflight']['areas'])->map(fn ($label, $area) => [
                'key' => $area, 'label' => $label, 'level' => $status(array_filter($checks, fn ($check) => $check['area'] === $area)),
                'href' => self::href($area, $row['id'], $month, $row['service_type']),
            ])->values()->all(),
            'days' => array_map(function ($date) use ($checks, $format, $status) {
                $findings = array_values(array_filter($checks, fn ($check) => $check['date'] === $date));
                return ['date' => $date, 'level' => $status($findings), 'findings' => array_map($format, $findings)];
            }, $result['days'] ?? []),
            'monthly' => collect($checks)->whereNull('date')->map($format)->values()->all(),
            'history' => array_map(fn ($entry) => [
                'id' => $entry['id'], 'kind' => $entry['kind'], 'actor' => $entry['actor'], 'at' => $entry['at'],
                'level' => $entry['result']['level'], 'days' => count($entry['result']['days']),
                'findings' => array_map($format, $entry['result']['checks']),
                'monthly_reduction' => self::monthlyReduction($entry['result']['monthly_reduction'] ?? null,
                    $entry['id'] === ($final['id'] ?? null) && $row['past'] && $row['service_type']
                        ? self::href('reduction', $row['id'], $month, $row['service_type']) : null),
                'new_designation' => self::designation($entry['result']['new_designation'] ?? null),
            ], $history),
        ];
    }

    private static function designation(?array $snapshot): ?array
    {
        if ($snapshot === null) {
            return null;
        }

        $evidence = [];
        foreach (['office' => BillingNewDesignationRate::OFFICE_EXCEPTIONS, 'child' => BillingNewDesignationRate::CHILD_EXCEPTIONS] as $scope => $exceptions) {
            if ($fact = $snapshot[$scope]) {
                $evidence[$scope] = array_intersect_key($fact, array_flip([
                    'designated_on', 'opened_on', 'claim_code', 'reference', 'reason', 'reviewer', 'recorded_at',
                ])) + ['exception' => $exceptions[$fact['exception']] ?? null];
            }
        }

        return [
            'status' => BillingGuide::text('preflight.designation.states.'.$snapshot['state']),
            'configured_date' => $snapshot['configured_date'],
            'office_month' => $snapshot['office_month'],
            'evidence' => $evidence,
        ];
    }

    private static function monthlyReduction(?array $snapshot, ?string $confirmationHref): ?array
    {
        if ($snapshot === null) {
            return null;
        }

        return [
            'status' => BillingGuide::text('preflight.monthly_reduction_states.'.$snapshot['state']),
            'answer_href' => $confirmationHref && $snapshot['state'] === 'manual' && !empty($snapshot['resolution_id'])
                ? $confirmationHref.'#monthly-answer-'.$snapshot['resolution_id'] : null,
            'rows' => collect($snapshot['units'] + $snapshot['zero_line_actions'])->keys()->sort()->values()
                ->map(fn ($code) => [
                    'code' => $code,
                    'units' => $snapshot['units'][$code] ?? null,
                    'zero_line_action' => isset($snapshot['zero_line_actions'][$code])
                        ? BillingGuide::text('monthly_reduction.zero_line_actions.'.$snapshot['zero_line_actions'][$code])
                        : null,
                ])->all(),
        ];
    }

    /** 一覧に出す1件。直接修正できる画面（受給者証の入力欄など）への移動先を含む。表示専用。 */
    public static function findingFor(array $check, array $row, string $month): array
    {
        return self::finding($check, $row['id'], $month, $row['service_type'], $row['reductionKeys'] ?? []);
    }

    private static function finding(array $check, int $child, string $month, ?string $type, array $keys): array
    {
        ['area' => $area, 'level' => $level, 'code' => $code, 'date' => $date, 'values' => $values, 'reason' => $reason] = $check;
        $href = self::href($area, $child, $month, $type);
        $direction = array_search($values['direction'] ?? null, BillingGuide::all()['ui']['preflight']['directions'], true);
        $anchor = match ($area) {
            'cap' => "cap-$child",
            'guardian' => $date ? "guardian-confirmations-$child-$date" : null,
            'transport' => $date && $direction ? "leg-$child-$date-$direction" : null,
            'professional' => $date ? "professional-$date" : null,
            'reservation' => $date ? "reservation-$child-$date" : null,
            'extension' => $date ? "extension-$child-$date" : null,
            'reduction' => $date ? "reduction-$date" :
                (($keys[$reason] ?? null) === 'plan' ? "reduction-finding-plan-$child" : null),
            'interoffice' => $date ? "interoffice-$date" : null,
        };
        if ($anchor) $href = explode('#', $href)[0].'#'.$anchor;
        $issue = IssueCatalog::has($code) ? IssueCatalog::describe($code, $values + ['date' => $date ?? $month],
            ['child_id' => $child, 'month' => $month, 'service_type' => $type]) : null;
        $scope = BillingFocus::scope($check, $keys);
        // 6区分（要修正・要確認・外部回答待ち・システム側の問題・対象外・確認済み）のうち、指摘に付く4区分。表示専用で、止める条件は level のまま
        $status = match (true) {
            $level === 'blocked' => 'fix',
            $code === 'provider_incomplete' => 'waiting',
            $scope === 'system' => 'system',
            default => 'confirm',
        };
        return [
            'status' => $status, 'blocks' => $level === 'blocked',
            'impact' => BillingGuide::text($level === 'blocked' ? 'worklist.impact_blocks' : 'worklist.impact_advisory'),
            'scope'=>$scope, 'code'=>$code, 'areaKey'=>$area,
            'area' => BillingGuide::text('preflight.areas.'.$area), 'level' => $level, 'date' => $date,
            'message' => $issue['what'] ?? self::message($area, $code, $values),
            'reason' => $reason, 'fix' => $issue['after'] ?? BillingGuide::text('preflight.fixes.'.$area),
            'href' => $code === 'reduction_monthly_recalculate' ? $issue['fixes'][0]['href'] : $href,
        ];
    }

    private static function message(string $area, string $code, array $values): string
    {
        return isset(BillingGuide::all()['ui']['preflight']['findings'][$area][$code])
            ? BillingGuide::text('preflight.findings.'.$area.'.'.$code, $values)
            : BillingGuide::text('preflight.fallback');
    }

    private static function href(string $area, int $child, string $month, ?string $type): string
    {
        $params = ['month' => $month, 'child_id' => $child];
        return match ($area) {
            'cap' => route('billing.cap-management.index', $params),
            'guardian' => route('billing.daily-records.index', $params + ['guardian' => 'pending']).'#guardian-confirmations',
            'transport' => route('billing.daily-records.index', $params + ['transport' => 'alerts']).'#transport-reconciliation',
            'professional' => route('billing.professional-support.index', $params),
            'reduction' => route('billing.reductions.index', $params + ['service_type' => $type]),
            'interoffice' => route('billing.interoffice-review.index', $params),
            'reservation' => route('billing.reservation-review.index', $params),
            'extension' => route('billing.extension-support.index', $params),
        };
    }
}
