<?php
namespace Tests\Feature\Billing;
use App\Models\{Facility,Child,UsageRecord,SupportPlan,ServiceCodeMaster,FacilityServiceSetting,BillingRuleVersion,User,Staff};
use App\Services\Billing\{BillingTimeAssessment,BillingRules,ServiceCodeResolver,BillingCalculationService,BillingCompletenessGuard,ExtensionStaffingReview,ExtensionSupportReview};
use App\Exceptions\BaseCodeResolutionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
class BillingTimeRulesTest extends TestCase {
 use RefreshDatabase;
 private Facility $facility;private Child $child;private SupportPlan $plan;
 protected function setUp(): void {
  parent::setUp();$this->facility=Facility::create(['name'=>'架空施設','capacity_per_day'=>10,'service_type'=>'houday','billing_type'=>'free','is_active'=>true]);
  $this->child=Child::create(['facility_id'=>$this->facility->id,'name'=>'架空児童','contract_status'=>'active']);
  $this->child->recipientCertificates()->create(['certificate_number'=>'fixture','status'=>'active','valid_from'=>'2026-04-01','service_type'=>'houday','copayment_cap_monthly'=>4600]);
  $this->plan=$this->child->supportPlans()->create(['plan_date'=>'2026-04-01','planned_start_time'=>'14:00','planned_end_time'=>'17:00','planned_duration_minutes'=>180,'guardian_agreement'=>true,'guardian_agreement_date'=>'2026-04-01',
   'extension_plan'=>['enabled'=>true,'reason'=>'保護者の勤務','before_minutes'=>60,'after_minutes'=>60,'model'=>'standard','band'=>'ordinary']]);
 }
 private function record(array $overrides=[],bool $school=true): UsageRecord {
  $r=UsageRecord::create(array_replace(['facility_id'=>$this->facility->id,'child_id'=>$this->child->id,'date'=>'2026-11-02','status'=>'attended','check_in_time'=>'14:00','check_out_time'=>'18:00','billing_target'=>true,'pickup_done'=>false,'dropoff_done'=>false],$overrides));
  DB::table('child_school_days')->insert(['facility_id'=>$this->facility->id,'child_id'=>$this->child->id,'date'=>$r->date->format('Y-m-d'),'is_school_day'=>$school,'created_at'=>now(),'updated_at'=>now()]);return $r;
 }
 private function evidence(array $overrides=[]): array {return array_replace(['extension_requested'=>true,'before_minutes'=>0,'after_minutes'=>60,'after_children'=>10,'after_staff'=>2,'after_qualified'=>1,'extension_confirmed'=>true,'requirements_confirmed'=>true,'transport_excluded'=>true,'opening_minutes'=>360],$overrides);}
 private function assess(UsageRecord $r):array{return app(BillingTimeAssessment::class)->assess($r,'houday');}
 private function code(string $name,int $units,array $conditions=[],string $category='addition'):ServiceCodeMaster{
  $c=ServiceCodeMaster::create(['revision_date'=>'2024-04-01','service_type'=>'houday','service_code'=>(string)(990000+ServiceCodeMaster::count()),'service_name'=>$name,'unit_count'=>$units,'unit_type'=>'per_day','category'=>$category,'conditions'=>$conditions,'valid_from'=>'2024-04-01']);
  if($category==='addition')FacilityServiceSetting::create(['facility_id'=>$this->facility->id,'service_code_master_id'=>$c->id,'is_enabled'=>true,'effective_from'=>'2024-04-01']);return $c;
 }
 private function extensionStaff(string $qualification = '', string $role = 'staff'): Staff {
  $person=Staff::create(['facility_id'=>$this->facility->id,'user_id'=>User::factory()->create()->id,'name'=>'架空配置職員','role'=>$role,'is_active'=>true]);
  if($qualification)$person->qualifications()->create(['qualification'=>$qualification]);
  return $person;
 }
 private function segment(Staff $person, string $from='17:00', string $to='18:00', bool $required=false, bool $nurse=false):array {
  return ['staff_id'=>$person->id,'from'=>$from,'to'=>$to,'required'=>$required,'nurse'=>$nurse];
 }
 private function coverage(UsageRecord $record,array $segments): array {
  $view=app(ExtensionStaffingReview::class)->forRecord($record,'houday');
  return ['basis'=>$view['basis'],'revision'=>$view['revision'],'source'=>'架空の出勤簿と配置記録','sides'=>[
   'after'=>['start'=>'17:00','end'=>'18:00','segments'=>$segments],
  ]];
 }
 public function test_facility_shortening_uses_actual_minutes_and_user_shortening_uses_plan():void {
  $r=$this->record(['check_out_time'=>'15:00','billing_context'=>['shortening_reason'=>'facility']]);$this->assertSame(60,$this->assess($r)['base_minutes']);
  $r->update(['billing_context'=>['shortening_reason'=>'user']]);$this->assertSame(180,$this->assess($r->fresh())['base_minutes']);
 }
 public function test_shortening_without_a_reason_is_stopped():void{$r=$this->record(['check_out_time'=>'15:00']);$this->expectException(BaseCodeResolutionException::class);$this->assess($r);}
 public function test_school_day_extension_uses_duration_even_when_it_ends_before_eighteen():void {
  $this->plan->update(['planned_start_time'=>'08:00','planned_end_time'=>'11:00']);$r=$this->record(['check_in_time'=>'08:00','check_out_time'=>'12:00','billing_context'=>$this->evidence()]);
  $a=$this->assess($r);$this->assertSame(180,$a['base_minutes']);$this->assertSame(60,$a['extension_minutes']);$this->assertSame('standard',$a['extension_tier']);
 }
 public function test_holiday_requires_five_hours_and_both_sides_are_aggregated_once():void {
  $this->plan->update(['planned_start_time'=>'10:00','planned_end_time'=>'15:00','planned_duration_minutes'=>300]);
  $r=$this->record(['check_in_time'=>'09:00','check_out_time'=>'16:00','billing_context'=>$this->evidence(['before_minutes'=>60,'before_children'=>10,'before_staff'=>2,'before_qualified'=>1])],false);
  $a=$this->assess($r);$this->assertSame(300,$a['base_minutes']);$this->assertSame(120,$a['extension_minutes']);$this->assertSame('long',$a['extension_tier']);
 }
 public function test_extension_is_capped_at_planned_duration():void {
  $r=$this->record(['check_out_time'=>'20:00','billing_context'=>$this->evidence(['after_minutes'=>180])]);$this->assertSame(60,$this->assess($r)['extension_minutes']);
 }
 public function test_thirty_minutes_requires_user_shortening_and_twenty_nine_is_refused():void {
  $r=$this->record(['check_out_time'=>'17:30','billing_context'=>$this->evidence(['after_minutes'=>30,'extension_shortening_reason'=>'user'])]);$this->assertSame('short',$this->assess($r)['extension_tier']);
  $r->update(['check_out_time'=>'17:29','billing_context'=>$this->evidence(['after_minutes'=>29,'extension_shortening_reason'=>'user'])]);$this->expectException(BaseCodeResolutionException::class);$this->assess($r->fresh());
 }
 public function test_facility_shortened_extension_is_not_treated_as_user_shortening():void {
  $r=$this->record(['check_out_time'=>'17:30','billing_context'=>$this->evidence(['after_minutes'=>30,'extension_shortening_reason'=>'facility'])]);$this->expectException(BaseCodeResolutionException::class);$this->assess($r);
 }
 public function test_missing_confirmation_or_staff_or_time_boundaries_is_stopped():void {
  $variants=[['extension_confirmed'=>false],['transport_excluded'=>false],['requirements_confirmed'=>false],['after_staff'=>1],['after_qualified'=>0],['after_children'=>11],['opening_minutes'=>359],['after_minutes'=>61]];
  $r=$this->record();foreach($variants as $v){$r->update(['billing_context'=>$this->evidence($v)]);try{$this->assess($r->fresh());$this->fail('Invalid evidence was accepted');}catch(BaseCodeResolutionException $e){$this->assertNotEmpty($e->getMessage());}}
 }
 public function test_missing_plan_consent_is_stopped():void {
  $this->plan->update(['guardian_agreement'=>false]);$r=$this->record(['billing_context'=>$this->evidence()]);$this->expectException(BaseCodeResolutionException::class);$this->assess($r);
 }
 public function test_medical_extension_needs_nursing_staff():void {
  $this->plan->update(['extension_plan'=>array_replace($this->plan->extension_plan,['band'=>'medical'])]);$r=$this->record(['billing_context'=>$this->evidence()]);
  try{$this->assess($r);$this->fail('Nursing evidence missing');}catch(BaseCodeResolutionException $e){$this->assertStringContainsString('看護',$e->getMessage());}
  $r->update(['billing_context'=>$this->evidence(['after_nurses'=>1])]);$this->assertSame('medical',$this->assess($r->fresh())['band']);
 }
 public function test_clock_threshold_never_creates_an_extension_without_evidence():void {
  $this->code('旧延長支援加算',61,['extension_after'=>'18:00']);$r=$this->record(['check_out_time'=>'20:00']);
  $this->assertCount(0,app(ServiceCodeResolver::class)->resolveAdditions($r,$this->facility,'2026-11'));
 }
 public function test_exactly_one_enabled_extension_tier_is_selected():void {
  $standard=$this->code('延長標準',92,['extension_tier'=>'standard']);$this->code('延長長時間',123,['extension_tier'=>'long']);
  $r=$this->record(['billing_context'=>$this->evidence()]);$codes=app(ServiceCodeResolver::class)->resolveAdditions($r,$this->facility,'2026-11');$this->assertSame([$standard->id],$codes->pluck('id')->all());
  $this->code('延長重複',92,['extension_tier'=>'standard']);$this->expectException(BaseCodeResolutionException::class);app(ServiceCodeResolver::class)->resolveAdditions($r,$this->facility,'2026-11');
 }
 public function test_extension_without_a_matching_code_does_not_silently_disappear():void {$r=$this->record(['billing_context'=>$this->evidence()]);$this->expectException(BaseCodeResolutionException::class);app(ServiceCodeResolver::class)->resolveAdditions($r,$this->facility,'2026-11');}
 public function test_future_rules_are_immutable_and_do_not_rewrite_history_or_other_facilities():void {
  $service=app(BillingRules::class);$old=$service->forDate($this->facility->id,'2026-11-02');$rules=$old->rules;$rules['school_max_minutes']=240;
  $next=BillingRuleVersion::create(['facility_id'=>$this->facility->id,'effective_from'=>'2027-04-01','schema_version'=>1,'rules'=>$rules]);
  $this->assertSame($old->id,$service->forDate($this->facility->id,'2026-11-02')->id);$this->assertSame($next->id,$service->forDate($this->facility->id,'2027-04-01')->id);
  $other=Facility::create(['name'=>'別施設']);$this->assertSame($old->id,$service->forDate($other->id,'2027-04-01')->id);
  $this->expectException(\LogicException::class);$next->update(['rules'=>$old->rules]);
 }
 public function test_calculation_snapshot_and_new_evidence_are_encrypted_and_stale_output_is_refused():void {
  $this->code('基本',600,[],'base');$this->code('迎え',54,['requires_pickup'=>true]);$this->code('延長標準',92,['extension_tier'=>'standard']);
  $r=$this->record(['billing_context'=>$this->evidence()]);
  $admin=$this->extensionStaff('hoikushi','admin');$helper=$this->extensionStaff();
  app(ExtensionStaffingReview::class)->record($this->facility->id,$r->id,$this->coverage($r,[$this->segment($admin,required:true),$this->segment($helper)]),$admin->user_id);
  $period=app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id,'2026-11');
  $detail=$period->billingDetails->sole();$this->assertSame(692,(int)$detail->total_units);
  $pdo=DB::connection()->getPdo();foreach([['usage_records','billing_context',$r->id],['support_plans','extension_plan',$this->plan->id],['daily_service_records','calculation_snapshot',$detail->dailyServiceRecords->first()->id]] as [$table,$field,$id])$this->assertStringStartsWith(\App\Privacy\Cipher::PREFIX,$pdo->query("SELECT $field FROM $table WHERE id=".(int)$id)->fetchColumn());
  $this->artisan('privacy:verify')->assertSuccessful();$r->update(['pickup_done'=>true]);$this->expectException(\Illuminate\Validation\ValidationException::class);app(BillingCompletenessGuard::class)->assertDetail($detail->fresh());
 }
 public function test_monthly_review_warns_about_extension_candidates_and_missing_charge_selection():void {
  $this->travelTo(now('Asia/Tokyo')->setDate(2026,12,8));
  $school=$this->record();$holiday=$this->record(['date'=>'2026-11-03','check_in_time'=>'10:00','check_out_time'=>'15:30','billing_context'=>['after_minutes'=>30]],false);
  $this->record(['date'=>'2026-11-04','check_in_time'=>'10:00','check_out_time'=>'15:00'],false);
  $rows=app(ExtensionSupportReview::class)->forMonth($this->facility,'2026-11')->keyBy('usage_id');
  $this->assertSame([$school->id,$holiday->id],$rows->keys()->all());
  $this->assertSame(180,$rows[$school->id]['base_limit']);
  $this->assertSame(['extension_record_review'],$rows[$school->id]['issues']);
  $this->assertSame(300,$rows[$holiday->id]['base_limit']);
  $this->assertSame(['extension_charge_not_selected'],$rows[$holiday->id]['issues']);
  $this->assertNull($rows[$school->id]['expected_code']);
 }
 public function test_missing_actual_staffing_blocks_the_added_charge_even_with_confirmed_counts():void {
  $this->code('基本',600,[],'base');$this->code('延長標準',92,['extension_tier'=>'standard']);
  $this->record(['billing_context'=>$this->evidence()]);
  try { app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id,'2026-11');$this->fail('実配置のない算定が通過しました'); }
  catch(\App\Exceptions\BillingIssueException $e){$this->assertSame('extension_staffing_actual_missing',$e->issueCode);}
  $this->assertDatabaseCount('daily_service_records',0);
 }
 public function test_extension_aggregate_units_are_checked_for_drafts_and_historical_claims_remain_readable(): void
 {
  $month = '2026-11';
  $this->travelTo(now('Asia/Tokyo')->setDate(2026, 12, 8));
  $this->code('基本', 600, [], 'base');
  $extension = $this->code('延長標準', 92, ['extension_tier' => 'standard']);
  $record = $this->record(['billing_context' => $this->evidence()]);
  $admin = $this->extensionStaff('hoikushi', 'admin');
  $helper = $this->extensionStaff();
  $this->actingAs($admin->user);
  app(ExtensionStaffingReview::class)->record($this->facility->id, $record->id,
   $this->coverage($record, [$this->segment($admin, required: true), $this->segment($helper)]), $admin->user_id);
  $calculate = fn () => app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id, $month);
  $period = $calculate();
  $detail = $period->billingDetails()->sole();
  $guard = app(BillingCompletenessGuard::class);
  $guard->assertDetail($detail);
  $line = $detail->billingDetailLines()->where('service_code_master_id', $extension->id)->sole();
  $line->update(['units_per_count' => 91]);
  $this->assertSame(692, (int) $detail->total_units);
  $message = '2026-11の延長支援加算の提出明細が日別の算定記録と一致しません。';
  $params = ['month' => $month, 'child_id' => $this->child->id];
  $this->get(route('billing.extension-support.index', $params))->assertInertia(fn ($page) => $page
   ->where('rows.0.status', 'aggregate_mismatch')->where('rows.0.issues.0', $message));
  $this->get(route('billing.board.preflight', $params))->assertInertia(fn ($page) => $page
   ->where('selected.monthly', fn ($findings) => $findings->contains(fn ($finding) =>
    $finding['level'] === 'blocked' && $finding['message'] === $message)));
  try {
   $guard->assertDetail($detail);
   $this->fail('An extension detail with stale aggregate units must block confirmation.');
  } catch (\App\Exceptions\BillingIssueException $error) {
   $this->assertSame('extension_aggregate_mismatch', $error->issueCode);
  }

  $period = $calculate();
  $detail = $period->billingDetails()->sole();
  $guard->assertDetail($detail);
  $this->assertSame('matched', app(ExtensionSupportReview::class)->forMonth($this->facility, $month)->sole()['status']);
  $detail->billingDetailLines()->where('service_code_master_id', $extension->id)->sole()->update(['units_per_count' => 91]);
  $period->update(['status' => 'confirmed']);
  $detail->update(['status' => 'confirmed']);
  $guard->assertDetail($detail);
  $this->assertTrue(app(ExtensionSupportReview::class)->forMonth($this->facility, $month)->sole()['historical']);
 }
 public function test_other_designations_and_unplanned_extension_are_routed_to_individual_review():void {
  $this->travelTo(now('Asia/Tokyo')->setDate(2026,12,8));
  $r=$this->record(['billing_context'=>$this->evidence()]);
  $review=app(ExtensionSupportReview::class);
  $this->plan->update(['extension_plan'=>array_replace($this->plan->extension_plan,['model'=>'other'])]);
  $this->assertSame(['extension_model_unsupported'],$review->forMonth($this->facility,'2026-11')->sole()['issues']);
  $this->plan->update(['extension_plan'=>array_replace($this->plan->extension_plan,['model'=>'standard','after_minutes'=>0])]);
  $this->assertSame(['extension_side_unplanned'],$review->forMonth($this->facility,'2026-11')->sole()['issues']);
  $this->expectException(BaseCodeResolutionException::class);
  $this->assess($r->fresh());
 }
 public function test_staffing_uses_actual_intervals_counts_distinct_workers_and_accepts_handover():void {
  $record=$this->record(['billing_context'=>$this->evidence()]);
  $admin=$this->extensionStaff('hoikushi','admin');$helper=$this->extensionStaff();$relief=$this->extensionStaff();
  $this->actingAs($admin->user);
  $post=fn(array $segments)=>$this->postJson(route('billing.extension-support.staffing',$record),$this->coverage($record,$segments));
  $post([$this->segment($admin,required:true),$this->segment($admin,required:true),$this->segment($helper,'17:10')])->assertRedirect();
  $service=app(ExtensionStaffingReview::class);$result=$service->forRecord($record,'houday');
  $this->assertFalse($result['passes']);
  $this->assertSame(['from'=>1020,'to'=>1030,'count'=>1,'qualified'=>1,'nurses'=>0],$result['checks']['after']['gaps'][0]);
  $source=\App\Models\BillingExtensionStaffing::sole();
  $this->assertStringNotContainsString('架空の出勤簿',$source->getRawOriginal('evidence'));
  $post([$this->segment($admin,required:true),$this->segment($helper,'17:00','17:30'),$this->segment($relief,'17:30')])->assertRedirect();
  $this->assertTrue($service->forRecord($record,'houday')['passes']);
  $this->get(route('billing.extension-support.index',['month'=>'2026-11','usage_id'=>$record->id]))->assertInertia(fn($p)=>
   $p->component('Billing/ExtensionSupport')->has('staffing.history',2)->where('staffing.passes',true));
  $record->update(['dropoff_done'=>true]);
  $this->assertFalse($service->forRecord($record->fresh(),'houday')['current']);
 }
 public function test_medical_staffing_uses_the_qualification_register_and_stays_within_facility():void {
  $this->plan->update(['extension_plan'=>array_replace($this->plan->extension_plan,['band'=>'medical'])]);
  $record=$this->record(['billing_context'=>$this->evidence(['after_nurses'=>1])]);
  $admin=$this->extensionStaff('jidou_hattatsu_kanri','admin');$helper=$this->extensionStaff();
  $this->actingAs($admin->user);$path=route('billing.extension-support.staffing',$record);
  $foreign=Staff::create(['facility_id'=>Facility::create(['name'=>'別施設'])->id,'user_id'=>User::factory()->create()->id,'name'=>'別施設職員','role'=>'staff']);
  $this->postJson($path,$this->coverage($record,[$this->segment($admin,required:true),$this->segment($foreign,nurse:true)]))->assertNotFound();
  $this->postJson($path,$this->coverage($record,[$this->segment($admin,required:true),$this->segment($helper,nurse:true)]))->assertRedirect();
  $service=app(ExtensionStaffingReview::class);
  $this->assertFalse($service->forRecord($record,'houday')['passes']);
  $helper->qualifications()->create(['qualification'=>'kango']);
  $this->assertFalse($service->forRecord($record,'houday')['current']);
  $this->postJson($path,$this->coverage($record,[$this->segment($admin,required:true),$this->segment($helper,nurse:true)]))->assertRedirect();
  $this->assertTrue($service->forRecord($record,'houday')['passes']);
  $this->actingAs($helper->user)->postJson($path,$this->coverage($record,[$this->segment($admin,required:true)]))->assertForbidden();
 }
 public function test_confirmed_extension_remains_readable_without_new_staffing_evidence():void {
  $this->code('基本',600,[],'base');$this->code('延長標準',92,['extension_tier'=>'standard']);
  $r=$this->record(['billing_context'=>$this->evidence()]);
  $admin=$this->extensionStaff('hoikushi','admin');$helper=$this->extensionStaff();
  $payload=$this->coverage($r,[$this->segment($admin,required:true),$this->segment($helper)]);
  app(ExtensionStaffingReview::class)->record($this->facility->id,$r->id,$payload,$admin->user_id);
  $period=app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id,'2026-11');
  $detail=$period->billingDetails()->sole();$period->update(['status'=>'confirmed']);$detail->update(['status'=>'confirmed']);
  \App\Models\BillingExtensionStaffing::query()->delete(); // Simulate a claim from before the staffing review was introduced.
  app(BillingCompletenessGuard::class)->assertDetail($detail->fresh());
  $this->actingAs($admin->user)->postJson(route('billing.extension-support.staffing',$r),$payload)->assertStatus(423);
  $this->assertSame(692,(int)$detail->fresh()->total_units);
 }
 public function test_shortening_affects_the_persisted_base_code_and_export_snapshot():void {
  $this->code('基本短時間',100,['time_category'=>1],'base');$this->code('基本標準',200,['time_category'=>2],'base');
  $r=$this->record(['check_out_time'=>'15:00','billing_context'=>['shortening_reason'=>'facility']]);
  $period=app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id,'2026-11');$daily=$period->billingDetails->sole()->dailyServiceRecords->sole();
  $this->assertSame(100,(int)$daily->units);$this->assertSame(60,$daily->calculation_snapshot['base_minutes']);
 }
 public function test_billable_false_excludes_transport_and_extension():void {
  $this->code('迎え',54,['requires_pickup'=>true]);$r=$this->record(['billing_target'=>false,'pickup_done'=>true,'billing_context'=>$this->evidence()]);$this->assertCount(0,app(ServiceCodeResolver::class)->resolveAdditions($r,$this->facility,'2026-11'));
 }
 public function test_templates_never_mark_a_planned_transport_as_complete():void {
  $this->child->update(['pickup_required'=>true]);$this->child->schedules()->create(['day_of_week'=>'mon','start_date'=>'2026-01-01','status'=>'regular']);
  $result=app(\App\Services\DailyAttendanceRoster::class)->forDate($this->facility->id,'2026-11-02');
  $row=collect($result['rows'])->sole();$this->assertFalse($row['pickup_done']);$this->assertFalse($row['dropoff_done']);
 }
 public function test_rule_settings_require_admin_and_reject_backdating_and_invalid_thresholds():void {
  $user=User::factory()->create();$staff=Staff::create(['user_id'=>$user->id,'facility_id'=>$this->facility->id,'name'=>'架空管理者','role'=>'admin','is_active'=>true]);
  $rules=config('billing_rules.defaults');$this->actingAs($user)->get('/billing/settings/rules')->assertOk();
  $this->postJson('/billing/settings/rules',['effective_from'=>now()->subDay()->toDateString(),'rules'=>$rules])->assertUnprocessable();
  $invalid=$rules;$invalid['extension_long_minimum']=20;
  $this->postJson('/billing/settings/rules',['effective_from'=>now()->addMonth()->toDateString(),'rules'=>$invalid])->assertUnprocessable();
  $date=now()->addMonth()->toDateString();$rules['school_max_minutes']=240;
  $this->postJson('/billing/settings/rules',['effective_from'=>$date,'rules'=>$rules])->assertRedirect();
  $this->postJson('/billing/settings/rules',['effective_from'=>$date,'rules'=>$rules])->assertUnprocessable();
  $staff->update(['role'=>'leader']);$this->postJson('/billing/settings/rules',['effective_from'=>now()->addMonths(2)->toDateString(),'rules'=>$rules])->assertForbidden();
 }

 public function test_future_addition_switches_keep_the_old_code_enabled_for_old_dates():void {
  $code=$this->code('迎え',54,['requires_pickup'=>true]);$setting=FacilityServiceSetting::where('service_code_master_id',$code->id)->sole();
  $setting->update(['is_enabled'=>false,'effective_from'=>'2027-04-01']);
  $resolver=app(ServiceCodeResolver::class);$this->assertCount(1,$resolver->getActiveCodesForFacility($this->facility->id,'2026-11-02'));
  $this->assertCount(0,$resolver->getActiveCodesForFacility($this->facility->id,'2027-04-01'));
 }

 public function test_migration_adds_evidence_without_rewriting_existing_encrypted_values():void {
  $r=$this->record();$this->code('迎え',54,['requires_pickup'=>true]);
  $migration=require database_path('migrations/2026_11_29_000001_add_billing_time_evidence.php');$migration->down();
  $pdo=DB::connection()->getPdo();
  $columns=DB::connection()->getSchemaBuilder()->getColumnListing('usage_records');
  $this->assertContains('check_in_time',$columns);
  $sql=DB::table('usage_records')->select($columns)->orderBy('id')->toSql();
  $before=$pdo->query($sql)->fetchAll(\PDO::FETCH_NUM);
  $this->assertNotEmpty($before);
  $migration->up();$this->assertSame($before,$pdo->query($sql)->fetchAll(\PDO::FETCH_NUM));
  $this->assertSame(1,DB::table('billing_rule_versions')->count());$this->assertSame(1,DB::table('facility_service_setting_versions')->count());
  $this->artisan('privacy:verify')->assertSuccessful();
 }
 public function test_in_progress_attendance_cannot_be_billed_as_a_completed_service():void {
  $r=$this->record(['check_out_time'=>null]);$this->expectException(BaseCodeResolutionException::class);$this->assess($r);
 }

 public function test_one_plan_can_provide_different_school_and_holiday_times():void {
  $ep=$this->plan->extension_plan;$ep['school_day']=['enabled'=>true,'start_time'=>'14:00','end_time'=>'17:00','minutes'=>180,'before_minutes'=>0,'after_minutes'=>60];
  $ep['holiday']=['enabled'=>true,'start_time'=>'10:00','end_time'=>'15:00','minutes'=>300,'before_minutes'=>0,'after_minutes'=>60];$this->plan->update(['extension_plan'=>$ep]);
  $school=$this->record(['billing_context'=>$this->evidence()]);$holiday=$this->record(['date'=>'2026-11-03','check_in_time'=>'10:00','check_out_time'=>'16:00','billing_context'=>$this->evidence()],false);
  $this->assertSame(180,$this->assess($school)['base_minutes']);$this->assertSame(300,$this->assess($holiday)['base_minutes']);$this->assertSame('standard',$this->assess($holiday)['extension_tier']);
 }

 public function test_day_schedules_and_extension_reason_are_in_the_plan_document():void {
  $ep=$this->plan->extension_plan;$ep['holiday']=['enabled'=>true,'start_time'=>'10:00','end_time'=>'15:00','minutes'=>300,'before_minutes'=>0,'after_minutes'=>60];$this->plan->update(['extension_plan'=>$ep]);
  $html=view('support-plans.pdf',['plan'=>$this->plan->fresh(),'child'=>$this->child,'facility'=>$this->facility])->render();
  foreach(['学校休業日・児童発達支援','10:00','15:00','300','保護者の勤務'] as $text)$this->assertStringContainsString($text,$html);
  \Illuminate\Support\Facades\Storage::fake('local');$path=app(\App\Services\SupportPlanPdfService::class)->generate($this->plan->fresh());
  $this->assertStringStartsWith('%PDF',\Illuminate\Support\Facades\Storage::disk('local')->get($path));
 }

}
