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

    private function storedRows(int $child): array
    {
        // Bypass the privacy query builder so ciphertext and lookup columns
        // are compared byte for byte, including all dates and soft deletes.
        $query = \Illuminate\Support\Facades\DB::connection()->getPdo()
            ->prepare('SELECT * FROM usage_records WHERE child_id = ? ORDER BY id');
        $query->execute([$child]);

        return $query->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function test_minute_roster_does_not_rewrite_other_children_seconds_or_ciphertext(): void
    {
        [$a, $b] = $this->rows;
        $this->save([$a, $b], $this->revision())->assertOk();
        $record = UsageRecord::whereChildId($a['child_id'])->firstOrFail();
        $record->update([
            'check_in_time' => '15:30:45', 'check_out_time' => '17:30:20',
            'transport_evidence' => ['manual' => ['pickup' => 'none']],
            'billing_context' => ['before_minutes' => 12], 'billing_target' => false,
        ]);
        $other = $record->replicate();
        $other->date = '2026-11-06';
        $other->save();
        $snapshot = fn () => $this->storedRows($a['child_id']);
        $before = $snapshot();
        $revision = $this->revision();
        $this->travel(10)->seconds();
        $b['memo'] = 'B only';
        $next = $this->save([$a, $b], $revision)->assertOk()->json('revision');
        $this->assertSame('B only', UsageRecord::whereChildId($b['child_id'])->firstOrFail()->memo);
        $this->assertSame($before, $snapshot());
        $this->assertSame('15:30:45', $record->fresh()->check_in_time);
        $this->assertSame('17:30:20', $record->fresh()->check_out_time);
        $this->save([$a, $b], $revision)->assertStatus(409);
        $this->travel(10)->seconds();
        $this->save([$a, $b], $next)->assertOk()->assertJsonPath('revision', $next);
        $this->postJson('/usage-records/bulk-store', ['date' => '2026-11-05', 'records' => [$a]])
            ->assertUnprocessable()->assertJsonValidationErrors('revision')
            ->assertJsonFragment(['画面の更新があります。入力内容を控えてから、このページを再読み込みしてください。']);
        $this->assertSame($before, $snapshot());
    }

    public function test_partial_attendance_preserves_omitted_fields_and_accepts_explicit_changes(): void
    {
        [$a] = $this->rows;
        $this->save([$a], $this->revision())->assertOk();
        $record = UsageRecord::firstOrFail();
        $record->update(['check_in_time' => '15:30:45', 'check_out_time' => '17:30:20',
            'billing_context' => ['before_minutes' => 12], 'billing_target' => false,
            'transport_evidence' => ['manual' => ['pickup' => 'none']]]);
        $input = ['child_id' => $a['child_id'], 'status' => 'attended'];
        $before = $this->storedRows($a['child_id'])[0];
        $this->save([$input + ['memo' => 'changed']], $this->revision())->assertOk();
        $except = ['memo', 'pii_i_memo', 'updated_at'];
        $this->assertSame(\Illuminate\Support\Arr::except($before, $except), \Illuminate\Support\Arr::except($this->storedRows($a['child_id'])[0], $except));
        $this->save([$input + ['check_in_time' => '15:30:59', 'check_out_time' => null,
            'billing_context' => ['after_minutes' => 3]]], $this->revision())->assertOk();
        $record->refresh();
        $this->assertSame('15:30:59', $record->check_in_time);
        $this->assertNull($record->check_out_time);
        $this->assertSame(12, $record->billing_context['before_minutes']);
        $this->assertSame(3, $record->billing_context['after_minutes']);
        $this->assertSame('changed', $record->memo);
    }

    public function test_restraint_evidence_uses_the_child_facility_including_historical_records(): void
    {
        $child = Child::firstOrFail();
        $other = Facility::create(['name' => 'Other', 'capacity_per_day' => 10, 'service_type' => 'houday']);
        $external = Child::create(['facility_id' => $other->id, 'name' => 'C', 'contract_status' => 'active']);
        $basis = fn () => app(\App\Services\Billing\BillingReductionReview::class)->basis(
            $child->facility_id, '2026-11', $child->id, 'houday', ['gaps' => [], 'findings' => [], 'affected' => []]
        );
        $records = \Illuminate\Support\Facades\DB::table('physical_restraint_records');
        $fixture = ['occurred_at' => now(), 'method' => 'fixture', 'reason' => 'fixture', 'updated_at' => now()];
        $before = $basis();
        $records->insert(['child_id' => $external->id] + $fixture);
        $this->assertSame($before, $basis());
        $records->insert(['child_id' => $child->id] + $fixture);
        $after = $basis();
        $this->assertNotSame($before, $after);
        $child->delete();
        $this->assertSame($after, $basis());
        $records->where('child_id', $child->id)->update(['updated_at' => now()->addMinute()]);
        $this->assertNotSame($after, $basis());
    }

    public function test_precision_audit_only_counts_same_minute_loss_without_writing(): void
    {
        [$a] = $this->rows;
        $this->save([$a], $this->revision())->assertOk();
        $row = UsageRecord::sole();
        $row->update(['check_in_time' => '15:30:45', 'check_out_time' => '17:30:10']);
        $row->update(['check_in_time' => '15:30', 'check_out_time' => '17:31']);
        $before = $this->storedRows($row->child_id);
        $this->artisan('attendance:audit-precision', ['facility' => $row->facility_id])
            ->expectsOutput('更新候補（来所 1件、退所 0件）')->assertSuccessful();
        $this->artisan('attendance:audit-precision', ['facility' => $row->facility_id + 1])
            ->expectsOutput('更新候補（来所 0件、退所 0件）')->assertSuccessful();
        $this->assertSame($before, $this->storedRows($row->child_id));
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
