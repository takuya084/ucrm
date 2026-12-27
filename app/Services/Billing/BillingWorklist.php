<?php

namespace App\Services\Billing;

/**
 * 請求ボードの「やること」一覧（表示専用の投影）。
 *
 * BillingAgenda が作った作業・事業所共通の項目・世帯の確認を、工程ごとに
 *   次の1操作 / 提出を止めている問題 / 止めない確認 / 外部の回答待ち
 * に分け、同じ原因の作業は1件にまとめて対象の児童を列挙する。
 * ここで作る区分・順番・文言は、どの書き込み処理の許可にも使わない（止める条件はサーバーの各検査のまま）。
 */
final class BillingWorklist
{
    /** 発生単位。小さいほど先に表示する（共通の原因を先に解決すると、児童ごとの判定にも反映される） */
    private const SCOPES = ['office' => 0, 'external' => 1, 'month' => 2, 'household' => 3, 'partner' => 4, 'child' => 5, 'day' => 6];

    /** 同じ画面でまとめて確認できる作業の種類と、その画面 */
    private const SHARED = ['guardian', 'reservation', 'transport', 'reduction', 'professional', 'extension'];

    public static function project(array $board): array
    {
        $month = $board['month'];
        $items = [];
        $add = function (array $item) use (&$items) {
            $key = $item['stage'].'|'.$item['group'];
            if (isset($items[$key])) {
                $existing = &$items[$key];
                foreach ($item['children'] as $child) {
                    $existing['children'][$child['id']] ??= ['count' => 0] + $child;
                    $existing['children'][$child['id']]['count'] = ($existing['children'][$child['id']]['count'] ?? 0) + ($child['count'] ?? 1);
                }
                $existing['count'] += $item['count'];
                $existing['rank'] = min($existing['rank'], $item['rank']);
                $existing['blocks'] = $existing['blocks'] || $item['blocks'];
                unset($existing);

                return;
            }
            $items[$key] = $item;
        };

        foreach ($board['rows'] as $row) {
            foreach (array_filter([$row['lead'] ?? null, ...($row['steps'] ?? [])]) as $task) {
                if (($task['mode'] ?? null) === 'action' || ($task['code'] ?? null) === 'nhif_household_pending') {
                    continue;
                }
                $add(self::fromTask($task, $row, $month));
            }
        }
        foreach ([$board['agenda']['current'] ?? null, ...($board['agenda']['pending'] ?? []), ...($board['agenda']['waiting'] ?? []), ...($board['agenda']['alerts'] ?? [])] as $task) {
            if (! $task || isset($task['child']) || ($task['mode'] ?? null) === 'action') {
                continue;
            }
            $add(self::fromTask($task, null, $month));
        }
        foreach (self::households($board) as $item) {
            $add($item);
        }
        foreach (self::common($board) as $item) {
            $add($item);
        }
        if ($item = self::reservation($board)) {
            $add($item);
        }

        $stages = [];
        foreach ($board['flow'] as $step) {
            $key = $step['key'];
            $here = array_values(array_filter($items, fn ($i) => $i['stage'] === $key));
            foreach ($here as &$item) {
                $item['children'] = array_values($item['children']);
                if (count($item['children']) > 1) {
                    $item['subject'] = implode('・', array_column($item['children'], 'name'));
                }
            }
            unset($item);
            usort($here, fn ($a, $b) => [! $a['blocks'], self::SCOPES[$a['scope']] ?? 9, $a['rank'], $a['title']]
                <=> [! $b['blocks'], self::SCOPES[$b['scope']] ?? 9, $b['rank'], $b['title']]);
            $blocking = array_values(array_filter($here, fn ($i) => $i['blocks'] && $i['status'] !== 'waiting'));
            $waiting = array_values(array_filter($here, fn ($i) => $i['status'] === 'waiting'));
            $advisory = array_values(array_filter($here, fn ($i) => ! $i['blocks'] && $i['status'] !== 'waiting'));
            $stages[$key] = [
                'next' => self::next($key, $blocking, $waiting, $board, $step),
                'blocking' => $blocking, 'advisory' => $advisory, 'waiting' => $waiting,
            ];
        }

        return ['stages' => $stages];
    }

    /** 次の1操作。止めている問題 → 工程の操作（締め・計算・確定など）→ 待ち → 完了の順。 */
    private static function next(string $stage, array $blocking, array $waiting, array $board, array $step): ?array
    {
        if ($blocking) {
            $item = $blocking[0];

            return ['kind' => 'fix', 'title' => $item['title'], 'subject' => $item['subject'], 'action' => $item['action'],
                'remaining' => count($blocking)];
        }
        $groups = array_filter([$board['agenda']['current'] ?? null, ...($board['agenda']['pending'] ?? [])],
            fn ($t) => $t && ($t['mode'] ?? null) === 'action' && ($t['stage'] ?? null) === $stage);
        if ($task = reset($groups)) {
            return ['kind' => 'action', 'title' => $task['title'], 'subject' => count($task['ids'] ?? []).'名',
                'action' => ['label' => $task['button'] ?? $task['title'], 'task' => $task], 'unverified' => $task['unverified'] ?? 0];
        }
        if ($waiting) {
            return ['kind' => 'waiting', 'title' => $waiting[0]['title'], 'subject' => $waiting[0]['subject'], 'action' => null,
                'remaining' => count($waiting)];
        }
        if ($step['total'] && $step['done'] === $step['total']) {
            return ['kind' => 'done', 'title' => null, 'subject' => null, 'action' => null];
        }

        return null;
    }

    private static function fromTask(array $task, ?array $row, string $month): array
    {
        $item = $task['item'] ?? [];
        $type = explode(':', $item['key'] ?? $task['key'])[0];
        $wait = isset($task['wait']);
        $blocking = ! $wait && (! empty($task['critical']) || ($item['kind'] ?? null) === 'fix' || ! empty($item['blocking']) || ($task['mode'] ?? null) === 'issue');
        $title = self::problem($task, $type);
        $scope = match (true) {
            $row === null && in_array($task['key'], ['office', 'bundle'], true) => 'office',
            $row === null => 'month',
            in_array($type, ['record', 'missing', 'changed', 'guardian', 'reservation', 'transport', 'professional', 'extension'], true) => 'day',
            in_array($type, ['cap', 'interoffice'], true) => 'partner',
            default => 'child',
        };
        $status = $wait ? 'waiting' : (in_array($type, ['guardian', 'cap', 'interoffice'], true) || ($task['mode'] ?? null) === 'notices' ? 'confirm' : ($blocking ? 'fix' : 'confirm'));
        $group = ($task['mode'] ?? '').':'.($task['code'] ?? $type).':'.$title
            .'|'.$status.'|'.(int)$blocking.'|'.($task['month'] ?? $month).'|'.($row['service_type'] ?? '');
        $children = $row ? [$row['child_id'] => ['id' => $row['child_id'], 'name' => $row['display_name'], 'count' => 1, 'task' => self::slim($task)]] : [];
        $shared = $row && in_array($type, self::SHARED, true) ? self::sharedHref($type, $month, $row['service_type'] ?? null) : null;
        $label = match (true) {
            ! empty($task['direct']) && ($task['code'] ?? null) === 'nhif_decision_code_missing' => '入力する',
            ! empty($task['direct']) => '修正する',
            $wait => null,
            in_array($type, ['record', 'missing'], true) => '入力する',
            default => $task['button'] ?? '確認する',
        };

        return [
            'key' => $task['stage'].'|'.$group, 'group' => $group, 'stage' => $task['stage'], 'scope' => $scope, 'status' => $status,
            'blocks' => $blocking, 'rank' => $task['rank'] ?? 50, 'title' => $title,
            'subject' => $row['display_name'] ?? ($task['name'] ?? ($task['month'] !== $month ? $task['month'] : null)),
            'count' => 1, 'children' => $children, 'why' => $task['why'] ?? null, 'due' => $task['due'] ?? null,
            'action' => $label ? ['label' => $label, 'task' => self::slim($task), 'href' => $shared] : null,
        ];
    }

    /** 短い問題名。日付や児童名は別の欄に出すので、ここには入れない。 */
    private static function problem(array $task, string $type): string
    {
        if (! empty($task['short'])) {
            return match ($task['code'] ?? null) {
                'nhif_decision_code_missing' => '支給決定区分が未入力',
                default => $task['short'],
            };
        }
        $title = trim(preg_replace('/^\d{4}-\d{2}-\d{2}\s*/u', '', (string) $task['title']));
        $title = preg_replace('/[\s　]+/u', ' ', $title);

        return match ($type) {
            'guardian' => empty($task['item']['blocking']) ? '保護者の実績確認が未記録' : '保護者と実績が相違',
            default => $title,
        };
    }

    private static function sharedHref(string $type, string $month, ?string $service): ?string
    {
        return match ($type) {
            'guardian' => route('billing.daily-records.index', ['month' => $month, 'guardian' => 'pending']).'#guardian-confirmations',
            'transport' => route('billing.daily-records.index', ['month' => $month, 'transport' => 'alerts']).'#transport-reconciliation',
            'reservation' => route('billing.reservation-review.index', ['month' => $month]),
            'reduction' => route('billing.reductions.index', ['month' => $month] + ($service ? ['service_type' => $service] : [])),
            'professional' => route('billing.professional-support.index', ['month' => $month]),
            'extension' => route('billing.extension-support.index', ['month' => $month]),
            default => null,
        };
    }

    /** 画面で作業を開くために必要な項目だけを渡す（説明文の重複を避ける）。 */
    private static function slim(array $task): array
    {
        return array_intersect_key($task, array_flip(['key', 'stage', 'mode', 'child', 'name', 'item', 'href', 'direct', 'ids',
            'target', 'index', 'code', 'export_id', 'month', 'wait', 'title', 'button']));
    }

    /** きょうだいの上限管理は世帯ごとに1件。対象か未確認の世帯は、確定・提出も止める。 */
    private static function households(array $board): array
    {
        $groups = [];
        foreach ($board['households'] ?? [] as $household) {
            if ($household['group'] !== null) {
                $groups[$household['group']][] = $household;
            }
        }
        $items = [];
        foreach ($groups as $group => $members) {
            $names = array_column($members, 'name');
            $managed = count(array_filter($members, fn ($m) => $m['status'] === 'managed'));
            $allManaged = $managed === count($members);
            foreach (['cap', 'submission'] as $stage) {
                $items[] = [
                    'key' => $stage.'|household:'.$group, 'group' => 'household:'.$group, 'stage' => $stage, 'scope' => 'household',
                    'status' => 'confirm', 'blocks' => true, 'rank' => 6, 'title' => $allManaged ? '世帯管理の対象・調整と提出方法の確認待ち'
                        : ($managed ? '世帯管理の対象と未確認の候補あり' : 'きょうだいの上限管理が対象か未確認'),
                    'subject' => implode('・', $names), 'count' => 1,
                    'children' => array_combine(array_column($members, 'child_id'), array_map(fn ($m) => ['id' => $m['child_id'], 'name' => $m['name'], 'count' => 1], $members)),
                    'why' => null, 'due' => null,
                    'action' => ['label' => $allManaged ? '登録内容を確認' : '世帯を確認', 'household' => $group],
                ];
            }
        }

        return $items;
    }

    /** 実績の工程での予約連携の状態。未連携・接続障害・取得失敗は日ごとに繰り返さず1件にする（予約なしは問題として出さない）。 */
    private static function reservation(array $board): ?array
    {
        $review = $board['reservation_review'] ?? [];
        $state = match (true) {
            ! ($review['configured'] ?? false) => 'unlinked',
            (bool) ($review['offline'] ?? false) => 'offline',
            (bool) ($review['failed'] ?? false) => 'failed',
            ($review['unchecked'] ?? 0) > 0 => 'unchecked',
            default => null,
        };
        if ($state === null) {
            return null;
        }

        return [
            'key' => 'actual|common:reservation', 'group' => 'common:reservation', 'stage' => 'actual', 'scope' => 'external',
            'status' => in_array($state, ['offline', 'failed'], true) ? 'system' : 'confirm', 'blocks' => false, 'rank' => 60,
            'title' => BillingGuide::text('worklist.reservation.'.$state), 'subject' => 'P-YOYAKU', 'count' => (int) ($review['unchecked'] ?? 0),
            'children' => [], 'why' => null, 'due' => null,
            'action' => ['label' => BillingGuide::text('worklist.reservation_open'), 'href' => route('billing.reservation-review.index', ['month' => $board['month']])],
        ];
    }

    /** 事業所・利用月・外部連携に共通の項目。児童ごとには繰り返さない。 */
    private static function common(array $board): array
    {
        $items = [];
        $review = $board['reservation_review'] ?? [];
        foreach ($board['common'] ?? [] as $entry) {
            if ($entry['system']) {
                $state = ! ($review['configured'] ?? false) ? 'unlinked' : (($review['offline'] ?? false) ? 'offline' : (($review['failed'] ?? false) ? 'failed' : 'unchecked'));
                foreach (['submission'] as $stage) {
                    $items[] = [
                        'key' => $stage.'|common:reservation', 'group' => 'common:reservation', 'stage' => $stage, 'scope' => 'external',
                        'status' => in_array($state, ['offline', 'failed'], true) ? 'system' : 'confirm', 'blocks' => (bool) $entry['blocks'], 'rank' => 60,
                        'title' => BillingGuide::text('worklist.reservation.'.$state), 'subject' => 'P-YOYAKU', 'count' => $entry['count'],
                        'children' => [], 'why' => null, 'due' => null,
                        'action' => ['label' => BillingGuide::text('worklist.reservation_open'), 'href' => $entry['href']],
                    ];
                }
                continue;
            }
            $items[] = [
                'key' => 'submission|common:'.$entry['key'], 'group' => 'common:'.$entry['key'], 'stage' => 'submission', 'scope' => 'office',
                'status' => 'confirm', 'blocks' => (bool) $entry['blocks'], 'rank' => 55,
                'title' => BillingGuide::text('worklist.reduction', ['count' => count($entry['items'])]),
                'subject' => BillingGuide::text('worklist.office'), 'count' => count($entry['items']), 'children' => [], 'why' => null, 'due' => null,
                'action' => ['label' => BillingGuide::text('worklist.reduction_open'), 'href' => $entry['href']],
            ];
        }

        return $items;
    }
}
