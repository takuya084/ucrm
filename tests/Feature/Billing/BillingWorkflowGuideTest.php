<?php

namespace Tests\Feature\Billing;

use App\Services\Billing\BillingWorkflowGuide;
use Carbon\Carbon;
use Tests\TestCase;

/** 「いまやること」の判定（BillingWorkflow::overview() の結果だけから決まる） */
class BillingWorkflowGuideTest extends TestCase
{
    private function task(string $key, string $label, array $extra = []): array
    {
        return $extra + ['key' => $key, 'label' => $label, 'done' => false, 'can_record' => true, 'reason' => null, 'waiting' => false];
    }

    private function step(int $no, string $status, ?string $deadline, array $tasks = []): array
    {
        return ['number' => $no, 'title' => 'STEP'.$no.'の作業', 'deadline' => $deadline, 'status' => $status, 'tasks' => $tasks];
    }

    private function overview(array $steps, ?int $periodId = 1, array $later = []): array
    {
        return ['month' => '2026-11', 'period_id' => $periodId, 'steps' => $steps, 'later' => $later + [
            'grant' => ['done' => false, 'can_record' => false, 'reason' => '支払決定額と日付を記録し、実際の入金を確認してください。'],
            'proxy' => [],
        ]];
    }

    private function summarize(array $overview, string $today): array
    {
        return app(BillingWorkflowGuide::class)->summarize($overview, Carbon::parse($today, 'Asia/Tokyo'));
    }

    public function test_points_to_first_recordable_task_of_the_first_unfinished_step_with_deadline(): void
    {
        $guide = $this->summarize($this->overview([
            $this->step(1, 'complete', '2026-11-30'),
            $this->step(2, 'waiting', '2026-12-03', [
                $this->task('list:1:9', '利用者負担額一覧表を受領済みとして記録', ['name' => '架空児童', 'party_name' => '架空併用先', 'waiting' => true]),
                $this->task('list:2:9', '利用者負担額一覧表を受領済みとして記録', ['name' => '架空児童2', 'party_name' => '架空併用先', 'waiting' => true, 'done' => true]),
            ]),
            $this->step(3, 'blocked', '2026-12-06', [$this->task('result:1', '管理結果を確認して請求へ反映', ['can_record' => false])]),
            $this->step(4, 'blocked', '2026-12-10'),
            $this->step(5, 'not_required', null),
        ]), '2026-12-01');

        $this->assertSame(2, $guide['step']);
        $this->assertSame('架空児童（架空併用先）：利用者負担額一覧表を受領済みとして記録', $guide['message']);
        $this->assertTrue($guide['waiting']);
        $this->assertFalse($guide['blocked']);
        $this->assertSame(1, $guide['remaining']);
        $this->assertSame(2, $guide['days_left']);
        $this->assertSame('soon', $guide['urgency']);
        // 完了・対象なしのステップには期限表示を出さない
        $this->assertArrayNotHasKey(1, $guide['deadlines']);
        $this->assertSame(['days_left' => 9, 'urgency' => null], $guide['deadlines'][4]);
    }

    public function test_blocked_step_explains_what_is_needed_first_and_reports_overdue(): void
    {
        $guide = $this->summarize($this->overview([
            $this->step(1, 'blocked', '2026-11-30', [$this->task('actual', '利用実績を確認して締める', ['can_record' => false, 'reason' => '未入力・不整合の実績があります。'])]),
            $this->step(2, 'not_required', '2026-12-03'),
        ], null), '2026-12-02');

        $this->assertSame(1, $guide['step']);
        $this->assertTrue($guide['blocked']);
        $this->assertSame('利用実績を確認して締める', $guide['message']);
        $this->assertSame('未入力・不整合の実績があります。', $guide['reason']);
        $this->assertSame(-2, $guide['days_left']);
        $this->assertSame('overdue', $guide['urgency']);
    }

    public function test_after_closing_actuals_without_a_billing_draft_the_next_action_is_calculation(): void
    {
        $guide = $this->summarize($this->overview([
            $this->step(1, 'complete', '2026-11-30', [$this->task('actual', '利用実績を確認して締める', ['done' => true])]),
            $this->step(2, 'blocked', '2026-12-03', [$this->task('list:1:9', '一覧表', ['can_record' => false, 'reason' => '月次請求を計算してください。'])]),
        ], null), '2026-12-01');

        $this->assertSame('calculate', $guide['phase']);
        $this->assertSame(2, $guide['step']);
        $this->assertStringStartsWith('月次請求を計算する', $guide['message']);
    }

    public function test_after_five_steps_waits_for_payment_then_proxy_notices_then_done(): void
    {
        $steps = [$this->step(1, 'complete', '2026-11-30'), $this->step(5, 'complete', null)];

        $payment = $this->summarize($this->overview($steps), '2026-12-20');
        $this->assertSame('later', $payment['phase']);
        $this->assertNull($payment['step']);
        $this->assertTrue($payment['blocked']);
        $this->assertStringContainsString('国保連からの入金', $payment['message']);

        $proxy = $this->summarize($this->overview($steps, 1, [
            'grant' => ['done' => true, 'can_record' => true, 'reason' => null],
            'proxy' => [$this->task('proxy:1', '代理受領通知書'), $this->task('proxy:2', '代理受領通知書', ['done' => true])],
        ]), '2027-01-20');
        $this->assertSame(1, $proxy['remaining']);
        $this->assertStringContainsString('代理受領通知書', $proxy['message']);

        $done = $this->summarize($this->overview($steps, 1, [
            'grant' => ['done' => true, 'can_record' => true, 'reason' => null],
            'proxy' => [$this->task('proxy:1', '代理受領通知書', ['done' => true])],
        ]), '2027-01-20');
        $this->assertTrue($done['all_done']);
    }
}
