<?php
namespace Tests\Feature\Billing;

use App\Models\{BillingChildCase, BillingDetail, BillingExport, BillingWorkflowEvent, Child, ExternalFacility, Facility, GuardianInvoice, RecipientCertificate, ServiceCodeMaster, Staff, User};
use App\Services\Billing\{BillingBoard, BillingPractice, BillingWorkflow, GuardianInvoiceCorrection};
use App\Support\BillingPracticeData;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Route, Storage};
use Tests\TestCase;

/** Handoff phase 6: billing tutorial scenarios (demo only), the personal checklist and the experience record. */
class BillingPracticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-05 12:00:00', 'Asia/Tokyo'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    /** Test-only synthetic master, like tests/Fixtures/guardian-print.php. The practice creator never creates one. */
    private function syntheticMaster(): void
    {
        ServiceCodeMaster::create(['revision_date' => '2026-01-01', 'service_type' => 'houday', 'service_code' => '999902',
            'service_name' => '架空の練習確認用基本報酬', 'unit_count' => 100, 'category' => 'base', 'valid_from' => '2026-01-01']);
    }

    private function practice(): array
    {
        $this->syntheticMaster();
        return app(BillingPracticeData::class)->create('2026-11', str_repeat('p', 24));
    }

    public function test_unfinished_months_cannot_create_or_retire_a_practice_facility(): void
    {
        $service = app(BillingPracticeData::class);
        foreach (['2026-12', '2027-01'] as $month) {
            try {
                $service->create($month, str_repeat('p', 24));
                $this->fail('Unfinished practice month accepted');
            } catch (\RuntimeException $e) {
                $this->assertSame('practice_month_not_ended', $e->getMessage());
            }
        }
        $this->practice();
        $before = Facility::where('name', BillingPractice::FACILITY)->sole()->getRawOriginal();
        $admin = User::where('email', BillingPracticeData::EMAIL)->sole()->getRawOriginal();
        $this->expectExceptionMessage('practice_month_not_ended');
        try {
            $service->reset('2026-12', str_repeat('r', 24));
        } finally {
            $this->assertSame($before, Facility::where('name', BillingPractice::FACILITY)->sole()->getRawOriginal());
            $this->assertSame($admin, User::where('email', BillingPracticeData::EMAIL)->sole()->getRawOriginal());
        }
    }

    private function member(Facility $facility, string $role = 'admin'): User
    {
        $user = User::factory()->create();
        Staff::create(['facility_id' => $facility->id, 'user_id' => $user->id, 'name' => '架空職員'.$user->id, 'role' => $role, 'is_active' => true]);
        return $user;
    }

    private function facility(string $name = '架空の本番事業所'): Facility
    {
        return Facility::create(['designated_date' => '2020-04-01', 'service_type' => 'houday', 'name' => $name, 'facility_code' => '1234567890', 'area_category_code' => '01', 'capacity_per_day' => 10, 'billing_type' => 'free', 'is_active' => true]);
    }

    public function test_practice_data_never_creates_service_codes_and_refuses_without_a_loaded_master(): void
    {
        try {
            app(BillingPracticeData::class)->create('2026-11', str_repeat('p', 24));
            $this->fail('expected refusal');
        } catch (\RuntimeException $e) {
            $this->assertSame('service_code_master_missing', $e->getMessage());
        }
        $this->assertDatabaseMissing('facilities', ['name' => BillingPractice::FACILITY]);
        $this->syntheticMaster();
        $before = ServiceCodeMaster::count();
        app(BillingPracticeData::class)->create('2026-11', str_repeat('p', 24));
        $this->assertSame($before, ServiceCodeMaster::count());
        $this->expectExceptionMessage('demo_already_exists_no_overwrite');
        app(BillingPracticeData::class)->create('2026-11', str_repeat('p', 24));
    }

    public function test_practice_facility_has_one_fictitious_child_group_per_scenario_and_is_isolated(): void
    {
        $other = $this->facility();
        $receipt = $this->practice();
        $facility = Facility::findOrFail($receipt['facility_id']);
        $children = Child::where('facility_id', $facility->id)->pluck('name');
        foreach (collect(BillingPractice::scenarios())->whereNotNull('scene') as $scenario) {
            $this->assertTrue($children->contains(fn ($name) => str_starts_with($name, $scenario['child'])), $scenario['child']);
        }
        $this->assertTrue($children->every(fn ($name) => str_starts_with($name, '【練習】')));
        $this->assertSame(0, Child::where('facility_id', $other->id)->count());

        $state = app(BillingBoard::class)->state($facility->id, '2026-11');
        $rows = collect($state['rows'])->keyBy('name');
        $this->assertSame('【練習】月遅れ 01', $state['late'][0]['name']);
        $this->assertTrue($state['late'][0]['held']);
        $this->assertFalse($rows->has('【練習】月遅れ 01'));
        $this->assertSame(['actual'], $rows->pluck('state')->unique()->values()->all());
        $this->assertSame([], app(BillingBoard::class)->state($other->id, '2026-11')['rows']);
    }

    private int $practiceFacility;

    private function rows(string $month = '2026-11')
    {
        return collect(app(BillingBoard::class)->state($this->practiceFacility, $month)['rows'])->keyBy('child_id');
    }

    private function child(string $prefix): int
    {
        return (int) Child::where('facility_id', $this->practiceFacility)->where('name', 'like', $prefix.'%')->orderBy('id')->value('id');
    }

    private function boardAction(string $action, array $ids, array $data = [], string $month = '2026-11'): void
    {
        $rows = $this->rows($month);
        if ($action === 'prepare') {
            $data += \App\Services\Billing\BillingAcknowledgement::summary(
                app(\App\Services\Billing\BillingPreflight::class)->assess(
                    \App\Models\Facility::findOrFail($this->practiceFacility), $month, $ids));
        }
        $this->postJson('/billing/workflow/action', ['month' => $month, 'action' => $action, 'child_ids' => $ids,
            'tokens' => collect($ids)->mapWithKeys(fn ($id) => [$id => $rows[$id]['token']])->all(), 'confirmed' => true, 'data' => $data])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    private function workflowRecord(string $key, array $data = []): void
    {
        $overview = app(BillingWorkflow::class)->overview($this->practiceFacility, '2026-11', false);
        $task = collect($overview['steps'])->flatMap(fn ($step) => $step['tasks'])->firstWhere('key', $key);
        $this->assertNotNull($task, $key);
        $this->postJson('/billing/workflow/record', ['month' => '2026-11', 'key' => $key, 'token' => $task['token'], 'revision' => $overview['revision'], 'confirmed' => true, 'data' => $data])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    /** Walks every scenario in the documented order with the same endpoints the board uses. */
    public function test_every_practice_scenario_can_be_completed_on_the_board_and_counts_only_as_practice(): void
    {
        Storage::fake('local');
        $this->seed(\Database\Seeders\ServiceCodeMasterSeeder::class); // Demo-like master; the creator itself never adds codes.
        $receipt = app(BillingPracticeData::class)->create('2026-11', str_repeat('p', 24));
        $this->practiceFacility = $receipt['facility_id'];
        $this->actingAs(User::where('email', BillingPracticeData::EMAIL)->firstOrFail());
        $board = fn (string $month = '2026-11') => app(BillingBoard::class)->state($this->practiceFacility, $month);
        $state = fn (int $id) => [$this->rows()[$id]['state'], $this->rows()[$id]['label'], $this->rows()[$id]['filter_group']];

        // Basics: the main button closes everyone, then calculates everyone.
        $this->assertSame(['close', '実績を締める'], [$board()['primary']['action'], $board()['primary']['label']]);
        $this->boardAction('close', $board()['primary']['ids']);
        $this->assertSame(['calculate', '請求を計算する'], [$board()['primary']['action'], $board()['primary']['label']]);
        $this->boardAction('calculate', $board()['primary']['ids']);
        [$renewal, $quantity, $correction] = [$this->child('【練習】受給者証の更新月'), $this->child('【練習】支給量の超過'), $this->child('【練習】入金後の訂正')];
        [$other, $self] = [$this->child('【練習】他事業所が上限管理'), $this->child('【練習】自事業所が上限管理')];
        $this->assertSame(['calculation_error', '計算条件を確認', 'attention'], $state($renewal));
        $this->assertSame(['output_error', '提出前の確認', 'attention'], $state($quantity));
        $this->assertSame('detail', $this->rows()[$quantity]['action']);
        $this->assertSame(['ready', '提出可', 'attention'], $state($correction));
        $this->assertSame(['cap_wait', '上限管理の対応', 'waiting'], $state($other));
        $this->assertSame(['cap_wait', '上限管理待ち', 'waiting'], $state($self));

        // Certificate renewal: the steps quote the practice certificate's values; they must match the data.
        $old = RecipientCertificate::where('child_id', $renewal)->sole();
        $steps = implode("\n", BillingPractice::scenarios()['certificate_renewal']['steps']);
        foreach (['「'.$old->municipality_code.'」', '「'.$old->monthly_limit.'」', '「'.$old->copayment_rate.'」', '「'.$old->copayment_cap_monthly.'」'] as $value) $this->assertStringContainsString($value, $steps);
        $this->assertSame(\App\Services\Billing\BillingGuide::text('certificate_add'), $this->rows()[$renewal]['issue']['fixes'][0]['label']);
        RecipientCertificate::create(['child_id' => $renewal, 'service_type' => 'houday', 'status' => 'active', 'valid_from' => '2026-11-01', 'valid_to' => '2027-10-31',
            'certificate_number' => $old->certificate_number, 'decision_service_code' => '631000', 'municipality_code' => '999999', 'monthly_limit' => 15, 'copayment_rate' => 10, 'copayment_cap_monthly' => 4600]);
        $this->assertSame(['uncalculated', '計算待ち'], array_slice($state($renewal), 0, 2));
        $this->boardAction('calculate', [$renewal]);
        $this->assertSame(['ready', '提出可'], array_slice($state($renewal), 0, 2));

        // Supply quantity.
        $this->assertSame('quantity_exceeded', $this->rows()[$quantity]['issue']['code']);
        $this->assertContains(\App\Services\Billing\BillingGuide::text('quantity_fix_certificate'), array_column($this->rows()[$quantity]['issue']['fixes'], 'label'));
        RecipientCertificate::where('child_id', $quantity)->sole()->update(['monthly_limit' => 8]);
        $this->assertSame(['uncalculated', '計算待ち'], array_slice($state($quantity), 0, 2));
        $this->boardAction('calculate', [$quantity]);
        $this->assertSame(['ready', '提出可'], array_slice($state($quantity), 0, 2));

        // Guardian correction after payment.
        RecipientCertificate::where('child_id', $correction)->sole()->update(['copayment_cap_monthly' => 4600]);
        $this->assertSame(['uncalculated', '計算待ち'], array_slice($state($correction), 0, 2));
        $this->boardAction('calculate', [$correction]);
        $this->assertSame(['calculation_error', '計算条件を確認'], array_slice($state($correction), 0, 2));
        $this->assertSame('paid_copayment_change', $this->rows()[$correction]['issue']['code']);
        $this->assertContains(\App\Services\Billing\BillingGuide::text('correction_start_link'), array_column($this->rows()[$correction]['issue']['fixes'], 'label'));
        $invoice = GuardianInvoice::where('child_id', $correction)->sole();
        $original = $invoice->getRawOriginal();
        $service = app(GuardianInvoiceCorrection::class);
        $record = function (string $kind, array $extra = []) use ($invoice, $service) {
            $state = $service->state($this->practiceFacility, $invoice->fresh());
            $this->post('/billing/workflow/invoices/'.$invoice->id.'/correction', ['kind' => $kind, 'token' => $state['token'], 'row_token' => $service->proposal($this->practiceFacility, $invoice->fresh())['row_token'],
                'proposal_id' => $state['proposal_id'], 'confirmed' => true] + $extra)->assertRedirect()->assertSessionHasNoErrors();
        };
        $this->assertSame('opened', $service->state($this->practiceFacility, $invoice)['next_kind']);
        $record('opened', ['after' => $service->proposal($this->practiceFacility, $invoice)['after'], 'reason' => '【練習】原本と照合']);
        $this->assertSame('notified', $service->state($this->practiceFacility, $invoice->fresh())['next_kind']);
        $record('notified', ['date' => '2026-12-05']);
        $this->assertSame('refund', $service->state($this->practiceFacility, $invoice->fresh())['next_kind']);
        $record('refund', ['amount' => -$service->state($this->practiceFacility, $invoice->fresh())['balance'], 'date' => '2026-12-05']);
        $this->assertSame(['closed', 0], [$service->state($this->practiceFacility, $invoice->fresh())['next_kind'], $service->state($this->practiceFacility, $invoice->fresh())['balance']]);
        $record('closed');
        $this->assertTrue($service->state($this->practiceFacility, $invoice->fresh())['closed']);
        $this->assertSame($original, $invoice->fresh()->getRawOriginal());

        // Cap management: other manager, then this facility as manager.
        $partner = ExternalFacility::where('facility_id', $this->practiceFacility)->sole()->id;
        $this->workflowRecord("list:$other:$partner");
        $this->assertSame(['cap_wait', '上限管理待ち', 'waiting'], $state($other));
        $this->workflowRecord("result:$other", ['amount' => (int) $this->rows()[$other]['before_cap'], 'result_code' => '2']);
        $this->assertSame(['ready', '提出可'], array_slice($state($other), 0, 2));
        $this->workflowRecord("list:$self:$partner", ['total_amount' => 30000, 'copayment_amount' => 0]);
        $this->assertSame(['cap_wait', '上限管理の対応', 'waiting'], $state($self));
        $this->workflowRecord("result_sent:$self:$partner");
        $this->assertSame(['ready', '提出可'], array_slice($state($self), 0, 2));

        // Ordinary month: submit everyone together; the correction child is left out with a reason.
        $rows = $this->rows();
        $ready = $rows->where('action', 'prepare')->keys()->values()->all();
        $this->assertCount(7, $ready);
        $this->assertSame(['prepare', '確定して提出データを作る'], [$board()['primary']['action'], $board()['primary']['label']]);
        $this->assertEqualsCanonicalizing($ready, $board()['primary']['ids']);
        $this->boardAction('prepare', $ready, ['reason' => '【練習】保護者への訂正済み。扱いを確認中', 'defer_tokens' => [$correction => $rows[$correction]['token']]]);
        $this->boardAction('send', $ready, ['export_id' => BillingExport::latest('id')->firstOrFail()->id, 'date' => '2026-12-05']);
        $rejected = $this->child('【練習】返戻');
        $this->boardAction('receipt', [$rejected], ['receipt_status' => 'rejected', 'date' => '2026-12-05']);
        $this->assertSame(['rejected', '受付エラー・訂正待ち'], array_slice($state($rejected), 0, 2));
        $this->assertSame('受付結果のエラー内容を確認してください。', $this->rows()[$rejected]['reason']);

        // Ordinary month to the end, in the order the steps describe (main button where it exists, row operations otherwise).
        $ordinary = $this->rows()->filter(fn ($row) => str_starts_with($row['name'], '【練習】普段の月'))->keys()->values()->all();
        $this->assertCount(2, $ordinary);
        foreach ($ordinary as $id) $this->boardAction('receipt', [$id], ['receipt_status' => 'accepted', 'date' => '2026-12-05']);
        $this->assertSame('invoice', $board()['primary']['action']);
        $this->boardAction('invoice', $board()['primary']['ids']);
        $this->assertSame('deliver', $board()['primary']['action']);
        $this->boardAction('deliver', $board()['primary']['ids'], ['date' => '2026-12-05', 'reference' => '【練習】手渡し']);
        foreach ($ordinary as $id) {
            $this->assertSame(['unpaid', '保護者の入金待ち', 'waiting'], $state($id));
            $this->boardAction('payment', [$id], ['amount' => (int) $this->rows()[$id]['guardian_total'], 'date' => '2026-12-05']);
            $this->assertSame(['grant_wait', '国保連の入金待ち', 'waiting'], $state($id));
            $this->boardAction('grant', [$id], ['amount' => (int) $this->rows()[$id]['insurance'], 'date' => '2026-12-05', 'reason' => '']);
        }
        $this->assertSame('proxy', $board()['primary']['action']);
        $this->boardAction('proxy', $ordinary, ['date' => '2026-12-05', 'reference' => '']);
        foreach ($ordinary as $id) $this->assertSame(['complete', '入金・通知完了'], [$this->rows()[$id]['state'], $this->rows()[$id]['label']]);

        // Late: the previous month's held case.
        $late = $this->child('【練習】月遅れ');
        $this->assertSame([['month' => '2026-10', 'held' => true]], collect($board()['late'])->map(fn ($r) => ['month' => $r['month'], 'held' => $r['held']])->all());
        $this->assertSame(['held', '月遅れ・保留中', 'release', 'held'], [$this->rows('2026-10')[$late]['state'], $this->rows('2026-10')[$late]['label'], $this->rows('2026-10')[$late]['action'], $this->rows('2026-10')[$late]['filter_group']]);
        foreach (['release', 'close', 'calculate', 'prepare'] as $action) $this->boardAction($action, [$late], [], '2026-10');
        $this->boardAction('send', [$late], ['export_id' => BillingExport::latest('id')->firstOrFail()->id, 'date' => '2026-12-05'], '2026-10');

        $this->get('/billing/my-experience')->assertOk()->assertInertia(fn ($page) => $page
            ->where('experience.experienced', [])
            ->where('experience.practice', fn ($items) => collect($items)->every(fn ($item) => $item['practiced'] === ($item['scene'] !== null))));
    }

    public function test_experience_is_aggregated_on_request_only_for_the_signed_in_user(): void
    {
        $facility = $this->facility();
        $clerk = $this->member($facility, 'leader');
        $manager = $this->member($facility, 'admin');
        $child = Child::create(['facility_id' => $facility->id, 'name' => '架空経験児童', 'contract_status' => 'active']);
        $older = Child::create(['facility_id' => $facility->id, 'name' => '架空経験児童2', 'contract_status' => 'active']);
        $cert = RecipientCertificate::create(['child_id' => $child->id, 'service_type' => 'houday', 'status' => 'active', 'valid_from' => '2026-01-01', 'valid_to' => '2026-11-15']);

        $this->actingAs($clerk);
        $case = BillingChildCase::create(['facility_id' => $facility->id, 'child_id' => $child->id, 'year_month' => '2026-11']);
        $case->update(['finalized_at' => now()]);
        $case->update(['receipt_status' => 'rejected']);
        $late = BillingChildCase::create(['facility_id' => $facility->id, 'child_id' => $older->id, 'year_month' => '2026-09']);
        $late->update(['finalized_at' => now()]);
        RecipientCertificate::create(['child_id' => $child->id, 'service_type' => 'houday', 'status' => 'active', 'valid_from' => '2026-11-16', 'valid_to' => '2027-11-15']);
        $cert->update(['monthly_limit' => 8]);
        BillingWorkflowEvent::create(['facility_id' => $facility->id, 'year_month' => '2026-11', 'event_key' => 'result_sent:'.$child->id, 'child_id' => $child->id, 'actor_id' => $clerk->id, 'source_hash' => str_repeat('a', 64), 'payload' => ['done' => true]]);
        // Undo records are never counted (no mistake or retry counts).
        BillingWorkflowEvent::create(['facility_id' => $facility->id, 'year_month' => '2026-11', 'event_key' => 'result:'.$child->id, 'child_id' => $child->id, 'actor_id' => $clerk->id, 'source_hash' => str_repeat('b', 64), 'payload' => ['done' => false]]);

        $this->get('/billing/my-experience')->assertOk()->assertInertia(fn ($page) => $page->component('Billing/Experience/Index')
            ->where('experience.experienced', fn ($items) => collect($items)->pluck('count', 'scene')->all() === [
                'ordinary' => 1, 'cap_self' => 1, 'late' => 1, 'rejected' => 1, 'certificate_renewal' => 1, 'quantity' => 1]));

        // The manager of the same facility sees only their own (empty) record, never the clerk's.
        $this->actingAs($manager)->get('/billing/my-experience')->assertOk()->assertInertia(fn ($page) => $page
            ->where('experience.experienced', []));
    }

    public function test_experience_has_no_user_parameter_scores_ranks_rates_or_mistake_counts(): void
    {
        $route = Route::getRoutes()->getByName('billing.experience');
        $this->assertSame([], $route->parameterNames());
        foreach (Route::getRoutes() as $candidate) {
            if (str_contains($candidate->uri(), 'experience')) $this->assertContains($candidate->uri(), ['billing/my-experience', 'billing/my-experience/checks']);
            if (str_contains($candidate->uri(), 'experience')) $this->assertSame([], $candidate->parameterNames());
        }
        $facility = $this->facility();
        $this->actingAs($this->member($facility))->get('/billing/my-experience?user_id=999')->assertOk()->assertInertia(fn ($page) => $page
            ->where('experience', fn ($value) => array_keys($value->all()) === ['experienced', 'practice', 'all_checked'])
            ->where('experience.practice.0', fn ($item) => !collect($item)->keys()->intersect(['score', 'rank', 'rate', 'percent', 'errors', 'retries', 'progress'])->count()));
        $copy = json_encode([BillingPractice::ui(), BillingPractice::scenes(), BillingPractice::scenarios()], JSON_UNESCAPED_UNICODE);
        foreach (['%', '点数：', '順位：', '達成率', 'ランキング'] as $forbidden) $this->assertStringNotContainsString($forbidden, $copy);
    }

    public function test_checklist_is_the_users_own_setting_and_never_another_users(): void
    {
        $facility = $this->facility();
        [$clerk, $manager] = [$this->member($facility, 'leader'), $this->member($facility, 'admin')];
        $keys = array_keys(BillingPractice::scenarios());
        $this->assertSame('basics', $keys[0]);
        foreach (BillingPractice::scenarios() as $scenario) $this->assertNotEmpty($scenario['steps']);

        $this->actingAs($clerk)->patch('/billing/my-experience/checks', ['scenario' => 'basics', 'checked' => true])->assertRedirect();
        $this->patch('/billing/my-experience/checks', ['scenario' => 'unknown', 'checked' => true])->assertSessionHasErrors('scenario');
        $this->patch('/billing/my-experience/checks', ['scenario' => 'basics', 'checked' => true, 'user_id' => $manager->id])->assertRedirect();
        $this->get('/billing/my-experience')->assertInertia(fn ($page) => $page->where('experience.practice.0.checked', true)->where('experience.practice.1.checked', false)->where('experience.all_checked', false));
        $this->assertNull($manager->fresh()->billing_practice_checks);
        $this->actingAs($manager)->get('/billing/my-experience')->assertInertia(fn ($page) => $page->where('experience.practice.0.checked', false));

        $this->actingAs($clerk);
        foreach ($keys as $key) $this->patch('/billing/my-experience/checks', ['scenario' => $key, 'checked' => true])->assertRedirect();
        $this->get('/billing/my-experience')->assertInertia(fn ($page) => $page->where('experience.all_checked', true));
        $this->patch('/billing/my-experience/checks', ['scenario' => 'late', 'checked' => false])->assertRedirect();
        $this->get('/billing/my-experience')->assertInertia(fn ($page) => $page->where('experience.all_checked', false));
        $this->assertSame(array_values(array_diff($keys, ['late'])), json_decode($clerk->fresh()->billing_practice_checks, true));
    }

    public function test_reset_retires_the_old_practice_without_deleting_it_and_creates_a_fresh_one(): void
    {
        try {
            app(BillingPracticeData::class)->reset('2026-11', str_repeat('r', 24));
            $this->fail('reset without practice data');
        } catch (\RuntimeException $e) {
            $this->assertSame('demo_not_found', $e->getMessage());
        }
        $first = $this->practice();
        $oldUsers = Staff::where('facility_id', $first['facility_id'])->pluck('user_id');
        $oldAdmin = User::where('email', BillingPracticeData::EMAIL)->firstOrFail();
        $this->actingAs($oldAdmin)->patch('/billing/my-experience/checks', ['scenario' => 'basics', 'checked' => true])->assertRedirect();
        $child = Child::where('facility_id', $first['facility_id'])->where('name', 'like', '【練習】返戻%')->firstOrFail();
        BillingChildCase::create(['facility_id' => $first['facility_id'], 'child_id' => $child->id, 'year_month' => '2026-11'])->update(['receipt_status' => 'rejected']);
        $counts = fn (int $facility) => [Child::where('facility_id', $facility)->count(), \App\Models\UsageRecord::where('facility_id', $facility)->count(),
            BillingChildCase::where('facility_id', $facility)->count(), GuardianInvoice::where('facility_id', $facility)->count()];
        $before = $counts($first['facility_id']);

        $second = app(BillingPracticeData::class)->reset('2026-11', str_repeat('n', 24));

        // The old practice is kept as it was, only retired.
        $retired = Facility::findOrFail($first['facility_id']);
        $this->assertSame($first['facility_id'], $second['retired_facility_id']);
        $this->assertNotSame($first['facility_id'], $second['facility_id']);
        $this->assertFalse((bool) $retired->is_active);
        $this->assertStringStartsWith(BillingPractice::FACILITY.'（終了 ', $retired->name);
        $this->assertSame($before, $counts($first['facility_id']));
        $this->assertSame(1, Facility::where('name', BillingPractice::FACILITY)->count());
        // Old accounts can no longer sign in; the login e-mail now belongs to the fresh account.
        $this->assertTrue(User::whereIn('id', $oldUsers)->get()->every(fn ($u) => str_starts_with($u->email, 'retired-') && !\Illuminate\Support\Facades\Hash::check(str_repeat('p', 24), $u->password)));
        $fresh = User::where('email', BillingPracticeData::EMAIL)->firstOrFail();
        $this->assertNotSame($oldAdmin->id, $fresh->id);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check(str_repeat('n', 24), $fresh->password));
        $this->assertSame($second['facility_id'], $fresh->staff->facility_id);
        $this->assertSame(Child::where('facility_id', $first['facility_id'])->count(), Child::where('facility_id', $second['facility_id'])->count());
        // A fresh start: empty checklist, and the retired facility's records still count as practice, never as real work.
        $this->actingAs($fresh)->get('/billing/my-experience')->assertInertia(fn ($page) => $page->where('experience.practice.0.checked', false));
        $this->actingAs($oldAdmin->fresh())->get('/billing/my-experience')->assertInertia(fn ($page) => $page->where('experience.experienced', [])
            ->where('experience.practice', fn ($items) => collect($items)->filter(fn ($i) => $i['practiced'])->pluck('key')->all() === ['rejected']));

        // The command starts over the same way and prints the new one-time password.
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('demo:billing-practice', ['--month' => '2026-11', '--reset' => true]));
        $out = json_decode(trim(\Illuminate\Support\Facades\Artisan::output()), true);
        $this->assertSame([$second['facility_id'], BillingPracticeData::EMAIL], [$out['retired_facility_id'], $out['email']]);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check($out['password'], User::where('email', BillingPracticeData::EMAIL)->sole()->password));
    }

    public function test_linked_lesson_is_whitelisted_and_does_not_update_checklist(): void
    {
        $this->actingAs($this->member($this->facility()));
        $this->get('/billing/my-experience?scenario=rejected')->assertOk()
            ->assertInertia(fn ($page) => $page->where('openScenario', 'rejected')
                ->where('experience.all_checked', false));
        $this->get('/billing/my-experience?scenario[]=rejected')->assertOk()
            ->assertInertia(fn ($page) => $page->where('openScenario', null));
        $this->get('/billing/my-experience?scenario=unknown')->assertOk()
            ->assertInertia(fn ($page) => $page->where('openScenario', null));
    }

    public function test_guests_are_redirected_from_the_experience_page(): void
    {
        $this->get('/billing/my-experience')->assertRedirect();
    }

    public function test_practice_experience_is_marked_separately_from_real_work(): void
    {
        $receipt = $this->practice();
        $user = User::where('email', BillingPracticeData::EMAIL)->firstOrFail();
        $this->actingAs($user);
        $child = Child::where('facility_id', $receipt['facility_id'])->where('name', 'like', '【練習】返戻%')->firstOrFail();
        BillingChildCase::create(['facility_id' => $receipt['facility_id'], 'child_id' => $child->id, 'year_month' => '2026-11'])->update(['receipt_status' => 'rejected']);
        $this->get('/billing/my-experience')->assertOk()->assertInertia(fn ($page) => $page
            ->where('experience.experienced', [])
            ->where('experience.practice', fn ($items) => collect($items)->filter(fn ($i) => $i['practiced'])->pluck('key')->all() === ['rejected']));
    }

    public function test_training_document_and_page_copy_follow_the_scenario_dictionary(): void
    {
        $doc = file_get_contents(base_path('docs/billing-training.md'));
        foreach (BillingPractice::scenarios() as $scenario) {
            $this->assertStringContainsString('## '.$scenario['title'], $doc);
            $this->assertStringContainsString($scenario['child'], $doc);
            foreach ([...$scenario['steps'], ...$scenario['hints'], ...$scenario['reflection']] as $line) $this->assertStringContainsString($line, $doc);
        }
        $source = file_get_contents(resource_path('js/Pages/Billing/Experience/Index.vue'));
        $this->assertDoesNotMatchRegularExpression('/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}]/u', $source);
        preg_match_all("/\\bt\\('([^']+)'\\s*[,)]/", $source, $matches);
        foreach ($matches[1] as $key) $this->assertArrayHasKey($key, BillingPractice::ui());
        $this->assertSame(array_keys(BillingPractice::scenes()), BillingPractice::SCENES);
    }
}
