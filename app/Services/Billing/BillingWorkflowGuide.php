<?php

namespace App\Services\Billing;

use Carbon\Carbon;

/**
 * 請求業務（5ステップ）の「いまやること」を1つに絞って返す。
 * 判定は BillingWorkflow::overview() の結果だけから行い、画面側に判定ロジックを書かない。
 */
final class BillingWorkflowGuide
{
    /** 期限まで何日以内なら「まもなく期限」とするか */
    public const SOON_DAYS = 2;

    public function summarize(array $overview, ?Carbon $today = null): array
    {
        $today ??= now('Asia/Tokyo')->startOfDay();

        $deadlines = [];
        foreach ($overview['steps'] as $step) {
            if (!$step['deadline'] || in_array($step['status'], ['complete', 'not_required'], true)) {
                continue;
            }
            $deadlines[$step['number']] = $this->deadlineInfo($step['deadline'], $today);
        }

        $base = ['month' => $overview['month'], 'deadlines' => $deadlines];
        $current = collect($overview['steps'])->first(fn ($s) => !in_array($s['status'], ['complete', 'not_required'], true));

        // 実績を締めたが請求の下書きが未作成：計算が次の作業
        $first = $overview['steps'][0];
        if ($first['status'] === 'complete' && !$overview['period_id'] && $current && $current['number'] > 1) {
            return $base + $this->stepInfo($current, $deadlines) + [
                'phase' => 'calculate', 'all_done' => false, 'blocked' => false, 'waiting' => false, 'remaining' => null,
                'message' => '月次請求を計算する（利用実績から請求の下書きを作ります）',
            ];
        }

        if ($current) {
            $pending = array_values(array_filter($current['tasks'], fn ($t) => !$t['done']));
            $recordable = array_values(array_filter($pending, fn ($t) => $t['can_record']));
            $target = $recordable[0] ?? $pending[0] ?? null;
            $waiting = $recordable !== [] && !array_filter($recordable, fn ($t) => !($t['waiting'] ?? false));

            return $base + $this->stepInfo($current, $deadlines) + [
                'phase' => 'step',
                'all_done' => false,
                'blocked' => $recordable === [],
                'waiting' => $waiting,
                'remaining' => count($pending),
                'message' => $target ? $this->describe($target) : $current['title'],
                'reason' => $recordable === [] ? ($target['reason'] ?? null) : null,
            ];
        }

        // 5ステップ完了後：国保連からの入金 → 代理受領通知の配布
        $later = $overview['later'];
        if (!$later['grant']['done']) {
            return $base + ['phase' => 'later', 'step' => null, 'all_done' => false,
                'blocked' => !$later['grant']['can_record'], 'waiting' => true, 'remaining' => 1,
                'message' => '国保連からの入金を確認して記録する（支払は請求月の翌月中旬）',
                'reason' => $later['grant']['can_record'] ? null : $later['grant']['reason']];
        }
        $proxy = array_values(array_filter($later['proxy'], fn ($t) => !$t['done']));
        if ($proxy !== []) {
            return $base + ['phase' => 'later', 'step' => null, 'all_done' => false, 'blocked' => false, 'waiting' => false,
                'remaining' => count($proxy), 'message' => '代理受領通知書を保護者へ配布して記録する'];
        }

        return $base + ['phase' => 'done', 'step' => null, 'all_done' => true, 'blocked' => false, 'waiting' => false,
            'remaining' => 0, 'message' => 'この月の請求業務はすべて完了しています'];
    }

    private function stepInfo(array $step, array $deadlines): array
    {
        return ['step' => $step['number'], 'title' => $step['title'], 'deadline' => $step['deadline']]
            + ($deadlines[$step['number']] ?? ['days_left' => null, 'urgency' => null]);
    }

    private function deadlineInfo(string $deadline, Carbon $today): array
    {
        $days = (int) $today->copy()->startOfDay()->diffInDays(Carbon::parse($deadline, 'Asia/Tokyo')->startOfDay(), false);

        return ['days_left' => $days, 'urgency' => $days < 0 ? 'overdue' : ($days <= self::SOON_DAYS ? 'soon' : null)];
    }

    private function describe(array $task): string
    {
        $who = $task['name'] ?? null;
        if ($who && !empty($task['party_name'])) {
            $who .= '（'.$task['party_name'].'）';
        }

        return $who ? $who.'：'.$task['label'] : $task['label'];
    }
}
