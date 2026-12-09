<?php
namespace Tests\Feature\Billing;

use App\Models\{AuditLog,BillingWorkflowEvent,Child,ExternalFacility,Facility,Staff,UsageRecord,User};
use App\Services\Billing\{BillingCalculationService,BillingWorkflow,CopaymentCapService,CopaymentCapPdfService};
use App\Services\ChildServiceType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan,DB,Schema,Storage,View};
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BillingCertificateProtectionTest extends TestCase
{
 use RefreshDatabase;
 private Facility $facility;private array $fixture;private Child $child;private $cert;private ExternalFacility $external;
 protected function setUp():void {
  parent::setUp();$this->travelTo(\Carbon\Carbon::parse('2026-08-02 12:00:00','Asia/Tokyo'));
  $this->facility=Facility::create(['designated_date' => '2020-04-01', 'service_type' => 'houday', 'name'=>'架空保護確認','facility_code'=>'1234567890','area_unit_price'=>10,'billing_type'=>'free','is_active'=>true]);
  $user=User::factory()->create();Staff::create(['facility_id'=>$this->facility->id,'user_id'=>$user->id,'name'=>'架空担当','role'=>'admin','is_active'=>true]);$this->actingAs($user);
  require_once base_path('tests/Fixtures/guardian-print.php');$this->fixture=guardianPrintFixture($this->facility);
  $this->fixture['period']->update(['status'=>'draft']);$this->fixture['period']->billingDetails()->update(['status'=>'draft']);
  foreach($this->fixture['invoices'] as $invoice)$invoice->update(['payment_status'=>'unpaid','paid_amount'=>0,'paid_at'=>null]);
  $this->child=$this->fixture['children'][0];$this->cert=$this->child->recipientCertificates()->sole();
  $this->cert->update(['valid_from'=>'2026-07-01','valid_to'=>'2026-07-31','is_cap_management_target'=>true,'cap_managing_facility_id'=>$this->facility->id]);
  $this->external=ExternalFacility::create(['facility_id'=>$this->facility->id,'name'=>'架空併用先','facility_number'=>'9876543210','service_type'=>'houday']);$this->cert->externalFacilities()->attach($this->external->id);
 }
 protected function tearDown():void {$this->travelBack();parent::tearDown();}
 private function payload(array $changes=[]):array {return array_replace(['status'=>'active','valid_from'=>'2026-08-01','valid_to'=>'2027-07-31','monthly_limit'=>23,'service_type'=>'houday','copayment_rate'=>10,'copayment_cap_monthly'=>4600,'is_cap_management_target'=>true,'cap_managing_facility_id'=>$this->facility->id,'external_facility_ids'=>[$this->external->id]],$changes);}
 private function state():array {return app(BillingWorkflow::class)->overview($this->facility->id,'2026-07',false);}
 private function task(string $key):array {return collect($this->state()['steps'])->flatMap(fn($s)=>$s['tasks'])->firstWhere('key',$key);}
 private function mark(string $key,array $data=[]):void {
  $state=$this->state();$task=$this->task($key);
  $this->postJson('/billing/workflow/record',['month'=>'2026-07','key'=>$key,'token'=>$task['token'],'revision'=>$state['revision'],'confirmed'=>true,'data'=>$data])->assertRedirect();
 }
 private function management() {return app(CopaymentCapService::class)->calculateCap($this->child,'2026-07',$this->facility->id);}
 private function snapshot():array {
  $state=[];foreach(['copayment_cap_managements','copayment_cap_details','billing_details','guardian_invoices','audit_logs'] as $t)$state[$t]=DB::table($t)->orderBy('id')->get()->toJson();return $state;
 }
 public function test_future_registration_keeps_the_current_certificate_and_uses_the_billed_certificate_for_all_cap_paths():void {
  $this->postJson('/children/'.$this->child->id.'/certificates',$this->payload())->assertRedirect();
  $this->assertSame('active',$this->cert->fresh()->status);
  $this->assertSame($this->cert->id,ChildServiceType::forDate($this->facility->id,$this->child->id,'2026-07-20')['certificate_id']);
  app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id,'2026-07');
  $results=app(CopaymentCapService::class)->calculateMonthlyCapManagement($this->facility->id,'2026-07');$this->assertCount(1,$results);
  $this->get('/billing/cap-management?month=2026-07')->assertInertia(fn($p)=>$p->has('rows',1)->where('rows.0.child_id',$this->child->id));
  $this->mark('actual');$this->mark('list:'.$this->child->id.':'.$this->external->id,['total_amount'=>20000,'copayment_amount'=>2000]);
  $this->assertTrue($this->task('list:'.$this->child->id.':'.$this->external->id)['done']);
 }
 public function test_legacy_expired_certificate_is_still_used_for_its_historical_billing_month():void {
  $this->cert->update(['status'=>'expired']);$data=$this->payload();unset($data['external_facility_ids']);$this->child->recipientCertificates()->create($data);
  app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id,'2026-07');
  $this->assertNotNull($this->management());$this->assertSame('self',$this->state()['roles'][0]['role']);
  $this->assertSame($this->cert->id,$this->fixture['period']->billingDetails()->where('child_id',$this->child->id)->sole()->recipient_certificate_id);
 }
 public function test_null_start_and_midmonth_start_are_valid_for_the_actual_service_date():void {
  foreach([null,'2026-07-15'] as $from){
   $this->cert->update(['valid_from'=>$from]);UsageRecord::where('child_id',$this->child->id)->sole()->update(['date'=>'2026-07-20']);
   DB::table('child_school_days')->updateOrInsert(['facility_id'=>$this->facility->id,'child_id'=>$this->child->id,'date'=>'2026-07-20'],['is_school_day'=>true]);
   $this->assertSame($this->cert->id,ChildServiceType::forDate($this->facility->id,$this->child->id,'2026-07-20')['certificate_id']);
   app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id,'2026-07');$this->assertNotNull($this->management());
  }
 }
 public function test_overlap_is_rejected_without_expiring_or_modifying_existing_certificates():void {
  $before=$this->cert->fresh()->getRawOriginal();$audits=AuditLog::count();
  $this->postJson('/children/'.$this->child->id.'/certificates',$this->payload(['valid_from'=>'2026-07-20']))->assertStatus(422)->assertJsonValidationErrors('valid_from');
  $this->assertSame($before,$this->cert->fresh()->getRawOriginal());$this->assertSame($audits,AuditLog::count());$this->assertCount(1,$this->child->recipientCertificates()->get());
 }
 public function test_activating_a_pending_future_certificate_preserves_current_status_and_audits_the_change():void {
  $data=$this->payload(['status'=>'pending']);unset($data['external_facility_ids']);$new=$this->child->recipientCertificates()->create($data);
  $this->patchJson('/children/'.$this->child->id.'/certificates/'.$new->id,$this->payload())->assertRedirect();
  $this->assertSame('active',$this->cert->fresh()->status);$this->assertSame('active',$new->fresh()->status);
  $this->assertTrue(AuditLog::where('auditable_type',get_class($new))->where('auditable_id',$new->id)->where('action','updated')->exists());
 }
 public function test_locked_period_prevents_external_amount_changes_reverts_attributes_and_service_recalculation():void {
  $management=$this->management();$detail=$management->details->firstWhere('billable_facility_type',ExternalFacility::class);
  foreach(['confirmed','submitted','completed'] as $status){
   $this->fixture['period']->update(['status'=>$status]);$management->update(['status'=>'created']);$before=$this->snapshot();
   $this->patchJson('/billing/cap-management/'.$management->id.'/details/'.$detail->id,['total_amount'=>20000,'copayment_amount'=>2000])->assertStatus(422);
   $this->postJson('/billing/cap-management/'.$management->id.'/transition',['action'=>'revert'])->assertStatus(422);
   $this->patchJson('/billing/cap-management/'.$management->id.'/attributes',['remarks'=>'差替不可'])->assertStatus(422);
   try{$this->management();$this->fail('Locked month changed.');}catch(ValidationException $e){}
   $this->assertSame($before,$this->snapshot());
  }
 }
 public function test_confirmed_result_rejects_amount_changes_until_explicitly_reverted_in_an_unlocked_month():void {
  $management=$this->management();$management->update(['status'=>'confirmed','confirmed_at'=>now()]);$detail=$management->details->firstWhere('billable_facility_type',ExternalFacility::class);$before=$this->snapshot();
  $this->patchJson('/billing/cap-management/'.$management->id.'/details/'.$detail->id,['total_amount'=>20000,'copayment_amount'=>2000])->assertStatus(422);
  try{app(CopaymentCapService::class)->recomputeAllocation($management);$this->fail('Confirmed result changed.');}catch(ValidationException $e){}
  $this->assertSame($before,$this->snapshot());
  $this->postJson('/billing/cap-management/'.$management->id.'/transition',['action'=>'revert'])->assertRedirect();
  $this->assertSame('received',$management->fresh()->status);
  $this->patchJson('/billing/cap-management/'.$management->id.'/details/'.$detail->id,['total_amount'=>20000,'copayment_amount'=>2000])->assertRedirect();
  $this->assertSame(2000,(int)$detail->fresh()->copayment_amount);
 }
 public function test_guardian_typo_keeps_the_role_and_step_two_three_evidence_but_relevant_cap_changes_invalidate_it():void {
  $this->mark('actual');$state=$this->state();$role=$state['roles'][0];
  $this->postJson('/billing/workflow/record',['month'=>'2026-07','key'=>'role:'.$this->child->id,'token'=>$role['token'],'revision'=>$state['revision'],'confirmed'=>true,'data'=>['role'=>'other','manager_id'=>$this->external->id]])->assertRedirect();
  $list='list:'.$this->child->id.':'.$this->external->id;$result='result:'.$this->child->id;
  $this->mark($list);$this->mark($result,['amount'=>100,'result_code'=>'2']);$beforeRole=$this->state()['roles'][0]['token'];
  $data=$this->payload(['valid_from'=>'2026-07-01','valid_to'=>'2026-07-31','guardian_name'=>'架空の誤字修正']);
  $this->patchJson('/children/'.$this->child->id.'/certificates/'.$this->cert->id,$data)->assertRedirect();
  $this->assertSame($beforeRole,$this->state()['roles'][0]['token']);$this->assertSame('other',$this->state()['roles'][0]['role']);
  $this->assertTrue($this->task($list)['done']);$this->assertTrue($this->task($result)['done']);
  $this->cert->fresh()->update(['copayment_cap_monthly'=>4500]);$this->assertNotSame($beforeRole,$this->state()['roles'][0]['token']);$this->assertFalse($this->task($list)['done']);
 }
 public function test_manager_input_is_scoped_and_certificate_updates_leave_model_audit_records():void {
  $other=Facility::create(['name'=>'別事業所']);
  $this->postJson('/children/'.$this->child->id.'/certificates',$this->payload(['cap_managing_facility_id'=>$other->id]))->assertStatus(422)->assertJsonValidationErrors('cap_managing_facility_id');
  $data=$this->payload(['status'=>'expired','valid_from'=>'2026-07-01','valid_to'=>'2026-07-31']);
  $this->patchJson('/children/'.$this->child->id.'/certificates/'.$this->cert->id,$data)->assertRedirect();
  $log=AuditLog::where('auditable_type',get_class($this->cert))->where('auditable_id',$this->cert->id)->where('action','updated')->latest('id')->firstOrFail();
  $this->assertSame('expired',$log->new_values['status']);$this->assertSame(0,Artisan::call('privacy:verify'));
 }
 public function test_dashboard_does_not_build_the_full_workflow_and_survives_a_missing_event_table():void {
  $this->app->bind(BillingWorkflow::class,fn()=>throw new \RuntimeException('Dashboard must not calculate workflow source hashes.'));
  $this->get('/dashboard')->assertOk()->assertInertia(fn($p)=>$p->where('billingGuide.available',true)->where('billingGuide.phase','overview'));
  Schema::drop('billing_workflow_events');
  $this->get('/dashboard')->assertOk()->assertInertia(fn($p)=>$p->where('billingGuide.available',false));
 }
 public function test_missing_event_schema_is_readable_and_recording_returns_a_clear_validation_error():void {
  Schema::drop('billing_workflow_events');$workflow=new BillingWorkflow();$state=$workflow->overview($this->facility->id,'2026-07',false);$this->assertSame(0,$state['revision']);
  $this->expectException(ValidationException::class);$workflow->record($this->facility->id,'2026-07',[],auth()->id());
 }
 public function test_historical_result_pdf_uses_the_same_certificate_as_the_billing_month():void {
  $data=$this->payload(['certificate_number'=>'9999999999']);unset($data['external_facility_ids']);$this->child->recipientCertificates()->create($data);
  $management=$this->management();$captured=null;
  View::composer('billing.copayment-cap-pdf',function($view)use(&$captured){$captured=$view->getData()['certificate']?->id;});
  Storage::fake('local');$path=app(CopaymentCapPdfService::class)->generate($management);
  $this->assertSame($this->cert->id,$captured);Storage::disk('local')->assertExists($path);
 }
 public function test_legacy_human_confirmations_are_upgraded_without_losing_history_on_a_minor_certificate_edit():void {
  $this->mark('actual');$state=$this->state();$role=$state['roles'][0];
  $this->postJson('/billing/workflow/record',['month'=>'2026-07','key'=>'role:'.$this->child->id,'token'=>$role['token'],'revision'=>$state['revision'],'confirmed'=>true,'data'=>['role'=>'other','manager_id'=>$this->external->id]])->assertRedirect();
  $list='list:'.$this->child->id.':'.$this->external->id;$result='result:'.$this->child->id;$this->mark($list);$this->mark($result,['amount'=>100,'result_code'=>'2']);
  $cert=$this->cert->fresh()->load('externalFacilities');$legacyRole=app(BillingWorkflow::class)->hash([$cert->getRawOriginal(),$cert->externalFacilities->map(fn($e)=>[$e->id,$e->name,$e->facility_number])->all()]);
  $oldRows=[];
  foreach(['role:'.$this->child->id,$list,$result] as $key){
   $event=BillingWorkflowEvent::where('event_key',$key)->latest('id')->firstOrFail();$copy=$event->replicate();
   $copy->source_hash=str_starts_with($key,'role:')?$legacyRole:$this->task($key)['legacy_token'];$copy->save();$oldRows[$copy->id]=$copy->fresh()->getRawOriginal();
  }
  $this->assertTrue($this->task($list)['done']);$this->assertTrue($this->task($result)['done']);
  $this->patchJson('/children/'.$this->child->id.'/certificates/'.$this->cert->id,$this->payload(['valid_from'=>'2026-07-01','valid_to'=>'2026-07-31','guardian_name'=>'架空表記修正']))->assertRedirect();
  $this->assertSame('other',$this->state()['roles'][0]['role']);$this->assertTrue($this->task($list)['done']);$this->assertTrue($this->task($result)['done']);
  foreach($oldRows as $id=>$row)$this->assertSame($row,BillingWorkflowEvent::findOrFail($id)->getRawOriginal());
  $this->assertTrue(AuditLog::where('action','billing.evidence_signature_upgraded')->exists());
 }

}
