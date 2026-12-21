<?php

namespace App\Services\Billing;

use Illuminate\Validation\ValidationException;

final class BillingAcknowledgement
{
    /** Local items count separately. Shared evidence counts once in the selected batch. */
    public static function items(array $row): array
    {
        $items = [];
        foreach ($row['checks'] as $index => $check) {
            if (!in_array($check['level'], ['unknown', 'review'], true)) continue;
            $scope = BillingFocus::scope($check, $row['reductionKeys'] ?? []);
            $key = match ($scope) {
                'system' => 'reservation',
                'facility', 'month' => 'reduction:'.$row['service_type'].':'.$row['reductionKeys'][$check['reason']],
                default => 'child:'.$row['id'].':'.$index,
            };
            $items[$key] = $check['area'];
        }
        return $items;
    }

    public static function summary(iterable $rows): array
    {
        $items = $basis = [];
        foreach ($rows as $row) {
            if ($row['past'] || (!$row['checks'] && !$row['days'])) continue;
            $items += self::items($row);
            $basis[$row['id']] = $row['basis'];
        }
        return $items ? ['acknowledged' => count($items), 'ack_basis' => $basis] : [];
    }

    public static function verify(array $expected, array $data): void
    {
        $actual = $data['ack_basis'] ?? [];
        $basis = $expected['ack_basis'] ?? [];
        ksort($basis);
        ksort($actual);
        if ((int)($data['acknowledged'] ?? 0) !== ($expected['acknowledged'] ?? 0)
            || $actual !== $basis) {
            throw ValidationException::withMessages(['data.acknowledged' => '確認内容が一致しません。再読込して対象者と未確認項目を照合してください。']);
        }
    }
}
