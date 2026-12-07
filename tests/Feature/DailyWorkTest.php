<?php

namespace Tests\Feature;

use App\Models\{Child, ChildSchedule, ContactNote, DailyActivityPlan, Facility, Program, Staff, SupportRecord, UsageRecord, User};
use App\Services\ContactNoteStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DailyWorkTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_work_is_scoped_to_date_and_facility_and_excludes_cancelled_records(): void
    {
        Queue::fake();
        $facility = Facility::create(['name'=>'事業所A','facility_code'=>'1310000001','service_type'=>'houday','capacity_per_day'=>10,'area_unit_price'=>10]);
        $other = Facility::create(['name'=>'事業所B','facility_code'=>'1310000002','service_type'=>'houday','capacity_per_day'=>10,'area_unit_price'=>10]);
        $user = User::factory()->create();
        $staff = Staff::create(['user_id'=>$user->id,'facility_id'=>$facility->id,'name'=>'職員A','role'=>'staff','is_active'=>true]);
        $this->actingAs($user);
        $children = collect();
        foreach ([$facility, $facility, $other] as $i => $f) {
            $child = Child::create(['facility_id'=>$f->id,'name'=>'児童'.$i,'contract_status'=>'active']);
            $children->push($child);
            UsageRecord::create(['child_id'=>$child->id,'facility_id'=>$f->id,'date'=>'2026-12-01','status'=>$i===1?'cancel':'attended']);
            ContactNote::create(['facility_id'=>$f->id,'child_id'=>$child->id,'date'=>'2026-12-01','guardian_submitted_at'=>now(),'guardian_comment'=>'家庭の連絡']);
        }
        UsageRecord::create(['child_id'=>$children[0]->id,'facility_id'=>$facility->id,'date'=>'2026-12-02','status'=>'attended']);
        $this->get('/dashboard?date=2026-12-01')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')->where('date','2026-12-01')->has('dailyWork.rows',2)
            ->where('attendanceSource', 'records')->has('visits', 1)
            ->where('visits.0.childId', $children[0]->id)
            ->where('canManage', false)->has('openInquiries', 0)
            ->where('dailyWork.counts.home',2)->where('dailyWork.counts.record',1)->where('dailyWork.counts.report',1)->where('dailyWork.counts.draft',0)
            ->where('dailyWork.rows.0.child_id',$children[0]->id)
            ->where('dailyWork.rows.1.record','対象外')->missing('dailyWork.rows.1.record_url')
            ->where('billingGuide',null));
        $this->get('/dashboard?date=2026-12-02')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('dailyWork.rows',1)->where('dailyWork.counts.home',0));
        $this->get('/dashboard?date=bad-date')->assertSessionHasErrors('date');
        $this->get('/transport?date=bad-date')->assertSessionHasErrors('date');
        $this->get('/contact-notes?date=bad-date')->assertSessionHasErrors('date');
    }

    public function test_dashboard_shows_fixed_schedule_before_attendance_is_saved(): void
    {
        $facility = Facility::create(['name'=>'事業所A','facility_code'=>'1310000001','service_type'=>'houday']);
        $user = User::factory()->create();
        Staff::create(['user_id'=>$user->id,'facility_id'=>$facility->id,'name'=>'児発管A','role'=>'leader','is_active'=>true]);
        $child = Child::create([
            'facility_id' => $facility->id,
            'name' => '予定児童',
            'contract_status' => 'active',
            'allergy_note' => 'テストの注意事項',
        ]);
        ChildSchedule::create(['child_id' => $child->id, 'day_of_week' => 'tue', 'start_date' => '2026-11-01']);

        $this->actingAs($user)->get('/dashboard?date=2026-12-01')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('canManage', true)
            ->where('attendanceSource', 'schedule')
            ->where('dailyWork.hasAttendance', false)
            ->has('visits', 1)
            ->where('visits.0.childId', $child->id)
            ->where('visits.0.allergy', 'テストの注意事項')
            ->where('visits.0.arrival', ''));
        $this->assertDatabaseCount('usage_records', 0);
    }

    public function test_transport_assignments_are_unique_and_visible_to_all_facility_staff(): void
    {
        $facility = Facility::create(['name' => '事業所A', 'facility_code' => '1310000001', 'service_type' => 'houday']);
        $other = Facility::create(['name' => '事業所B', 'facility_code' => '1310000002', 'service_type' => 'houday']);
        $manager = User::factory()->create();
        $worker = User::factory()->create();
        Staff::create(['user_id' => $manager->id, 'facility_id' => $facility->id, 'name' => '児発管', 'role' => 'leader', 'is_active' => true]);
        $driver = Staff::create(['user_id' => $worker->id, 'facility_id' => $facility->id, 'name' => '担当職員', 'role' => 'staff', 'is_active' => true]);
        $foreignStaff = Staff::create(['user_id' => User::factory()->create()->id, 'facility_id' => $other->id, 'name' => '他の事業所', 'role' => 'staff', 'is_active' => true]);
        $child = Child::create(['facility_id' => $facility->id, 'name' => '予定児童', 'contract_status' => 'active']);
        ChildSchedule::create(['child_id' => $child->id, 'day_of_week' => 'tue', 'start_date' => '2026-11-01']);

        $path = '/dashboard/transport-assignment';
        $date = '2026-12-01';
        $input = ['service_date' => $date, 'child_id' => $child->id, 'direction' => 'pickup',
            'staff_id' => $driver->id, 'scheduled_time' => '14:30', 'location' => '学校'];
        $this->actingAs($worker)->put($path, $input)->assertForbidden();
        $this->actingAs($manager)->putJson($path, array_replace($input, ['staff_id' => $foreignStaff->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('staff_id');
        $this->put($path, $input)->assertRedirect('/transport?date='.$date);
        $this->put($path, array_replace($input, ['scheduled_time' => '15:00']))->assertRedirect('/transport?date='.$date);
        $this->assertDatabaseCount('daily_transport_assignments', 1);

        $this->get('/dashboard?date='.$date)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('transportAssignments', 1)->where('transportAssignments.0.staff_name', '担当職員'));
        $this->actingAs($worker)->get('/dashboard?date='.$date)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('transportStaff', 0)->has('transportAssignments', 1)
            ->where('transportAssignments.0.staff_name', '担当職員')
            ->where('transportAssignments.0.child_id', $child->id)
            ->where('transportAssignments.0.scheduled_time', fn ($time) => str_starts_with($time, '15:00')));
        $this->get('/transport?date='.$date)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Transport/Index')->where('date', $date)->where('canManage', false)
            ->has('transportAssignments', 1)->has('transportStaff', 0));
        $this->get('/dashboard?date=2026-12-08')->assertOk()->assertInertia(fn (Assert $page) => $page->has('transportAssignments', 0));

        $colleague = User::factory()->create();
        Staff::create(['user_id' => $colleague->id, 'facility_id' => $facility->id,
            'name' => '別の職員', 'role' => 'staff', 'is_active' => true]);
        $this->actingAs($colleague)->get('/dashboard?date='.$date)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('transportStaff', 0)->has('transportAssignments', 1)
            ->where('transportAssignments.0.staff_name', '担当職員'));

        $this->actingAs($manager)->put($path, array_replace($input, ['staff_id' => null]))
            ->assertRedirect('/transport?date='.$date);
        $this->assertDatabaseCount('daily_transport_assignments', 0);
    }

    public function test_dashboard_reports_missing_contact_note_and_canonical_list_offers_saved_record(): void
    {
        Queue::fake();
        $facility = Facility::create(['name'=>'事業所A','facility_code'=>'1310000001','service_type'=>'houday','capacity_per_day'=>10,'area_unit_price'=>10]);
        $user = User::factory()->create();
        $staff = Staff::create(['user_id'=>$user->id,'facility_id'=>$facility->id,'name'=>'職員A','role'=>'staff','is_active'=>true]);
        $child = Child::create(['facility_id'=>$facility->id,'name'=>'児童A','contract_status'=>'active']);
        $usage = UsageRecord::create(['child_id'=>$child->id,'facility_id'=>$facility->id,'date'=>'2026-12-01','status'=>'attended']);
        $record = SupportRecord::create(['child_id'=>$child->id,'usage_record_id'=>$usage->id,'staff_id'=>$staff->id,'date'=>'2026-12-01','condition'=>'normal']);
        $this->actingAs($user)->get('/dashboard?date=2026-12-01')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('dailyWork.counts.record',0)->where('dailyWork.counts.report',1)->missing('dailyWork.rows.0.record_url')->missing('dailyWork.rows.0.note_url'));
        $this->get('/contact-notes?date=2026-12-01')->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.0.support_record_id',$record->id));
    }

    public function test_daily_preparation_reuses_programs_and_keeps_annual_events_scoped(): void
    {
        $facility = Facility::create(['name' => '事業所A', 'facility_code' => '1310000001', 'service_type' => 'houday']);
        $other = Facility::create(['name' => '事業所B', 'facility_code' => '1310000002', 'service_type' => 'houday']);
        $manager = User::factory()->create();
        $worker = User::factory()->create();
        $lead = Staff::create(['user_id' => $manager->id, 'facility_id' => $facility->id, 'name' => '児発管', 'role' => 'leader', 'is_active' => true]);
        Staff::create(['user_id' => $worker->id, 'facility_id' => $facility->id, 'name' => '職員', 'role' => 'staff', 'is_active' => true]);
        $program = Program::create(['facility_id' => $facility->id, 'name' => '読み聞かせ', 'category' => 'other']);
        $foreign = Program::create(['facility_id' => $other->id, 'name' => '他事業所の活動', 'category' => 'other']);
        $date = '2026-12-01';
        $path = '/daily-activities';
        $input = ['activity_date' => $date, 'category' => 'support', 'program_id' => $program->id,
            'staff_id' => $lead->id, 'starts_at' => '15:00', 'materials' => '絵本2冊'];

        $this->actingAs($worker)->post($path, $input)->assertForbidden();
        $this->actingAs($manager)->postJson($path, array_replace($input, ['program_id' => $foreign->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('program_id');
        $this->post($path, $input)->assertRedirect($path.'?date='.$date);
        $this->post($path, ['activity_date' => '2026-12-25', 'category' => 'event', 'title' => '冬の行事',
            'program_id' => null, 'staff_id' => null])->assertRedirect($path.'?date=2026-12-25');
        $this->get($path.'?date='.$date)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('activities', 1)->has('annualEvents', 1)->where('annualEvents.0.title', '冬の行事'));

        $activity = DailyActivityPlan::where('program_id', $program->id)->sole();
        $this->patch($path.'/'.$activity->id, array_replace($input, ['materials' => '絵本3冊']))
            ->assertRedirect($path.'?date='.$date);
        $this->actingAs($worker)->get('/dashboard?date='.$date)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('activities', 1)->where('activities.0.title', '読み聞かせ')
            ->where('activities.0.staff.name', '児発管')->where('activities.0.materials', '絵本3冊'));
        $this->get('/dashboard?date=2026-12-02')->assertOk()->assertInertia(fn (Assert $page) => $page->has('activities', 0));
        $this->actingAs($manager)->delete($path.'/'.$activity->id)->assertRedirect($path.'?date='.$date);
        $this->assertDatabaseMissing('daily_activity_plans', ['id' => $activity->id]);
    }

    public function test_home_collects_all_pending_office_work_but_hides_it_from_ordinary_staff(): void
    {
        Queue::fake();
        $facility = Facility::create(['name' => '事業所A', 'facility_code' => '1310000001', 'service_type' => 'houday']);
        $other = Facility::create(['name' => '事業所B', 'facility_code' => '1310000002', 'service_type' => 'houday']);
        $manager = User::factory()->create();
        Staff::create(['user_id' => $manager->id, 'facility_id' => $facility->id, 'name' => '児発管', 'role' => 'leader', 'is_active' => true]);
        $worker = User::factory()->create();
        Staff::create(['user_id' => $worker->id, 'facility_id' => $facility->id, 'name' => '職員', 'role' => 'staff', 'is_active' => true]);
        foreach ([$facility, $other] as $f) {
            $child = Child::create(['facility_id' => $f->id, 'name' => $f->name.'児童', 'contract_status' => 'active']);
            $period = \App\Models\BillingPeriod::create(['facility_id' => $f->id, 'year_month' => '2026-05']);
            $detail = \App\Models\BillingDetail::create(['billing_period_id' => $period->id, 'child_id' => $child->id, 'service_type' => 'houday']);
            $guardian = \App\Models\Guardian::create(['name' => '保護者']);
            foreach (['unpaid', 'partial', 'overdue', 'paid'] as $status) {
                \App\Models\GuardianInvoice::create(['billing_detail_id' => $detail->id, 'guardian_id' => $guardian->id,
                    'facility_id' => $f->id, 'child_id' => $child->id, 'year_month' => '2026-05', 'payment_status' => $status]);
            }
            foreach (['returned', 'resubmitting', 'resubmitted', 'resolved'] as $status) {
                \App\Models\ClaimReturn::create(['facility_id' => $f->id, 'child_id' => $child->id, 'year_month' => '2026-05', 'status' => $status]);
            }
            foreach (['draft', 'rejected', 'accepted', 'submitted'] as $status) {
                \App\Models\ErrorClaim::create(['billing_detail_id' => $detail->id, 'facility_id' => $f->id, 'child_id' => $child->id,
                    'original_year_month' => '2026-05', 'claim_type' => 'full_cancel', 'reason' => 'テスト', 'status' => $status]);
            }
            for ($i = 0; $i < 7; $i++) {
                \App\Models\Inquiry::create(['child_id' => $child->id, 'contacted_at' => now(), 'content' => 'テスト', 'status' => 'open']);
            }
        }
        $this->actingAs($manager)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('officeTasks', 3)->has('officeTasks.0.rows', 3)->has('officeTasks.1.rows', 3)->has('officeTasks.2.rows', 3)
            ->where('officeTasks.2.rows.2.status', '提出状況を確認')
            ->where('officeTasks.1.rows.0.href', fn ($href) => str_contains($href, '/billing/returns?month=2026-05&child_id='))
            ->where('officeTasks.2.rows.0.href', fn ($href) => str_contains($href, '/billing/error-claims?month=2026-05&child_id='))
            ->where('officeTasks.0.rows.0.child_name', '事業所A児童')->has('openInquiries', 7));
        $this->actingAs($worker)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('officeTasks', 0)->has('openInquiries', 0)->where('billingGuide', null));
    }

    public function test_pending_links_filter_the_canonical_record_list_by_same_day_and_facility(): void
    {
        Queue::fake();
        $facility = Facility::create(['name' => '事業所A', 'facility_code' => '1310000001', 'service_type' => 'houday']);
        $other = Facility::create(['name' => '事業所B', 'facility_code' => '1310000002', 'service_type' => 'houday']);
        $user = User::factory()->create();
        $staff = Staff::create(['user_id' => $user->id, 'facility_id' => $facility->id, 'name' => '職員', 'role' => 'staff', 'is_active' => true]);
        $children = [];
        foreach ([$facility, $facility, $facility, $facility, $other] as $index => $f) {
            $child = Child::create(['facility_id' => $f->id, 'name' => '児童'.$index, 'contract_status' => 'active']);
            $children[$index] = $child;
            $usage = UsageRecord::create(['facility_id' => $f->id, 'child_id' => $child->id, 'date' => '2026-12-01', 'status' => $index === 3 ? 'cancel' : 'attended']);
            if (in_array($index, [1,2], true)) {
                SupportRecord::create(['child_id' => $child->id, 'usage_record_id' => $usage->id, 'staff_id' => $staff->id, 'date' => '2026-12-01', 'condition' => 'normal']);
            }
            if ($index > 0) {
                ContactNote::create(['facility_id' => $f->id, 'child_id' => $child->id, 'date' => '2026-12-01',
                    'guardian_submitted_at' => now(), 'guardian_comment' => '家庭からの連絡',
                    'guardian_message' => $index === 3 ? null : '施設からの連絡', 'status' => $index === 2 ? 'published' : 'draft']);
            }
        }
        $this->actingAs($user);
        $expected = ['home' => [1,2,3], 'record' => [0], 'report' => [0], 'draft' => [1], 'delivery' => [2]];
        foreach ($expected as $task => $indexes) {
            $ids = array_map(fn ($index) => $children[$index]->id, $indexes);
            $this->get('/contact-notes?date=2026-12-01&task='.$task)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('ContactNotes/Index')->where('selectedTask', $task)->has('rows', count($ids))
                ->where('rows', fn ($rows) => $rows->pluck('child_id')->all() === $ids));
        }
        $this->get('/contact-notes?date=2026-12-02&task=record')->assertOk()->assertInertia(fn (Assert $page) => $page->has('rows', 0));
        $this->get('/contact-notes?date=2026-12-01&task=not-a-task')->assertSessionHasErrors('task');
        $this->get('/contact-notes?date=2026-12-01')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('selectedTask', null)->has('rows', 4));
    }

    public function test_status_never_treats_old_delivery_or_old_confirmation_as_current(): void
    {
        $note = new ContactNote(['status'=>'published','guardian_message'=>'新しい公開内容']);
        $note->forceFill(['updated_at'=>'2026-12-01 10:00:00','yoyaku_synced_at'=>'2026-12-01 09:00:00',
            'publication_hash'=>str_repeat('a',64),'guardian_confirmed_hash'=>str_repeat('b',64),'guardian_confirmed_at'=>'2026-12-01 09:00:00',
            'guardian_submitted_at'=>'2026-12-01 08:00:00','guardian_source_revision'=>2,'guardian_checked_revision'=>1,'guardian_checked_at'=>'2026-12-01 08:00:00']);
        $state = ContactNoteStatus::for($note);
        $this->assertTrue($state['homePending']);
        $this->assertSame('連携待ち・要確認',$state['delivery']);
        $this->assertSame('保護者の確認印待ち',$state['confirmation']);
        $note->yoyaku_synced_at='2026-12-01 11:00:00';
        $note->guardian_confirmed_hash=$note->publication_hash;
        $this->assertSame('連携完了',ContactNoteStatus::for($note)['delivery']);
        $this->assertSame('保護者確認印済み',ContactNoteStatus::for($note)['confirmation']);
    }
}
