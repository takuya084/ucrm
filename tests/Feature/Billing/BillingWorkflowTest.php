<?php
namespace Tests\Feature\Billing;
use App\Models\{BillingWorkflowEvent,BillingExport,ExternalFacility,Facility,Staff,UsageRecord,User};
use App\Services\Billing\{BillingWorkflow,BillingCompletenessGuard,GuardianInvoicePdfService};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan,Bus,DB};
use Tests\TestCase;

class BillingWorkflowTest extends TestCase
{
 use RefreshDatabase;
 private Facility $facility;private array $fixture;
 protected function setUp():void {
  parent::setUp();Bus::fake();$this->travelTo(Carbon::parse('2026-08-01 12:00:00','Asia/Tokyo'));
  $this->facility=Facility::create(['designated_date' => '2020-04-01', 'service_type' => 'houday', 'name'=>'架空フロー事業所','facility_code'=>'1234567890','capacity_per_day'=>10,'area_unit_price'=>10,'billing_type'=>'free','is_active'=>true]);
  $user=User::factory()->create();Staff::create(['facility_id'=>$this->facility->id,'user_id'=>$user->id,'name'=>'架空確認担当','role'=>'admin','is_active'=>true]);$this->actingAs($user);
  require_once base_path('tests/Fixtures/guardian-print.php');$this->fixture=guardianPrintFixture($this->facility);
  $this->fixture['period']->update(['status'=>'draft']);$this->fixture['period']->billingDetails()->update(['status'=>'draft']);
  foreach($this->fixture['invoices'] as $invoice)$invoice->update(['payment_status'=>'unpaid','paid_amount'=>0,'paid_at'=>null]);
  config(['billing_workflow.required'=>true]);
 }
 protected function tearDown():void {$this->travelBack();parent::tearDown();}
 private function state(bool $check=false):array {return app(BillingWorkflow::class)->overview($this->facility->id,'2026-07',$check);}
 private function task(string $key):array {
  $s=$this->state();return collect($s['steps'])->flatMap(fn($step)=>$step['tasks'])->merge([$s['later']['grant']])->merge($s['later']['proxy'])->firstWhere('key',$key);
 }
 private function mark(string $key,array $data=[]):void {
  $s=$this->state();$row=$this->task($key);$this->postJson('/billing/workflow/record',['month'=>'2026-07','key'=>$key,'token'=>$row['token'],'revision'=>$s['revision'],'confirmed'=>true,'data'=>$data])->assertRedirect();
 }
 private function external():ExternalFacility {return ExternalFacility::create(['facility_id'=>$this->facility->id,'name'=>'架空併用先','facility_number'=>'9876543210','service_type'=>'after_school']);}
 private function capChild():\App\Models\RecipientCertificate {
  $cert=$this->fixture['children'][0]->recipientCertificates()->sole();$cert->update(['is_cap_management_target'=>true]);return $cert;
 }
 private function role(string $role,?int $manager=null):void {
  $s=$this->state();$row=$s['roles'][0];$data=['role'=>$role];if($manager)$data['manager_id']=$manager;
  $this->postJson('/billing/workflow/record',['month'=>'2026-07','key'=>'role:'.$row['child_id'],'token'=>$row['token'],'revision'=>$s['revision'],'confirmed'=>true,'data'=>$data])->assertRedirect();
 }
 public function test_board_review_day_highlights_one_child_without_filtering_the_month():void {
  $child=$this->fixture['children'][0];
  $this->get(route('billing.daily-records.index',[
   'month'=>'2026-07','child_id'=>$child->id,'review_day'=>'2026-07-01','guardian'=>'pending',
  ]))->assertOk()->assertInertia(fn($p)=>$p->component('Billing/DailyRecords/Index')
   ->where('childId',null)->where('highlight',$child->id)->where('guardianFilter',null)->has('grouped',2));
 }
 public function test_monthly_review_includes_non_billing_and_ended_children_with_the_daily_calendar_labels():void {
  $child=$this->fixture['children'][0];$child->update(['contract_status'=>'ended']);
  $record=UsageRecord::where('child_id',$child->id)->firstOrFail();
  $record->update(['billing_target'=>false,'status'=>'cancel','is_school_day'=>false,'service_type'=>null]);
  $before=$record->fresh()->getRawOriginal();
  $this->get('/billing/daily-records?month=2026-07&child_id='.$child->id)->assertOk()->assertInertia(fn($p)=>$p
   ->component('Billing/DailyRecords/Index')->where('childId',$child->id)->has('grouped',1)
   ->where('grouped.0.records.0.billing_target',false)->where('grouped.0.records.0.status_label','キャンセル')
   ->where('grouped.0.records.0.service_type','houday')->where('grouped.0.records.0.school_day_label','学校日')
   ->where('children',fn($rows)=>collect($rows)->contains('id',$child->id)));
  $this->assertSame($before,$record->fresh()->getRawOriginal());$this->assertDatabaseCount('billing_workflow_events',0);
 }
 public function test_monthly_review_reuses_workflow_issues_including_missing_daily_entries_and_scopes_the_child_filter():void {
  $child=$this->fixture['children'][0];UsageRecord::where('child_id',$child->id)->firstOrFail()->update(['check_out_time'=>null]);
  $staff=Staff::where('facility_id',$this->facility->id)->firstOrFail();
  foreach(['pickup','dropoff'] as $direction)DB::table('daily_transport_assignments')->insert(['facility_id'=>$this->facility->id,'child_id'=>$child->id,'staff_id'=>$staff->id,
   'service_date'=>'2026-07-02','direction'=>$direction,'created_at'=>now(),'updated_at'=>now()]);
  $issues=$this->state()['actual_issues'];$this->assertCount(2,$issues);
  $this->get('/billing/daily-records?month=2026-07&child_id='.$child->id)->assertOk()->assertInertia(fn($p)=>$p->where('actualIssues',$issues));
  $this->get('/billing/daily-records?month=2026-07&child_id='.$this->fixture['children'][1]->id)->assertInertia(fn($p)=>$p->has('actualIssues',0));
  $foreign=Facility::create(['name'=>'別施設']);$other=\App\Models\Child::create(['facility_id'=>$foreign->id,'name'=>'別施設児童','contract_status'=>'active']);
  $this->getJson('/billing/daily-records?month=2026-07&child_id='.$other->id)->assertStatus(422)->assertJsonValidationErrors('child_id');
  $this->fixture['period']->update(['status'=>'confirmed']);$this->fixture['period']->billingDetails()->update(['status'=>'confirmed']);
  $this->get('/billing/daily-records?month=2026-07')->assertInertia(fn($p)=>$p->where('locked',true));
  $staff->update(['role'=>'staff']);$this->get('/billing/daily-records?month=2026-07')->assertForbidden();
  $this->assertDatabaseCount('billing_workflow_events',0);
 }
 public function test_reading_progress_does_not_fabricate_confirmation_and_the_month_is_shared():void {
  $this->get('/billing/workflow?month=2026-07')->assertOk()->assertInertia(fn($p)=>$p->component('Billing/Board/Index')->has('board.rows',2)->where('board.primary.action','close')->where('board.month_label','2026年7月利用分（8月10日提出）'));
  $this->get('/billing/cap-management')->assertInertia(fn($p)=>$p->where('yearMonth','2026-07'));
  $this->get('/billing/invoices')->assertInertia(fn($p)=>$p->where('yearMonth','2026-07'));
  $this->assertDatabaseCount('billing_workflow_events',0);
 }
 public function test_workflow_screen_and_dashboard_show_the_single_next_action_and_detail_screens_default_to_previous_month():void {
  $this->get('/billing/invoices')->assertInertia(fn($p)=>$p->where('yearMonth','2026-07'));
  $this->get('/billing/daily-records')->assertInertia(fn($p)=>$p->where('yearMonth','2026-07'));
  $this->get('/billing/workflow?month=2026-07')->assertOk()->assertInertia(fn($p)=>$p->where('board.primary.action','close')->where('board.close_target','2026-08-02')->where('board.days_left',9));
  $this->get('/dashboard')->assertOk()->assertInertia(fn($p)=>$p->where('billingMonth','2026-07')
   ->where('billingGuide.available',true)->where('billingGuide.phase','overview'));
  $this->mark('actual');
  $this->get('/billing/workflow?month=2026-07')->assertInertia(fn($p)=>$p->whereNot('board.primary.action','close'));
  $this->assertDatabaseCount('billing_workflow_events',1);
 }
 public function test_actual_close_requires_a_human_and_rechecks_after_source_changes():void {
  $this->assertFalse($this->task('actual')['done']);$this->mark('actual',['reference'=>'架空の実績確認メモ']);$this->assertTrue($this->task('actual')['done']);
  $pdo=DB::connection()->getPdo();$payload=$pdo->query('SELECT payload FROM billing_workflow_events')->fetchColumn();
  $this->assertStringStartsWith('pii:v1:',$payload);$this->assertStringNotContainsString('架空の実績確認メモ',$payload);
  UsageRecord::where('child_id',$this->fixture['children'][0]->id)->first()->update(['check_out_time'=>'16:05']);
  $this->assertTrue($this->task('actual')['stale']);$this->assertFalse($this->task('actual')['done']);
  $this->patchJson('/billing/'.$this->fixture['period']->id.'/confirm')->assertStatus(422)->assertJsonValidationErrors('billing');
  $this->assertSame(0,Artisan::call('privacy:verify'));
 }
 public function test_missing_checkout_and_early_month_closing_are_blocked():void {
  UsageRecord::where('child_id',$this->fixture['children'][0]->id)->first()->update(['check_out_time'=>null]);$task=$this->task('actual');$s=$this->state();
  $this->assertFalse($task['can_record']);
  $this->postJson('/billing/workflow/record',['month'=>'2026-07','key'=>'actual','token'=>$task['token'],'revision'=>$s['revision'],'confirmed'=>true])->assertStatus(422);
  $this->travelTo(Carbon::parse('2026-07-20 12:00:00','Asia/Tokyo'));$this->assertFalse($this->task('actual')['can_record']);
 }
 public function test_concurrent_updates_and_forged_tokens_never_overwrite_history():void {
  $s=$this->state();$task=$this->task('actual');$input=['month'=>'2026-07','key'=>'actual','token'=>$task['token'],'revision'=>$s['revision'],'confirmed'=>true];
  $this->postJson('/billing/workflow/record',$input+['data'=>['reference'=>'架空A']])->assertRedirect();
  $this->postJson('/billing/workflow/record',$input+['data'=>['reference'=>'架空B']])->assertStatus(422);$this->assertDatabaseCount('billing_workflow_events',1);
  $input['revision']=$this->state()['revision'];$input['token']=str_repeat('0',64);$this->postJson('/billing/workflow/record',$input)->assertStatus(422);
 }
 public function test_self_manager_receives_lists_applies_own_share_and_records_actual_delivery():void {
  $cert=$this->capChild();$cert->update(['cap_managing_facility_id'=>$this->facility->id]);$external=$this->external();$cert->externalFacilities()->attach($external->id);
  $this->mark('actual');$child=$this->fixture['children'][0];
  $this->mark('list:'.$child->id.':'.$external->id,['total_amount'=>60000,'copayment_amount'=>6000]);
  $this->assertTrue($this->task('result:'.$child->id)['can_record']);$this->mark('result:'.$child->id);
  $this->assertFalse($this->task('result_sent:'.$child->id.':'.$external->id)['done']);
  $this->mark('result_sent:'.$child->id.':'.$external->id);$this->assertSame('complete',$this->state()['steps'][2]['status']);
  $bill=$this->fixture['period']->billingDetails()->where('child_id',$child->id)->sole();$this->assertSame(100,(int)$bill->cap_result_amount);
  app(BillingCompletenessGuard::class)->assertPeriod($this->fixture['period']);
  $bill->update(['copayment_amount'=>200,'total_amount'=>2000]);
  $this->assertFalse($this->task('result:'.$child->id)['can_record']);
  $task=$this->task('result:'.$child->id);$state=$this->state();
  $this->postJson('/billing/workflow/record',['month'=>'2026-07','key'=>$task['key'],'token'=>$task['token'],'revision'=>$state['revision'],'confirmed'=>true])->assertStatus(422);
 }
 public function test_external_manager_result_is_applied_before_guardian_billing_without_waiting_for_nhif_payment():void {
  $this->capChild();$external=$this->external();$this->role('other',$external->id);$this->mark('actual');$child=$this->fixture['children'][0];
  $this->mark('list:'.$child->id.':'.$external->id);$this->mark('result:'.$child->id,['amount'=>20,'result_code'=>'3']);
  $bill=$this->fixture['period']->billingDetails()->where('child_id',$child->id)->sole();$this->assertSame(20,(int)$bill->copayment_cap_applied);$this->assertSame(980,(int)$bill->insurance_amount);
  $this->fixture['period']->update(['status'=>'confirmed']);$this->fixture['period']->billingDetails()->update(['status'=>'confirmed']);
  app(GuardianInvoicePdfService::class)->createInvoicesFromBillingPeriod($this->fixture['period']->fresh());
  $this->mark('invoice:'.$child->id);$this->assertTrue($this->task('invoice:'.$child->id)['done']);$this->assertFalse($this->task('acceptance')['done']);
 }
 public function test_unentered_external_amounts_cannot_be_confirmed_but_recorded_zero_can():void {
  $cert=$this->capChild();
  $cert->update(['cap_managing_facility_id'=>$this->facility->id]);
  $external=$this->external();
  $cert->externalFacilities()->attach($external->id);
  $child=$this->fixture['children'][0];
  $this->mark('actual');
  $management=app(\App\Services\Billing\CopaymentCapService::class)->calculateCap($child,'2026-07',$this->facility->id);
  $transition='/billing/cap-management/'.$management->id.'/transition';
  $detailsUrl='/billing/cap-management/'.$management->id;
  $line=$management->details->first(fn($detail)=>$detail->isExternal());
  $this->assertFalse($line->hasRecordedAmounts());

  $this->postJson($transition,['action'=>'confirm'])->assertUnprocessable();
  $this->postJson($transition,['action'=>'send'])->assertUnprocessable();
  $this->assertSame('draft',$management->fresh()->status);
  $this->get($detailsUrl)->assertInertia(fn($page)=>$page->where('unrecordedDetailIds',[$line->id]));
  $this->assertFalse($this->task('result:'.$child->id)['can_record']);

  $listKey='list:'.$child->id.':'.$external->id;
  $this->postJson('/billing/workflow/record',[
   'month'=>'2026-07','key'=>$listKey,'token'=>$this->task($listKey)['token'],
   'revision'=>$this->state()['revision'],'confirmed'=>true,'data'=>['total_amount'=>0],
  ])->assertUnprocessable();
  $this->assertFalse($line->fresh()->hasRecordedAmounts());

  $this->mark($listKey,['total_amount'=>0,'copayment_amount'=>0]);
  $this->mark('result:'.$child->id);
  $this->assertSame('confirmed',$management->fresh()->status);
  $line=$management->details()->where('billable_facility_id',$external->id)->get()->first(fn($detail)=>$detail->isExternal());
  $this->assertTrue($line->hasRecordedAmounts());
  $this->assertSame(0,(int)$line->copayment_amount);
  $this->get($detailsUrl)->assertInertia(fn($page)=>$page->where('unrecordedDetailIds',[]));
 }

 public function test_equal_costs_at_the_cap_keep_received_lists_without_guessing_the_allocation():void {
  $cert=$this->capChild();
  $cert->update(['cap_managing_facility_id'=>$this->facility->id]);
  $first=$this->external();
  $second=ExternalFacility::create([
   'facility_id'=>$this->facility->id,'name'=>'架空併用先B','facility_number'=>'9876543211','service_type'=>'after_school',
  ]);
  $cert->externalFacilities()->attach([$first->id,$second->id]);
  $child=$this->fixture['children'][0];
  $this->mark('actual');
  foreach ([$first,$second] as $partner) {
   $this->mark('list:'.$child->id.':'.$partner->id,['total_amount'=>40000,'copayment_amount'=>4000]);
  }

  $management=\App\Models\CopaymentCapManagement::where('child_id',$child->id)->sole();
  $bill=$this->fixture['period']->billingDetails()->where('child_id',$child->id)->sole();
  $result=$this->task('result:'.$child->id);
  $this->assertFalse($result['can_record']);
  $this->assertSame('cap_priority_tie',$result['allocation_issue']);
  $this->assertSame('draft',$management->status);
  $this->assertNull($bill->cap_management_result_code);
  $this->assertTrue($management->details->filter(fn($line)=>$line->isExternal())->every(fn($line)=>$line->hasRecordedAmounts()));
  $this->postJson('/billing/cap-management/'.$management->id.'/transition',['action'=>'confirm'])->assertUnprocessable();
 }
 public function test_external_result_cannot_exceed_own_original_copayment_or_change_paid_amounts():void {
  $this->capChild();$external=$this->external();$this->role('other',$external->id);$this->mark('actual');$child=$this->fixture['children'][0];$this->mark('list:'.$child->id.':'.$external->id);
  $task=$this->task('result:'.$child->id);$s=$this->state();$base=['month'=>'2026-07','key'=>$task['key'],'token'=>$task['token'],'revision'=>$s['revision'],'confirmed'=>true];
  $this->postJson('/billing/workflow/record',$base+['data'=>['amount'=>101,'result_code'=>'2']])->assertStatus(422);
  $this->postJson('/billing/workflow/record',$base+['data'=>['amount'=>20,'result_code'=>'2']])->assertStatus(422);
  $this->postJson('/billing/workflow/record',$base+['data'=>['amount'=>20,'result_code'=>'1']])->assertStatus(422);
  $this->fixture['invoices'][0]->update(['payment_status'=>'partial','paid_amount'=>40,'paid_at'=>'2026-07-10']);
  $this->postJson('/billing/workflow/record',$base+['data'=>['amount'=>20,'result_code'=>'3']])->assertStatus(422);
  $this->assertSame(100,(int)$this->fixture['period']->billingDetails()->where('child_id',$child->id)->sole()->copayment_cap_applied);
 }
 public function test_data_export_and_payment_decision_alone_do_not_mean_accepted_or_received():void {
  $this->mark('actual');$this->fixture['period']->update(['status'=>'confirmed']);$this->fixture['period']->billingDetails()->update(['status'=>'confirmed']);
  $export=BillingExport::create(['facility_id'=>$this->facility->id,'billing_period_id'=>$this->fixture['period']->id,'kind'=>'bundle','file_path'=>'synthetic.zip','file_name'=>'synthetic.zip','file_size'=>10,'created_by'=>auth()->id()]);
  $this->assertFalse($this->task('acceptance')['can_record']);$export->update(['is_submitted'=>true,'submitted_at'=>now()]);
  $this->assertTrue($this->task('acceptance')['can_record']);$this->assertFalse($this->task('acceptance')['done']);$this->mark('acceptance',['receipt_status'=>'accepted','reference'=>'架空受付番号']);
  $this->fixture['period']->update(['status'=>'completed','payment_decided_at'=>'2026-08-01','payment_decided_amount'=>1800]);
  $this->assertFalse(app(BillingWorkflow::class)->canNotifyGrant($this->facility->id,'2026-07'));
  $this->mark('grant',['amount'=>1800,'date'=>'2026-08-01']);$this->assertTrue(app(BillingWorkflow::class)->canNotifyGrant($this->facility->id,'2026-07'));
 }
 public function test_payment_updates_do_not_erase_an_actual_invoice_delivery_record():void {
  $this->mark('actual');$this->fixture['period']->update(['status'=>'confirmed']);$this->fixture['period']->billingDetails()->update(['status'=>'confirmed']);$child=$this->fixture['children'][0];$this->mark('invoice:'.$child->id);
  $this->fixture['invoices'][0]->update(['payment_status'=>'paid','paid_amount'=>100,'paid_at'=>'2026-08-01']);$this->assertTrue($this->task('invoice:'.$child->id)['done']);
 }
 public function test_ordinary_staff_and_foreign_counterparties_cannot_record_progress():void {
  $this->capChild();$other=Facility::create(['name'=>'架空別施設','capacity_per_day'=>10]);$external=ExternalFacility::create(['facility_id'=>$other->id,'name'=>'架空他施設の相手','facility_number'=>'2222222222','service_type'=>'after_school']);$row=$this->state()['roles'][0];
  $input=['month'=>'2026-07','key'=>'role:'.$row['child_id'],'token'=>$row['token'],'revision'=>0,'confirmed'=>true,'data'=>['role'=>'other','manager_id'=>$external->id]];
  $this->postJson('/billing/workflow/record',$input)->assertStatus(422);$this->assertDatabaseCount('billing_workflow_events',0);
  auth()->user()->staff->update(['role'=>'staff']);$this->get('/billing/workflow?month=2026-07')->assertForbidden();$this->postJson('/billing/workflow/record',$input)->assertForbidden();
 }
 public function test_self_manager_can_record_a_verified_no_list_notification_only_when_own_cap_is_reached():void {
  $cert=$this->capChild();$cert->update(['cap_managing_facility_id'=>$this->facility->id,'copayment_cap_monthly'=>50]);$external=$this->external();$cert->externalFacilities()->attach($external->id);
  $child=$this->fixture['children'][0];$bill=$this->fixture['period']->billingDetails()->where('child_id',$child->id)->sole();
  $bill->update(['copayment_cap'=>50,'copayment_cap_applied'=>50,'insurance_amount'=>950]);
  $this->mark('actual');$this->mark('list:'.$child->id.':'.$external->id,['waived'=>true,'reason'=>'架空：自事業所のみで上限に達したため不要通知済み']);
  $this->assertTrue($this->task('list:'.$child->id.':'.$external->id)['done']);
  $this->assertSame('一覧表の提出不要を通知済み',$this->task('list:'.$child->id.':'.$external->id)['label']);
  $this->mark('result:'.$child->id);
  $management=\App\Models\CopaymentCapManagement::where('child_id',$child->id)->sole();
  $this->assertSame('confirmed',$management->status);
  $externalLine=$management->details->first(fn($detail)=>$detail->isExternal());
  $this->assertFalse($externalLine->hasRecordedAmounts());
  $this->assertSame(0,(int)$externalLine->adjusted_amount);
 }
 public function test_zero_cap_and_free_of_charge_children_do_not_get_impossible_management_tasks():void {
  $cert=$this->capChild();$cert->update(['cap_managing_facility_id'=>$this->facility->id,'copayment_cap_monthly'=>0]);
  $this->assertSame('none',$this->state()['roles'][0]['role']);$this->assertSame(0,$this->state()['steps'][2]['total']);
  $cert->update(['copayment_cap_monthly'=>4600,'is_free_of_charge'=>true]);
  $this->assertSame('none',$this->state()['roles'][0]['role']);$this->assertSame(0,$this->state()['steps'][2]['total']);
 }
 public function test_first_draft_calculation_follows_actual_closing_without_waiting_for_cap_exchange():void {
  $cert=$this->capChild();$cert->update(['cap_managing_facility_id'=>$this->facility->id]);$external=$this->external();$cert->externalFacilities()->attach($external->id);
  $this->fixture['period']->delete();$this->mark('actual');
  $this->postJson('/billing/calculate',['year_month'=>'2026-07','return_to_workflow'=>true])->assertRedirect('/billing/workflow?month=2026-07');
  $period=\App\Models\BillingPeriod::where('facility_id',$this->facility->id)->where('year_month','2026-07')->sole();
  $this->assertSame('draft',$period->status);$this->assertSame(2,$period->billingDetails()->count());
  $this->assertFalse($this->state()['steps'][1]['tasks'][0]['done']);
  $this->expectException(\Illuminate\Validation\ValidationException::class);
  app(BillingCompletenessGuard::class)->assertPeriod($period);
 }
 public function test_workflow_draft_calculation_still_requires_actual_closing():void {
  $this->capChild();$this->fixture['period']->delete();$this->role('self');
  $this->postJson('/billing/calculate',['year_month'=>'2026-07','return_to_workflow'=>true])->assertStatus(422)->assertJsonValidationErrors('billing');
  $this->assertDatabaseMissing('billing_periods',['facility_id'=>$this->facility->id,'year_month'=>'2026-07']);
 }
 public function test_confirmation_history_cannot_be_overwritten():void {
  $this->mark('actual');$event=BillingWorkflowEvent::sole();$this->expectException(\LogicException::class);$event->update(['source_hash'=>str_repeat('0',64)]);
 }

 public function test_workflow_exposes_existing_calculation_amounts_without_creating_confirmation_records():void {
  $cert=$this->capChild();$cert->update(['cap_managing_facility_id'=>$this->facility->id]);$external=$this->external();$cert->externalFacilities()->attach($external->id);
  $child=$this->fixture['children'][0];$bill=$this->fixture['period']->billingDetails()->where('child_id',$child->id)->sole();
  $state=$this->state();$role=collect($state['roles'])->firstWhere('child_id',$child->id);
  $this->assertSame(['detail_id'=>$bill->id,'total_amount'=>1000,'copayment_before_cap'=>100,'monthly_cap'=>4600],$role['calculation']);
  $this->assertNull($this->task('list:'.$child->id.':'.$external->id)['record']);
  $this->get('/billing/workflow?month=2026-07')->assertOk();
  $this->assertDatabaseCount('billing_workflow_events',0);$this->assertSame(100,(int)$bill->fresh()->copayment_amount);
 }
 public function test_workflow_reveals_only_confirmed_evidence_for_the_current_source_and_keeps_stale_history_unconfirmed():void {
  $cert=$this->capChild();$cert->update(['cap_managing_facility_id'=>$this->facility->id]);$external=$this->external();$cert->externalFacilities()->attach($external->id);
  $child=$this->fixture['children'][0];$key='list:'.$child->id.':'.$external->id;
  $this->mark('actual');$this->mark($key,['total_amount'=>60000,'copayment_amount'=>6000,'reference'=>'架空：受領番号A']);
  $record=$this->task($key)['record'];$this->assertSame(60000,$record['total_amount']);$this->assertSame(6000,$record['copayment_amount']);
  $this->assertSame('架空：受領番号A',$record['reference']);$this->assertArrayNotHasKey('done',$record);$this->assertArrayNotHasKey('recorded_at',$record);
  $count=BillingWorkflowEvent::count();$this->get('/billing/workflow?month=2026-07')->assertOk();$this->assertSame($count,BillingWorkflowEvent::count());
  UsageRecord::where('child_id',$child->id)->firstOrFail()->update(['check_out_time'=>'17:10']);
  $task=$this->task($key);$this->assertTrue($task['stale']);$this->assertFalse($task['done']);$this->assertNull($task['record']);
  $this->assertSame($count,BillingWorkflowEvent::count());$this->assertSame(0,Artisan::call('privacy:verify'));
 }

}
