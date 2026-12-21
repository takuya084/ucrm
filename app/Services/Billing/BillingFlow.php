<?php

namespace App\Services\Billing;

use Carbon\Carbon;

/**
 * 請求ボードの「流れの地図」と「月のカレンダー」を組み立てる。
 *
 * 表示のための集計だけを行う。請求額・提出可否・期限の判定は変更しない
 * （行の state は BillingBoard が決めたものをそのまま読む）。
 */
final class BillingFlow
{
    /** 月次請求の段階。BillingGuide::all()['stages'] のキーと一致させる。 */
    public const STAGES = [
        'actual', 'calculation', 'cap', 'submission', 'acceptance',
        'guardian_invoice', 'guardian_payment', 'grant', 'proxy',
    ];

    /** 行の state → その行が今いる段階。done はすべての段階を終えた行。 */
    private const ROW_STAGE = [
        'actual' => 'actual',
        'actual_error' => 'actual',
        'uncalculated' => 'calculation',
        'calculation_error' => 'calculation',
        'cap_wait' => 'cap',
        'certificate' => 'cap',
        'ready' => 'submission',
        'guardian_review' => 'submission',
        'output_error' => 'submission',
        'prepared' => 'submission',
        'rejected' => 'acceptance',
        'resubmission' => 'acceptance',
        'resubmission_wait' => 'acceptance',
        'correction' => 'acceptance',
        'correction_wait' => 'acceptance',
        'submitted' => 'guardian_invoice',
        'invoice' => 'guardian_invoice',
        'invoice_correction' => 'guardian_invoice',
        'unpaid' => 'guardian_payment',
        'grant_wait' => 'grant',
        'proxy' => 'proxy',
        'complete' => 'done',
    ];

    /** 直す作業が必要な state（地図では「問題あり」）。 */
    private const PROBLEM_STATES = ['actual_error', 'calculation_error', 'guardian_review', 'output_error', 'rejected', 'resubmission'];

    /** 行が今いる段階。保留・請求なしの行は流れの外に置く。 */
    public static function rowStage(array $row): ?string
    {
        if ($row['on_hold'] || $row['state'] === 'no_claim') {
            return null;
        }

        return self::ROW_STAGE[$row['state']] ?? null;
    }

    /**
     * 段階ごとの人数と状態を返す。
     *
     * @param  array  $rows  BillingBoard::state() の行（flow_stage 付与済み）
     * @param  string|null  $primaryAction  いま押すべき主ボタンの操作
     */
    public static function stages(array $rows, ?string $primaryAction): array
    {
        $guide = BillingGuide::all();
        $active = array_values(array_filter($rows, fn ($row) => $row['flow_stage'] !== null));
        $current = $primaryAction ? ($guide['actions'][$primaryAction]['stage'] ?? null) : null;
        $result = [];

        foreach (self::STAGES as $stage) {
            $scope = $stage === 'cap'
                ? array_values(array_filter($active, fn ($row) => self::usesCap($row)))
                : $active;
            $members = array_values(array_filter($scope, fn ($row) => self::isIn($row, $stage)));
            $completed = array_filter($scope, fn ($row) => self::completed($row, $stage));
            $done = count($completed);

            $result[] = [
                'key' => $stage,
                'title' => $guide['stages'][$stage]['title'],
                'summary' => $guide['stages'][$stage]['summary'],
                'done' => $done,
                'total' => count($scope),
                'scope_ids' => array_column($scope, 'child_id'),
                'completed_ids' => array_column($completed, 'child_id'),
                'child_ids' => array_column($members, 'child_id'),
                'status' => self::status($stage, $scope, $members, $done),
                'current' => $stage === $current,
            ];
        }

        return $result;
    }

    /**
     * 月のカレンダー。日付は config/billing_workflow.php の設定値だけを使う。
     * 国保連からの入金日は設定がないため、日付を出さず確認先だけを案内する。
     */
    public static function calendar(string $month, ?Carbon $today = null): array
    {
        $today = ($today ?? now('Asia/Tokyo'))->copy()->startOfDay();
        $next = Carbon::createFromFormat('!Y-m', $month, 'Asia/Tokyo')->addMonth();
        $items = [
            ['key' => 'close_from', 'date' => $next->copy()],
            ['key' => 'close_target', 'date' => $next->copy()->day(config('billing_workflow.close_target_day'))],
            ['key' => 'list', 'date' => $next->copy()->day(config('billing_workflow.list_day'))],
            ['key' => 'result', 'date' => $next->copy()->day(config('billing_workflow.result_day'))],
            ['key' => 'submission', 'date' => $next->copy()->day(config('billing_workflow.submission_day'))],
        ];
        usort($items, fn ($a, $b) => $a['date'] <=> $b['date']);

        return [
            'today' => $today->toDateString(),
            'items' => array_map(fn ($item) => [
                'key' => $item['key'],
                'date' => $item['date']->toDateString(),
                'label' => BillingGuide::text('calendar_'.$item['key']),
                'stage' => BillingGuide::all()['calendar'][$item['key']],
                'passed' => $item['date']->lt($today),
                'today' => $item['date']->equalTo($today),
                'days_left' => (int) $today->diffInDays($item['date'], false),
            ], $items),
        ];
    }

    // A return or correction changes the action, but proves nothing about earlier steps.
    private static function completed(array $row, string $stage): bool
    {
        $closed = $row['actual']['done'] && !$row['actual']['issues'];
        $calculated = $closed && $row['calculated'] && !in_array($row['progress'], ['calculation_error', 'uncalculated'], true)
            && $row['state'] !== 'uncalculated';
        return match ($stage) {
            'actual' => $closed,
            'calculation' => $calculated && !$row['reduction_unready'],
            'cap' => empty($row['household_pending']) && $calculated && $row['role']['role'] !== 'unknown' && !collect($row['tasks'])->contains('done', false),
            'submission' => $row['finalized'] && $row['submitted'],
            'acceptance' => $row['submitted'] && !$row['acceptance']['needed'] && $row['progress'] !== 'rejected'
                && !$row['returned'] && !$row['correction'],
            'guardian_invoice' => $row['invoice_id'] && $row['invoice_delivered'],
            'guardian_payment' => $row['guardian_received'] && !$row['overpayment'] && !($row['invoice_correction']['open'] ?? false),
            'grant' => $row['grant_ready'],
            'proxy' => $row['proxy_delivered'],
        };
    }

    private static function usesCap(array $row): bool
    {
        return !empty($row['household_pending']) || !empty($row['tasks']) || !empty($row['interoffice_alerts']) || in_array($row['state'], ['cap_wait', 'certificate'], true);
    }

    private static function isIn(array $row, string $stage): bool
    {
        if ($row['flow_stage'] === $stage) {
            return true;
        }

        // 受付結果の確認は、保護者への請求などと並行して残ることがある。
        return $stage === 'acceptance' && $row['acceptance']['needed'];
    }

    private static function status(string $stage, array $scope, array $members, int $done): string
    {
        if (!$scope) {
            return 'none';
        }
        if (array_filter($members, fn ($row) => in_array($row['state'], self::PROBLEM_STATES, true))) {
            return 'problem';
        }
        $working = array_filter($members, fn ($row) => (($row['kind'] ?? null) !== 'date'
            && (!in_array($row['state'], BillingBoardPresentation::WAITING_STATES, true) || ($row['kind'] ?? null) === 'ready'))
            || ($stage === 'acceptance' && $row['acceptance']['needed']));
        if ($working) {
            return 'active';
        }
        if ($members) {
            return 'waiting';
        }

        return $done === count($scope) ? 'complete' : 'upcoming';
    }
}
