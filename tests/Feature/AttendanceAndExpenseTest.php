<?php
namespace Tests\Feature;
use App\Models\{Child,Facility,Staff,UsageRecord,User,MonthlyExpense};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AttendanceAndExpenseTest extends TestCase {
    use RefreshDatabase;
    private array $rows;
    protected function setUp(): void {
        parent::setUp();
        $facility=Facility::create(['name'=>'Audit fixture','capacity_per_day'=>10,'service_type'=>'houday']);
        $user=User::factory()->create();
        Staff::create(['facility_id'=>$facility->id,'user_id'=>$user->id,'name'=>'Test admin','role'=>'admin','is_active'=>true]);
        $this->actingAs($user);
        foreach (['A','B'] as $name) {
            $c=Child::create(['facility_id'=>$facility->id,'name'=>$name,'contract_status'=>'active']);
            $this->rows[]=['child_id'=>$c->id,'status'=>'attended','check_in_time'=>'15:30','check_out_time'=>'17:30','memo'=>''];
        }
    }
    private function revision(): string
    {
        return $this->get('/usage-records?date=2026-11-05')->assertOk()->viewData('page')['props']['revision'];
    }

    private function save(array $records, string $revision, array $removed = [])
    {
        return $this->postJson('/usage-records/bulk-store', [
            'date' => '2026-11-05', 'records' => $records,
            'revision' => $revision, 'removed_ids' => $removed,
        ]);
    }

    public function test_stale_roster_cannot_delete_another_child(): void
    {
        [$a, $b] = $this->rows;
        $first = $this->save([$a], $this->revision())->assertOk()->json('revision');
        $next = $this->save([$a, $b], $first)->assertOk()->json('revision');
        $a['memo'] = 'old tab';
        $this->save([$a], $first)->assertStatus(409);
        $this->assertEmpty(UsageRecord::first()->memo);
        $this->save([$a], $next)->assertOk();
        $this->assertSame(2, UsageRecord::count());
    }

    public function test_stale_roster_cannot_overwrite_another_memo(): void
    {
        [$a, $b] = $this->rows;
        $this->freezeTime();
        $first = $this->save([$a, $b], $this->revision())->assertOk()->json('revision');
        $later = $b;
        $later['memo'] = 'new memo';
        $this->save([$a, $later], $first)->assertOk();
        $a['check_in_time'] = '15:35';
        $this->save([$a, $b], $first)->assertStatus(409);
        $this->assertSame('new memo', UsageRecord::where('child_id', $b['child_id'])->first()->memo);
    }

    public function test_only_explicit_removal_can_empty_a_day(): void
    {
        [$a, $b] = $this->rows;
        $revision = $this->save([$a], $this->revision())->assertOk()->json('revision');
        $this->save([], $revision)->assertStatus(422);
        $this->save([], $revision, [$b['child_id']])->assertStatus(422);
        $this->save([$a], $revision, [$a['child_id']])->assertStatus(422);
        $this->assertSame(1, UsageRecord::count());
        $this->save([], $revision, [$a['child_id']])->assertOk();
        $this->assertSame(0, UsageRecord::count());
        $this->assertSame(1, UsageRecord::onlyTrashed()->count());
        $this->get('/usage-records?date=2026-11-05')->assertInertia(fn(Assert $p) => $p
            ->where('hasRecords', true)->has('rows', 0));
    }

    public function test_only_an_unfinalized_child_can_be_removed_in_a_partially_locked_month(): void
    {
        [$a, $b] = $this->rows;
        $revision = $this->save([$a, $b], $this->revision())->assertOk()->json('revision');
        $month = ['facility_id' => Facility::firstOrFail()->id, 'year_month' => '2026-11'];
        \App\Models\BillingPeriod::create($month + ['status' => 'confirmed']);
        \App\Models\BillingChildCase::create($month + ['child_id' => $b['child_id'], 'on_hold' => true]);
        $this->save([$b], $revision, [$a['child_id']])->assertStatus(423);
        $this->assertSame(2, UsageRecord::count());
        $this->save([$a], $revision, [$b['child_id']])->assertOk();
        $this->assertSame([$a['child_id']], UsageRecord::pluck('child_id')->all());
    }

    public function test_expense_roundtrip(): void
    {
        $month = '2026-11';
        $items = [['category'=>'rent','amount'=>100.75], ['category'=>'utilities','amount'=>200.75]];
        $this->post('/billing/expenses', ['year_month'=>$month, 'items'=>$items])
            ->assertRedirect()->assertSessionHasNoErrors();
        $items[1]['amount'] = 1.234;
        $this->postJson('/billing/expenses', ['year_month'=>$month, 'items'=>$items])
            ->assertJsonValidationErrors('items.1.amount');
        $this->assertSame(301.5, (float) MonthlyExpense::sum('amount'));
        $this->get('/billing/expenses?month='.$month)->assertOk()->assertInertia(fn(Assert $p) => $p
            ->where('rows.0.amount', 100.75)->where('rows.1.amount', 200.75)->where('trend.5.total', 301.5));
    }
}
