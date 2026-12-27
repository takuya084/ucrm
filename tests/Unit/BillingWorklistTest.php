<?php

namespace Tests\Unit;

use App\Services\Billing\BillingWorklist;
use Tests\TestCase;

/** 作業リストは表示専用の投影。入力の作業・共通項目・世帯から、工程ごとの次の操作と一覧を作る。 */
class BillingWorklistTest extends TestCase
{
    private function board(array $rows, array $extra = []): array
    {
        $flow = array_map(fn ($key) => ['key' => $key, 'title' => $key, 'done' => 0, 'total' => count($rows), 'scope_ids' => [], 'completed_ids' => []],
            ['actual', 'calculation', 'cap', 'submission', 'acceptance', 'guardian_invoice', 'guardian_payment', 'grant', 'proxy']);

        return $extra + ['month' => '2026-11', 'rows' => $rows, 'flow' => $flow, 'households' => [], 'common' => [],
            'reservation_review' => ['configured' => false], 'agenda' => ['current' => null, 'pending' => [], 'waiting' => [], 'alerts' => []]];
    }

    private function row(int $id, array $tasks): array
    {
        return ['child_id' => $id, 'display_name' => '架空児童'.$id, 'service_type' => 'houday', 'lead' => $tasks[0] ?? null, 'steps' => array_slice($tasks, 1)];
    }

    public function test_same_title_never_hides_a_blocker_behind_waiting_or_advisory_items(): void
    {
        $task = ['stage'=>'submission', 'key'=>'preflight', 'mode'=>'link', 'title'=>'書類を確認',
            'button'=>'確認する', 'rank'=>8, 'href'=>'/current'];
        $board = $this->board([
            $this->row(1, [['child'=>1, 'wait'=>'reply'] + $task]),
            $this->row(2, [['child'=>2] + $task]),
            $this->row(3, [['child'=>3, 'critical'=>true] + $task]),
        ]);
        $stage = BillingWorklist::project($board)['stages']['submission'];
        $this->assertSame('架空児童3', $stage['next']['subject']);
        foreach (['waiting'=>1, 'advisory'=>2, 'blocking'=>3] as $type=>$id) {
            $this->assertCount(1, $stage[$type]);
            $this->assertSame([$id], array_column($stage[$type][0]['children'], 'id'));
        }
    }

    public function test_blocked_preflight_is_a_fix_with_a_direct_link_and_comes_before_the_stage_action(): void
    {
        $fix = ['key' => 'preflight', 'stage' => 'submission', 'rank' => 8, 'title' => '迎えの加算が、利用実績に結び付いていません。', 'mode' => 'link',
            'critical' => true, 'short' => '送迎実績と送迎加算の不一致', 'direct' => 'https://example.test/transport#leg', 'href' => 'https://example.test/transport#leg', 'child' => 1, 'button' => '修正する'];
        $prepare = ['key' => 'prepare', 'stage' => 'submission', 'rank' => 52, 'title' => '確定して提出データを作る', 'mode' => 'action', 'ids' => [2], 'button' => '確定して提出データを作る', 'unverified' => 0];
        $board = $this->board([$this->row(1, [$fix]), $this->row(2, [])], ['agenda' => ['current' => $prepare, 'pending' => [], 'waiting' => [], 'alerts' => []]]);

        $stage = BillingWorklist::project($board)['stages']['submission'];

        $this->assertSame('fix', $stage['next']['kind']);
        $this->assertSame('送迎実績と送迎加算の不一致', $stage['next']['title']);
        $this->assertSame('架空児童1', $stage['next']['subject']);
        $this->assertSame('修正する', $stage['next']['action']['label']);
        $this->assertSame('https://example.test/transport#leg', $stage['next']['action']['task']['direct']);
        $this->assertCount(1, $stage['blocking']);
        $this->assertSame('fix', $stage['blocking'][0]['status']);
    }

    public function test_registered_household_is_pending_allocation_not_an_unknown_candidate(): void
    {
        $board = $this->board([$this->row(3, []), $this->row(4, [])], ['households' => [
            ['child_id'=>3, 'name'=>'架空児童Ｃ', 'group'=>3, 'status'=>'managed'],
            ['child_id'=>4, 'name'=>'架空児童Ｄ', 'group'=>3, 'status'=>'managed'],
        ]]);
        $stages = BillingWorklist::project($board)['stages'];
        foreach (['cap', 'submission'] as $key) {
            $this->assertCount(1, $stages[$key]['blocking']);
            $item = $stages[$key]['blocking'][0];
            $this->assertSame('世帯管理の対象・調整と提出方法の確認待ち', $item['title']);
            $this->assertTrue($item['blocks']);
            $this->assertSame([3, 4], array_column($item['children'], 'id'));
        }
    }

    public function test_household_is_one_item_per_household_in_cap_and_submission_and_blocks(): void
    {
        $board = $this->board([$this->row(3, []), $this->row(4, [])], ['households' => [
            ['child_id' => 3, 'name' => '架空児童Ｃ', 'group' => 3, 'status' => 'unknown'],
            ['child_id' => 4, 'name' => '架空児童Ｄ', 'group' => 3, 'status' => 'unknown'],
        ]]);

        $stages = BillingWorklist::project($board)['stages'];

        foreach (['cap', 'submission'] as $key) {
            $this->assertCount(1, $stages[$key]['blocking']);
            $this->assertSame('household', $stages[$key]['blocking'][0]['scope']);
            $this->assertSame('架空児童Ｃ・架空児童Ｄ', $stages[$key]['blocking'][0]['subject']);
            $this->assertSame([3, 4], array_column($stages[$key]['blocking'][0]['children'], 'id'));
        }
        $this->assertSame([], $stages['actual']['blocking']);
    }

    public function test_unlinked_reservation_and_office_reduction_appear_once_without_repeating_per_child(): void
    {
        $board = $this->board(array_map(fn ($id) => $this->row($id, []), range(1, 50)), ['common' => [
            ['key' => 'reservation', 'system' => true, 'href' => 'https://example.test/r', 'items' => ['unavailable' => 'system'], 'blocks' => false, 'count' => 50],
            ['key' => 'reduction:houday', 'system' => false, 'href' => 'https://example.test/d', 'items' => ['a' => 'month', 'b' => 'facility'], 'blocks' => false, 'count' => 50],
        ]]);

        $advisory = BillingWorklist::project($board)['stages']['submission']['advisory'];

        $this->assertCount(2, $advisory);
        $this->assertSame(['office', 'external'], array_column($advisory, 'scope'));
        $this->assertSame('未連携のため、予約との照合なし', $advisory[1]['title']);
        $this->assertSame('confirm', $advisory[1]['status']);
        $this->assertSame('減算の根拠 2項目が未登録', $advisory[0]['title']);
    }

    public function test_connection_failure_is_a_system_problem_not_a_per_day_check(): void
    {
        $board = $this->board([$this->row(1, [])], ['reservation_review' => ['configured' => true, 'offline' => true], 'common' => [
            ['key' => 'reservation', 'system' => true, 'href' => 'https://example.test/r', 'items' => ['unavailable' => 'system'], 'blocks' => false, 'count' => 1],
        ]]);

        $item = BillingWorklist::project($board)['stages']['submission']['advisory'][0];

        $this->assertSame('system', $item['status']);
        $this->assertSame('接続できないため、予約との照合を保留', $item['title']);
        $actual = BillingWorklist::project($board)['stages']['actual'];
        $this->assertCount(1, $actual['advisory']);
        $this->assertSame('system', $actual['advisory'][0]['status']);
    }

    public function test_preflight_findings_get_one_of_the_six_statuses_with_an_impact(): void
    {
        $finding = fn (array $check) => \App\Services\Billing\BillingPreflightPresentation::findingFor(
            $check + ['date' => '2026-11-04', 'values' => [], 'reason' => null], ['id' => 1, 'service_type' => 'houday'], '2026-11');

        $blocked = $finding(['area' => 'transport', 'level' => 'blocked', 'code' => 'unsupported_claim']);
        $this->assertSame('fix', $blocked['status']);
        $this->assertTrue($blocked['blocks']);
        $this->assertSame('提出を止めています', $blocked['impact']);

        $review = $finding(['area' => 'guardian', 'level' => 'review', 'code' => 'guardian_pending']);
        $this->assertSame('confirm', $review['status']);
        $this->assertFalse($review['blocks']);
        $this->assertSame('提出は止まりません。確認するまで未確認として残ります', $review['impact']);

        $system = $finding(['area' => 'reservation', 'level' => 'unknown', 'code' => 'unavailable']);
        $this->assertSame('system', $system['status']);

        $waiting = $finding(['area' => 'interoffice', 'level' => 'unknown', 'code' => 'provider_incomplete']);
        $this->assertSame('waiting', $waiting['status']);
    }
}
