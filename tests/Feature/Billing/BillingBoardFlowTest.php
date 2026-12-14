<?php

namespace Tests\Feature\Billing;

use App\Models\{Facility, Staff, User};
use App\Services\Billing\{BillingBoard, BillingFlow, BillingGuide};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Storage};
use Tests\TestCase;

/** フェーズ4：流れの地図・カレンダー・操作前後の説明・用語集・説明の量。 */
class BillingBoardFlowTest extends TestCase
{
    use RefreshDatabase;

    private Facility $facility;
    private array $fixture;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-08-02 12:00:00', 'Asia/Tokyo'));
        $this->facility = Facility::create(['name' => '架空フロー施設', 'facility_code' => '1234567890', 'area_category_code' => '01', 'capacity_per_day' => 10, 'area_unit_price' => 10, 'billing_type' => 'free', 'is_active' => true]);
        $this->user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $this->user->id, 'name' => '架空請求担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->user);
        require_once base_path('tests/Fixtures/guardian-print.php');
        $this->fixture = guardianPrintFixture($this->facility, 3);
        $this->fixture['period']->update(['status' => 'draft']);
        $this->fixture['period']->billingDetails()->get()->each(fn ($d) => $d->update(['status' => 'draft']));
        foreach ($this->fixture['invoices'] as $invoice) {
            $invoice->update(['paid_amount' => 0, 'paid_at' => null, 'payment_status' => 'unpaid']);
        }
        config(['billing_workflow.required' => true]);
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function state(): array
    {
        return app(BillingBoard::class)->state($this->facility->id, '2026-07');
    }

    private function ids(): array
    {
        return array_map(fn ($child) => $child->id, $this->fixture['children']);
    }

    private function act(string $action, array $ids)
    {
        $rows = collect($this->state()['rows'])->keyBy('child_id');

        return $this->post('/billing/workflow/action', ['month' => '2026-07', 'action' => $action, 'child_ids' => $ids,
            'tokens' => collect($ids)->mapWithKeys(fn ($id) => [$id => $rows[$id]['token']])->all(), 'confirmed' => true]);
    }

    public function test_flow_map_shows_all_nine_stages_with_server_side_counts_and_the_current_stage(): void
    {
        $state = $this->state();
        $flow = collect($state['flow'])->keyBy('key');

        $this->assertSame(BillingFlow::STAGES, $flow->keys()->all());
        $this->assertSame('close', $state['primary']['action']);
        $this->assertTrue($flow['actual']['current']);
        $this->assertSame(1, $flow->where('current', true)->count());
        $this->assertSame('active', $flow['actual']['status']);
        $this->assertEqualsCanonicalizing($this->ids(), $flow['actual']['child_ids']);
        $this->assertSame(['done' => 0, 'total' => 3], ['done' => $flow['actual']['done'], 'total' => $flow['actual']['total']]);
        foreach ($flow as $stage) {
            $this->assertContains($stage['status'], ['complete', 'active', 'waiting', 'problem', 'upcoming', 'none']);
            $this->assertNotEmpty($stage['summary']);
            $this->assertSame(BillingGuide::all()['stages'][$stage['key']]['title'], $stage['title']);
        }
        // 後の段階はまだ誰も来ていない。上限管理は対象児童がいなくても消さずに残す。
        $this->assertSame('upcoming', $flow['proxy']['status']);
        $this->assertArrayHasKey('cap', $flow->all());
    }

    public function test_each_row_belongs_to_one_stage_and_stage_members_match_rows(): void
    {
        $this->act('close', $this->ids())->assertRedirect()->assertSessionHasNoErrors();
        $state = $this->state();
        $rows = collect($state['rows'])->keyBy('child_id');

        foreach ($rows as $row) {
            $this->assertContains($row['flow_stage'], [...BillingFlow::STAGES, 'done']);
        }
        foreach ($state['flow'] as $stage) {
            foreach ($stage['child_ids'] as $id) {
                $this->assertTrue($rows[$id]['flow_stage'] === $stage['key'] || ($stage['key'] === 'acceptance' && $rows[$id]['acceptance']['needed']));
            }
        }
        $actual = collect($state['flow'])->firstWhere('key', 'actual');
        $this->assertSame(3, $actual['done']);
        $this->assertSame('complete', $actual['status']);
    }

    public function test_every_board_state_maps_to_a_stage_and_held_or_no_claim_stays_outside(): void
    {
        foreach (['actual', 'actual_error', 'calculation_error', 'uncalculated', 'cap_wait', 'certificate', 'ready', 'output_error', 'prepared', 'rejected', 'submitted', 'invoice', 'unpaid', 'grant_wait', 'proxy', 'resubmission', 'resubmission_wait', 'correction', 'correction_wait', 'invoice_correction', 'complete'] as $state) {
            $this->assertNotNull(BillingFlow::rowStage(['on_hold' => false, 'state' => $state]), $state);
        }
        $this->assertNull(BillingFlow::rowStage(['on_hold' => true, 'state' => 'actual']));
        $this->assertNull(BillingFlow::rowStage(['on_hold' => false, 'state' => 'no_claim']));
    }

    public function test_map_without_cap_children_marks_cap_as_not_applicable_instead_of_hiding_it(): void
    {
        $row = [
            'child_id' => 1, 'on_hold' => false, 'state' => 'ready', 'progress' => 'ready',
            'flow_stage' => 'submission', 'tasks' => [], 'acceptance' => ['needed' => false],
            'actual' => ['done' => true, 'issues' => []], 'calculated' => true, 'reduction_unready' => false,
            'finalized' => false, 'submitted' => false, 'invoice_id' => null, 'guardian_received' => false,
            'grant_ready' => false, 'proxy_delivered' => false,
        ];
        $flow = collect(BillingFlow::stages([$row], 'prepare'))->keyBy('key');

        $this->assertSame('none', $flow['cap']['status']);
        $this->assertSame(0, $flow['cap']['total']);
        $this->assertSame('active', $flow['submission']['status']);
        $this->assertTrue($flow['submission']['current']);
        $this->assertSame('complete', $flow['calculation']['status']);
    }

    public function test_calendar_uses_only_configured_days_and_marks_today(): void
    {
        config(['billing_workflow.list_day' => 4]);
        $calendar = BillingFlow::calendar('2026-07');
        $items = collect($calendar['items'])->keyBy('key');

        $this->assertSame('2026-08-02', $calendar['today']);
        $this->assertSame('2026-08-01', $items['close_from']['date']);
        $this->assertTrue($items['close_from']['passed']);
        $this->assertSame('2026-08-02', $items['close_target']['date']);
        $this->assertTrue($items['close_target']['today']);
        $this->assertSame('2026-08-04', $items['list']['date']);
        $this->assertSame(2, $items['list']['days_left']);
        $this->assertSame('2026-08-10', $items['submission']['date']);
        $this->assertSame(['close_from', 'close_target', 'list', 'result', 'submission'], array_column($calendar['items'], 'key'));
        // 国保連の入金日は設定値がないため、日付を作らない。
        $this->assertArrayNotHasKey('grant', $items->all());
    }

    public function test_after_action_message_names_what_was_done_where_it_sits_and_what_comes_next(): void
    {
        $this->act('close', $this->ids())->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/billing/workflow?month=2026-07')->assertOk()->assertInertia(fn ($page) => $page
            ->where('board.last_action.action', 'close')
            ->where('board.last_action.stage', 'actual')
            ->where('board.last_action.stage_title', BillingGuide::all()['stages']['actual']['title'])
            ->where('board.last_action.done', '3名の利用実績を締めました。')
            ->where('board.last_action.outside', BillingGuide::all()['actions']['close']['after_outside'])
            ->where('board.last_action.next', BillingGuide::text('php_36621d7431')));

        // 案内は直後の1回だけ。再表示では出さない。
        $this->get('/billing/workflow?month=2026-07')->assertInertia(fn ($page) => $page->where('board.last_action', null));
    }

    public function test_every_board_action_has_before_and_after_explanations(): void
    {
        $guide = BillingGuide::all();
        foreach (['close', 'calculate', 'prepare', 'send', 'invoice', 'hold', 'release', 'receipt', 'payment', 'grant', 'deliver', 'proxy'] as $action) {
            foreach (['changes', 'undo', 'next_outside', 'why_now', 'done'] as $field) {
                $this->assertNotEmpty($guide['actions'][$action][$field], $action.':'.$field);
            }
            $after = BillingGuide::afterAction($action, 2, null);
            $this->assertSame($guide['actions'][$action]['stage'], $after['stage']);
            $this->assertStringNotContainsString('{count}', $after['done']);
        }
        foreach (BillingFlow::STAGES as $stage) {
            $this->assertArrayHasKey($stage, $guide['stages']);
        }
        foreach ($guide['calendar'] as $stage) {
            $this->assertArrayHasKey($stage, $guide['stages']);
        }
        $this->assertNull(BillingGuide::afterAction('unknown', 1, null));
    }

    public function test_glossary_covers_the_required_terms(): void
    {
        $glossary = BillingGuide::all()['glossary'];
        foreach (['上限管理', '上限管理事業所', '利用者負担額一覧表', '上限額管理結果票', '代理受領', '返戻', '過誤', '月遅れ', '支給量', '算定', '加算', '減算', '国保連', '電子請求受付システム'] as $term) {
            $this->assertNotEmpty($glossary[$term] ?? null, $term);
            $this->assertStringNotContainsString('{', $glossary[$term]);
        }
    }

    public function test_detail_mode_starts_detailed_and_changes_only_the_signed_in_users_setting(): void
    {
        $other = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $other->id, 'name' => '架空別職員', 'role' => 'admin', 'is_active' => true]);

        $this->get('/billing/workflow?month=2026-07')->assertInertia(fn ($page) => $page->where('guideDetail', true));
        $this->patch('/billing/workflow/guide-mode', ['detail' => false])->assertRedirect();

        $this->assertFalse((bool) $this->user->fresh()->billing_guide_detail);
        $this->assertTrue((bool) $other->fresh()->billing_guide_detail);
        $this->get('/billing/workflow?month=2026-07')->assertInertia(fn ($page) => $page->where('guideDetail', false));

        $this->patch('/billing/workflow/guide-mode', ['detail' => 'maybe'])->assertSessionHasErrors('detail');
        $this->assertFalse((bool) $this->user->fresh()->billing_guide_detail);
    }

    public function test_flow_projection_does_not_write_anything(): void
    {
        $before = [DB::table('audit_logs')->count(), DB::table('billing_child_cases')->count(), DB::table('billing_details')->sum('total_amount')];
        $this->state();
        $this->get('/billing/workflow?month=2026-07')->assertOk();
        $this->assertSame($before, [DB::table('audit_logs')->count(), DB::table('billing_child_cases')->count(), DB::table('billing_details')->sum('total_amount')]);
    }
}
