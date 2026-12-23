<?php
namespace Tests\Feature;

use App\Models\{AuditLog,Child,Facility,RecipientCertificate,Staff,UsageRecord,User};
use App\Services\RecipientCertificateSelection;
use App\Services\Billing\{BillingCalculationService,BillingCompletenessGuard,BillingWorkflow,NhifCsvExportService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Illuminate\Support\Facades\{Artisan,DB,Event,Storage};

class RecipientCertificateContinuityTest extends TestCase
{
 use RefreshDatabase;
 private Facility $facility;private Child $child;private RecipientCertificate $current;
 protected function setUp():void {
  parent::setUp();$this->travelTo(\Carbon\Carbon::parse('2026-07-20 12:00:00','Asia/Tokyo'));
  $this->facility=Facility::create(['designated_date' => '2020-04-01', 'name'=>'架空証継続確認','facility_code'=>'1234567890','service_type'=>'houday','capacity_per_day'=>10,'area_unit_price'=>10,'billing_type'=>'free','is_active'=>true]);
  $user=User::factory()->create();Staff::create(['facility_id'=>$this->facility->id,'user_id'=>$user->id,'name'=>'架空担当','role'=>'admin','is_active'=>true]);$this->actingAs($user);
  $this->child=Child::create(['facility_id'=>$this->facility->id,'name'=>'架空の更新児童','contract_status'=>'active']);$this->current=$this->certificate($this->child);
  require_once base_path('tests/Fixtures/nhif-claim-basis.php');nhifClaimBasisFixture($this->child,'2026-07-01');
 }
 protected function tearDown():void {$this->travelBack();parent::tearDown();}
 private function certificate(Child $child,array $data=[]):RecipientCertificate {
  return $child->recipientCertificates()->create(array_replace(['status'=>'active','valid_from'=>'2026-07-01','valid_to'=>'2026-07-31','monthly_limit'=>23,'service_type'=>'houday','copayment_rate'=>10,'copayment_cap_monthly'=>4600,'is_cap_management_target'=>true,'cap_managing_facility_id'=>$child->facility_id],$data));
 }
 private function future(array $data=[]):RecipientCertificate {return $this->certificate($this->child,array_replace(['valid_from'=>'2026-08-01','valid_to'=>'2027-07-31','monthly_limit'=>5],$data));}
 private function alertIds():array {
  $response=$this->get('/dashboard')->assertOk();$ids=[];$response->assertInertia(function($p)use(&$ids){$p->where('expiringCertificates',function($rows)use(&$ids){$ids=collect($rows)->pluck('id')->all();return true;});});return $ids;
 }
 public function test_registered_continuous_renewal_removes_the_old_alarm_before_and_after_expiry_without_changing_status():void {
  $this->future();$this->assertSame([],$this->alertIds());
  $this->get('/children/'.$this->child->id)->assertInertia(fn($p)=>$p->where('certificateRenewalRequired',false)->where('child.active_recipient_certificate.id',$this->current->id));
  $this->travelTo(\Carbon\Carbon::parse('2026-08-02','Asia/Tokyo'));$this->assertSame([],$this->alertIds());$this->assertSame('active',$this->current->fresh()->status);
 }
 public function test_pending_renewal_and_a_gap_do_not_hide_a_real_expiry_alarm():void {
  $this->future(['status'=>'pending']);$this->assertSame([$this->current->id],$this->alertIds());
  $this->future(['valid_from'=>'2026-08-02']);$this->assertSame([$this->current->id],$this->alertIds());
  $this->get('/children/'.$this->child->id)->assertInertia(fn($p)=>$p->where('certificateRenewalRequired',true));
  $this->travelTo(\Carbon\Carbon::parse('2026-08-03','Asia/Tokyo'));$this->assertSame([],$this->alertIds());
 }
 public function test_only_the_new_due_certificate_is_alerted_and_other_facilities_are_excluded():void {
  $this->current->update(['valid_from'=>'2026-01-01','valid_to'=>'2026-06-30']);$new=$this->future(['valid_from'=>'2026-07-01','valid_to'=>'2026-07-25']);
  $other=Facility::create(['name'=>'別施設']);$foreign=Child::create(['facility_id'=>$other->id,'name'=>'別施設児童','contract_status'=>'active']);$this->certificate($foreign,['valid_to'=>'2026-07-21']);
  $this->assertSame([$new->id],$this->alertIds());
 }
 public function test_current_certificate_survives_future_active_and_pending_entries_in_lazy_eager_and_child_pages():void {
  $this->future();$this->future(['status'=>'pending','valid_from'=>'2026-09-01','monthly_limit'=>1]);
  $this->assertSame($this->current->id,$this->child->fresh()->activeRecipientCertificate->id);
  $loaded=Child::with(['activeRecipientCertificate'=>fn($q)=>$q->select('recipient_certificates.id','recipient_certificates.child_id','recipient_certificates.monthly_limit')])->where('facility_id',$this->facility->id)->findOrFail($this->child->id);
  $this->assertSame($this->current->id,$loaded->activeRecipientCertificate->id);$this->assertSame(23,(int)$loaded->activeRecipientCertificate->monthly_limit);
  $this->get('/children')->assertInertia(fn($p)=>$p->where('children.data.0.active_recipient_certificate.id',$this->current->id)->where('children.data.0.active_recipient_certificate.monthly_limit',23));
  $this->get('/children/'.$this->child->id)->assertInertia(fn($p)=>$p->where('child.active_recipient_certificate.id',$this->current->id));
 }
 public function test_null_start_and_missing_current_period_do_not_choose_a_future_certificate():void {
  $future=$this->future();$this->current->update(['valid_from'=>null]);$this->assertSame($this->current->id,$this->child->fresh()->activeRecipientCertificate->id);
  $this->current->update(['valid_to'=>'2026-07-19']);$this->assertNull($this->child->fresh()->activeRecipientCertificate);
  $this->assertNull(Child::with('activeRecipientCertificate')->findOrFail($this->child->id)->activeRecipientCertificate);
 }
 public function test_eager_current_selection_only_hydrates_the_requested_childs_certificates():void {
  $future=$this->future();$other=Facility::create(['name'=>'別施設']);
  foreach(range(1,12) as $i){$child=Child::create(['facility_id'=>$other->id,'name'=>'別施設'.$i,'contract_status'=>'active']);$this->certificate($child);}
  $seen=[];$active=true;Event::listen('eloquent.retrieved: '.RecipientCertificate::class,function($cert)use(&$seen,&$active){if($active)$seen[]=$cert->id;});
  $child=Child::with('activeRecipientCertificate')->where('facility_id',$this->facility->id)->findOrFail($this->child->id);$active=false;
  $this->assertSame($this->current->id,$child->activeRecipientCertificate->id);sort($seen);$expected=[$this->current->id,$future->id];sort($expected);$this->assertSame($expected,$seen);
 }
 public function test_vacancy_uses_the_requested_days_certificate_and_ignores_future_pending_allowances():void {
  $this->future();$this->future(['status'=>'pending','valid_from'=>'2026-09-01','monthly_limit'=>1]);
  foreach(['2026-07-01','2026-07-02'] as $date)UsageRecord::create(['facility_id'=>$this->facility->id,'child_id'=>$this->child->id,'date'=>$date,'status'=>'attended','billing_target'=>true]);
  $this->get('/vacancy-adjustment?date=2026-07-20')->assertOk()->assertInertia(fn($p)=>$p->where('candidates.0.monthly_limit',23)->where('candidates.0.used_days',2)->where('candidates.0.remaining_days',21));
  $this->get('/vacancy-adjustment?date=2026-08-02')->assertOk()->assertInertia(fn($p)=>$p->where('candidates.0.monthly_limit',5)->where('candidates.0.remaining_days',5));
 }
 public function test_used_certificates_are_not_deleted_in_any_billing_status_and_submitted_csv_can_be_reexported():void {
  require_once base_path('tests/Fixtures/guardian-print.php');$fixture=guardianPrintFixture($this->facility);$child=$fixture['children'][0];$cert=$child->recipientCertificates()->sole();
  foreach($fixture['children'] as $c)$c->recipientCertificates()->sole()->update(['municipality_code'=>'131130']);
  foreach(['draft','confirmed','submitted','completed'] as $status){
   $fixture['period']->update(['status'=>$status]);$before=$cert->fresh()->getRawOriginal();
   $this->deleteJson('/children/'.$child->id.'/certificates/'.$cert->id)->assertStatus(422)->assertJsonValidationErrors('certificate');
   $this->assertSame($before,$cert->fresh()->getRawOriginal());$this->assertSame($cert->id,$fixture['period']->billingDetails()->where('child_id',$child->id)->sole()->recipient_certificate_id);
  }
  Storage::fake('local');$path=app(NhifCsvExportService::class)->generatePerformanceRecordCsv($fixture['period']->fresh());
  $this->assertStringContainsString($cert->fresh()->certificate_number,Storage::disk('local')->get($path));
  $this->assertSame([],DB::select('PRAGMA foreign_key_check'));$this->assertSame(0,Artisan::call('privacy:verify'));
 }
 public function test_an_unused_certificate_can_be_deleted_but_a_foreign_child_reference_cannot():void {
  $other=Facility::create(['name'=>'別施設']);$foreign=Child::create(['facility_id'=>$other->id,'name'=>'別施設児童','contract_status'=>'active']);$foreignCert=$this->certificate($foreign);
  $this->deleteJson('/children/'.$this->child->id.'/certificates/'.$foreignCert->id)->assertNotFound();
  $this->deleteJson('/children/'.$foreign->id.'/certificates/'.$foreignCert->id)->assertForbidden();
  $this->delete('/children/'.$this->child->id.'/certificates/'.$this->current->id)->assertRedirect('/children/'.$this->child->id);
  $this->assertDatabaseMissing('recipient_certificates',['id'=>$this->current->id]);$this->assertTrue(AuditLog::where('action','deleted')->where('auditable_id',$this->current->id)->where('auditable_type',RecipientCertificate::class)->exists());
  $this->assertDatabaseHas('recipient_certificates',['id'=>$foreignCert->id]);
 }
 public function test_midmonth_switch_is_visible_before_calculation_and_uses_the_first_actual_service_day():void {
  $this->current->update(['valid_to'=>'2026-07-15','copayment_cap_monthly'=>1000]);$new=$this->future(['valid_from'=>'2026-07-16','valid_to'=>'2026-08-31']);
  $this->get('/billing/cap-management?month=2026-07')->assertInertia(fn($p)=>$p->has('rows',1)->where('rows.0.child_id',$this->child->id)->where('rows.0.cap_amount',1000));
  UsageRecord::create(['facility_id'=>$this->facility->id,'child_id'=>$this->child->id,'date'=>'2026-07-20','status'=>'attended','billing_target'=>true,'is_school_day'=>true,'check_in_time'=>'15:00','check_out_time'=>'17:00']);
  $this->child->supportPlans()->create(['plan_date'=>'2026-01-01','valid_from'=>'2026-01-01','planned_duration_minutes'=>120]);
  DB::table('child_school_days')->insert(['facility_id'=>$this->facility->id,'child_id'=>$this->child->id,'date'=>'2026-07-20','is_school_day'=>true]);
  \App\Models\ServiceCodeMaster::create(['revision_date'=>'2026-01-01','service_type'=>'houday','service_code'=>'999904','service_name'=>'架空の切替確認用','unit_count'=>100,'category'=>'base','valid_from'=>'2026-01-01']);
  $this->get('/billing/cap-management?month=2026-07')->assertInertia(fn($p)=>$p->has('rows',1)->where('rows.0.cap_amount',4600));
  $this->get('/billing/workflow?month=2026-07')->assertInertia(fn($p)=>$p->where('board.rows.0.role.certificate_id',$new->id)->where('board.rows.0.role.role','self'));
  $period=app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id,'2026-07');$this->assertSame($new->id,$period->billingDetails()->sole()->recipient_certificate_id);
 }
 public function test_a_real_ambiguous_overlap_is_not_guessed_in_current_or_monthly_preview_selection():void {
  $this->certificate($this->child);$certs=$this->child->recipientCertificates()->get();
  $this->assertNull(RecipientCertificateSelection::current($certs,'2026-07-20'));$this->assertNull(RecipientCertificateSelection::forMonth($certs,'2026-07'));$this->assertNull($this->child->fresh()->activeRecipientCertificate);
 }
}
