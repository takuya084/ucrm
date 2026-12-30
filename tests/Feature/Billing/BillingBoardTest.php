<?php
namespace Tests\Feature\Billing;
use App\Models\{BillingChildCase,BillingDetail,BillingExport,Child,Facility,GuardianInvoice,Staff,UsageRecord,User};
use App\Models\{CopaymentCapManagement,ExternalFacility};
use App\Services\Billing\{BillingBoard,BillingCalculationService,BillingClaimScope,BillingWorkflow};
use App\Services\Billing\PerformanceGuardianConfirmation;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Storage};
use Tests\TestCase;

class BillingBoardTest extends TestCase {
 use RefreshDatabase;
 private Facility $facility;private array $fixture;
 protected function setUp():void {
  parent::setUp();$this->travelTo(Carbon::parse('2026-08-02 12:00:00','Asia/Tokyo'));
  $this->facility=Facility::create(['name'=>'架空ボード施設','facility_code'=>'1234567890','area_category_code'=>'01','capacity_per_day'=>10,'area_unit_price'=>10,'billing_type'=>'free','is_active'=>true]);
  $user=User::factory()->create();Staff::create(['facility_id'=>$this->facility->id,'user_id'=>$user->id,'name'=>'架空請求担当','role'=>'admin','is_active'=>true]);$this->actingAs($user);
  require_once base_path('tests/Fixtures/guardian-print.php');$this->fixture=guardianPrintFixture($this->facility,3);
  $this->fixture['period']->update(['status'=>'draft']);$this->fixture['period']->billingDetails()->get()->each(fn($d)=>$d->update(['status'=>'draft']));
  foreach($this->fixture['invoices'] as $i)$i->update(['paid_amount'=>0,'paid_at'=>null,'payment_status'=>'unpaid']);
  $shift=\App\Models\MonthlyShift::create(['facility_id'=>$this->facility->id,'year'=>2026,'month'=>7]);
  foreach(['leader','staff'] as $index=>$role){$staff=Staff::create(['facility_id'=>$this->facility->id,'user_id'=>User::factory()->create()->id,'name'=>'架空配置職員'.$index,'role'=>$role,'is_active'=>true]);\App\Models\ShiftEntry::create(['monthly_shift_id'=>$shift->id,'staff_id'=>$staff->id,'date'=>'2026-07-01','work_type'=>'日勤']);}
  config(['billing_workflow.required'=>true]);Storage::fake('local');
 }
 protected function tearDown():void {$this->travelBack();parent::tearDown();}
 private function state():array {return app(BillingBoard::class)->state($this->facility->id,'2026-07');}
 public function test_overview_loads_guardians_in_batches_and_refreshes_only_affected_invoice_evidence(): void
 {
  $read = function () {
   $overview = app(BillingWorkflow::class)->overview($this->facility->id, '2026-07', false);
   return collect($overview['steps'][4]['tasks'])->pluck('token', 'child_id')->all();
  };
  DB::enableQueryLog();
  try {
   $before = $read();
   $queries = collect(DB::getQueryLog())->filter(fn ($q) => preg_match('/\bfrom\s+["`]?guardians\b/i', $q['query']));
  } finally {
   DB::disableQueryLog();
   DB::flushQueryLog();
  }
  $this->assertCount(3, $before);
  // The month roster and the details each load their own relationship once.
  $this->assertLessThanOrEqual(2, $queries->count());
  $id = array_key_first($before);
  $guardian = Child::findOrFail($id)->guardians()->firstOrFail();
  $guardian->name = '架空配布保護者 更新後';
  $guardian->save();
  $after = $read();
  $this->assertNotSame($before[$id], $after[$id]);
  unset($before[$id], $after[$id]);
  $this->assertSame($before, $after);
 }

 public function test_calculation_reads_the_same_closing_evidence_as_the_board_even_after_an_edit(): void
 {
  $workflow = app(BillingWorkflow::class);
  $read = function () use ($workflow) {
   $rows = $workflow->actualChildren($this->facility->id, '2026-07');
   $this->assertSame($workflow->overview($this->facility->id, '2026-07', false)['actual_children'], $rows);
   return collect($rows)->keyBy('child_id');
  };
  $ids = $this->ids();
  $this->assertCount(3, $read());
  $this->act('close', $ids)->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame(3, $read()->where('done', true)->count());
  $record = UsageRecord::where('child_id', $ids[0])->sole();
  $record->update(['check_out_time'=>null]);
  $changed = $read();
  $this->assertFalse($changed[$ids[0]]['done']);
  $this->assertTrue($changed[$ids[0]]['changed']);
  $this->assertNotEmpty($changed[$ids[0]]['issues']);
  $this->assertSame(2, $changed->where('done', true)->count());
 }
 public function test_next_work_distinguishes_time_gaps_from_opening_date_and_keeps_parallel_checks(): void
 {
  $this->travelTo(Carbon::parse('2026-07-31 18:00:00','Asia/Tokyo'));
  [$first,$second]=$this->ids();
  $record=UsageRecord::where('child_id',$second)->sole();
  $record->update(['check_out_time'=>null]);
  $board=$this->state();
  $agenda=app(\App\Services\Billing\BillingAgenda::class);
  $plan=$agenda->project($board,$this->facility->id,null,true);
  $this->assertSame($second,$plan['agenda']['current']['child']);
  $this->assertSame('check_out_time',$plan['agenda']['current']['item']['field']);
  $this->assertCount(3,collect($plan['agenda']['waiting'])->where('wait','date'));
  $this->assertCount(1,collect($plan['flow'])->where('current',true));
  $this->assertFalse(collect($plan['agenda']['pending'])->contains('key','close'));
  $this->assertSame($board['rows'][0]['work'],$plan['rows'][0]['work']);
  $this->assertSame($first,$agenda->project($board,$this->facility->id,$first,true)['agenda']['current']['child']);
  $this->assertNull($record->fresh()->check_out_time);
 }

 public function test_another_month_remains_visible_without_taking_over_the_current_month(): void
 {
  $board=$this->state();
  $board['rows']=[];
  $board['late']=[['month'=>'2026-06','child_id'=>$this->ids()[0],'name'=>'架空児童']];
  $agenda=app(\App\Services\Billing\BillingAgenda::class)->project($board,$this->facility->id,null,true)['agenda'];
  $this->assertNull($agenda['current']);
  $this->assertSame('2026-06',$agenda['alerts'][0]['month']);
  $step=app(\App\Services\Billing\BillingAgenda::class)->project($board,$this->facility->id,null,true)['flow'][0];
  $this->assertSame(1,$step['other_months']);
  $this->assertSame(0,$step['alerts']);
  $this->assertStringContainsString('month=2026-06',$agenda['alerts'][0]['href']);
 }

 // 仕様変更（UI/UX改善）: 以前は児童ごとの総合チェックで「確認結果を記録」するまで確定を次の作業にしなかった。
 // 提出を止める問題（blocked）は児童ごとの修正作業として残し、止めない確認は確定ダイアログで件数を示して確認させる。
 public function test_next_work_offers_preparation_without_per_child_review_and_office_blockers_prevent_recommending_it(): void
 {
  $this->closeAll();
  $board=$this->state();
  $agenda=app(\App\Services\Billing\BillingAgenda::class);
  $plan=$agenda->project($board,$this->facility->id,null,true);
  $this->assertSame('prepare',$plan['agenda']['current']['key']);
  $this->assertEqualsCanonicalizing($this->ids(),$plan['agenda']['current']['ids']);
  $this->assertSame(12+13+1,$plan['agenda']['current']['unverified']);
  $this->assertFalse(collect($plan['agenda']['pending'])->contains('key','preflight'));
  $board['office_issues']=[['message'=>'設定を確認']];
  $plan=$agenda->project($board,$this->facility->id,null,false);
  $this->assertFalse(collect($plan['agenda']['pending'])->contains('key','prepare'));
  $this->assertSame('external',collect($plan['agenda']['waiting'])->firstWhere('key','office')['wait']);
  $this->assertSame('office',$agenda->project($board,$this->facility->id,null,true)['agenda']['current']['key']);
  $this->assertSame(0,BillingExport::count());
 }

 private function ids():array {return array_map(fn($c)=>$c->id,$this->fixture['children']);}
 private function act(string $action,array $ids,array $data=[]){
  $rows=collect($this->state()['rows'])->keyBy('child_id');
  if ($action==='prepare' && !isset($data['acknowledged'])) {
    $data+=\App\Services\Billing\BillingAcknowledgement::summary(
     app(\App\Services\Billing\BillingPreflight::class)->assess($this->facility,'2026-07',$ids));
   }
   return $this->postJson('/billing/workflow/action',['month'=>'2026-07','action'=>$action,'child_ids'=>$ids,'tokens'=>collect($ids)->mapWithKeys(fn($id)=>[$id=>$rows[$id]['token']])->all(),'confirmed'=>true,'data'=>$data]);
 }
 private function closeAll():void {$this->act('close',$this->ids())->assertRedirect()->assertSessionHasNoErrors();$this->act('calculate',$this->ids())->assertRedirect()->assertSessionHasNoErrors();}

 public function test_base_claim_aggregation_is_checked_and_repairable_from_the_billing_board(): void
 {
  [$first, $second] = $this->ids();
  $this->closeAll();
  $detail = BillingDetail::where('child_id', $first)->sole();
  $line = $detail->billingDetailLines()->sole();
  $originalCode = $line->service_code;
  $originalUnits = $line->units_per_count;
  $row = fn (int $child) => collect($this->state()['rows'])->firstWhere('child_id', $child);
  $check = function () use ($row, $first, $second) {
   $this->assertSame('calculate', $row($first)['action']);
   $this->assertSame('base_aggregate_mismatch', $row($first)['issue']['code']);
   $this->assertSame('prepare', $row($second)['action']);
  };
  $line->update(['units_per_count' => $originalUnits - 1]);
  $check();
  $line->update(['units_per_count' => $originalUnits, 'service_code' => '999999']);
  $check();
  $this->act('prepare', [$first])->assertUnprocessable();
  $detail->dailyServiceRecords()->sole()->update(['service_code' => '999999']);
  $check(); // Matching text between two stored rows cannot override the code in the master.

  $this->act('calculate', [$first])->assertRedirect()->assertSessionHasNoErrors();
  $detail = BillingDetail::where('child_id', $first)->sole();
  $this->assertSame($originalCode, $detail->billingDetailLines()->sole()->service_code);
  $this->assertSame($originalUnits, $detail->billingDetailLines()->sole()->units_per_count);
  $this->assertSame('prepare', $row($first)['action']);
  $this->act('prepare', $this->ids())->assertRedirect()->assertSessionHasNoErrors();

  $detail->billingDetailLines()->sole()->update(['units_per_count' => $originalUnits - 1]);
  app(\App\Services\Billing\BillingCompletenessGuard::class)->assertDetail($detail->fresh());
  $this->assertTrue($row($first)['finalized']);
 }

 public function test_preflight_explains_daily_and_monthly_findings_and_keeps_warnings_advisory(): void
 {
  [$first,$second,$third]=$this->ids();
  $this->closeAll();
  $this->recordGuardian($first,'disputed')->assertRedirect()->assertSessionHasNoErrors();
  $childPage=fn($id)=>'/billing/workflow/preflight?month=2026-07&child_id='.$id;
  $this->get($childPage($first))->assertInertia(fn($p)=>$p->component('Billing/Board/Preflight')
   ->has('selected.areas',8)
   ->where('selected.days.0.date','2026-07-01')
   ->where('selected.days.0.level','blocked')
   ->where('selected.days.0.findings.0.href',fn($href)=>str_contains($href,'#guardian-confirmations'))
   ->where('selected.monthly',fn($rows)=>collect($rows)->contains(fn($row)=>$row['area']==='減算'&&$row['level']==='unknown')));
  $this->get($childPage($second))->assertInertia(fn($p)=>$p->where('selected.days.0.level','review'));
  $this->act('prepare',[$first])->assertUnprocessable();
  $this->assertDatabaseCount('billing_preflight_records',0);
  $this->act('prepare',[$second,$third])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertDatabaseCount('billing_preflight_records',2);
  $this->assertDatabaseMissing('billing_preflight_records',['child_id'=>$first]);
  $record=\App\Models\BillingPreflightRecord::where('child_id',$second)->sole();
  $this->assertSame('finalize',$record->kind);
  $this->assertStringNotContainsString('guardian_pending',$record->getRawOriginal('result'));
  $this->assertDatabaseHas('audit_logs',['action'=>'billing.preflight_finalize','auditable_id'=>$record->id,'facility_id'=>$this->facility->id]);
  $this->get($childPage($second))->assertInertia(fn($p)=>$p->where('selected.past',true)
   ->where('selected.can_record',false)->where('selected.history.0.kind','finalize')
   ->where('selected.history.0.actor',auth()->user()->name)->where('selected.days.0.level','review'));
 }

 public function test_reviewed_sources_keep_their_links_in_the_correct_stage_without_recommending_a_second_review(): void
 {
  [$first]=$this->ids();
  UsageRecord::where('child_id',$first)->sole()->update(['pickup_done'=>false,'dropoff_done'=>false]);
  $this->closeAll();
  $this->recordGuardian($first,'confirmed')->assertRedirect()->assertSessionHasNoErrors();
  $basis=app(\App\Services\Billing\BillingPreflight::class)->assess($this->facility,'2026-07',[$first])->get($first)['basis'];
  $this->postJson('/billing/workflow/preflight/'.$first,['month'=>'2026-07','basis'=>$basis])->assertRedirect()->assertSessionHasNoErrors();
  $board=$this->state();
  $stages=['guardian'=>'actual','reservation'=>'actual','transport'=>'actual','extension'=>'calculation','professional'=>'calculation','interoffice'=>'cap'];
  foreach($board['rows'] as &$entry){
   if($entry['child_id']!==$first)continue;
   foreach($stages as $key=>$stage)$entry['work'][]=['key'=>$key.':example','title'=>$key,'kind'=>'check','href'=>'#'.$key];
  }
  unset($entry);
  $plan=app(\App\Services\Billing\BillingAgenda::class)->project($board,$this->facility->id,$first,true);
  $row=collect($plan['rows'])->firstWhere('child_id',$first);
  $this->assertTrue($row['reviewed']);
  foreach($stages as $key=>$stage){
   $task=collect([$row['lead'],...$row['steps'],...$row['reference_tasks']])->where('key',$key.':example')->sole();
   $this->assertSame($stage,$task['stage']);
   $this->assertSame('#'.$key,$task['item']['href']);
  }
  $this->assertDatabaseCount('billing_preflight_records',1);
 }

 public function test_preflight_manual_history_checks_freshness_and_cannot_override_new_findings_or_read_another_facility(): void
 {
  [$first]=$this->ids();
  UsageRecord::where('child_id',$first)->sole()->update(['pickup_done'=>false,'dropoff_done'=>false]);
  $this->closeAll();
  $preflight=app(\App\Services\Billing\BillingPreflight::class);
  $basis=fn()=>$preflight->assess($this->facility,'2026-07',[$first])->get($first)['basis'];
  $post=fn($token)=>$this->postJson('/billing/workflow/preflight/'.$first,['month'=>'2026-07','basis'=>$token]);
  $old=$basis();
  $this->recordGuardian($first,'confirmed')->assertRedirect()->assertSessionHasNoErrors();
  $post($old)->assertUnprocessable()->assertJsonValidationErrors('preflight');
  $post($basis())->assertRedirect()->assertSessionHasNoErrors();
  $this->assertDatabaseHas('billing_preflight_records',['child_id'=>$first,'kind'=>'review']);
  $this->get('/billing/workflow/preflight?month=2026-07&child_id='.$first)->assertInertia(fn($p)=>$p
   ->where('selected.days.0.level','clear')->where('selected.history.0.kind','review'));
  $this->recordGuardian($first,'disputed')->assertRedirect()->assertSessionHasNoErrors();
  $this->act('prepare',[$first])->assertUnprocessable();
  $this->assertDatabaseCount('billing_preflight_records',1);

  $tenant=Facility::create(['name'=>'別施設']);
  $foreign=Child::create(['facility_id'=>$tenant->id,'name'=>'他施設の児童']);
  $this->get('/billing/workflow/preflight?month=2026-07&child_id='.$foreign->id)->assertNotFound();
  $this->postJson('/billing/workflow/preflight/'.$foreign->id,['month'=>'2026-07','basis'=>$basis()])->assertNotFound();
 }

 public function test_reservation_duration_difference_warns_without_blocking_prepare():void {
  config(['services.houkago_plus.base_url'=>'https://reservations.example.test']);
  $this->facility->update(['yoyaku_business_id'=>801,'yoyaku_api_token'=>'synthetic-token']);
  $child=$this->fixture['children'][0];$child->update(['yoyaku_user_id'=>8011]);
  $scope=app(\App\Services\Billing\ReservationAttendanceReview::class)->scope($this->facility);
  \App\Models\BillingReservationSnapshot::create(['facility_id'=>$this->facility->id,'year_month'=>'2026-07','evidence'=>[
   'scope'=>$scope,'days'=>['2026-07-01'=>['status'=>'loaded','verified_accounts'=>[8011],
    'bookings'=>[8011=>[['start'=>'15:00','end'=>'17:30']]]]],
  ]]);
  $this->closeAll();
  $row=collect($this->state()['rows'])->firstWhere('child_id',$child->id);
  $this->assertSame(1,$row['reservation_billing_alerts']);
  $this->assertSame('prepare',$row['action']);
  $this->act('prepare',$this->ids())->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame($this->ids(),BillingExport::sole()->child_ids);
 }

 public function test_day_review_projects_only_one_child_and_date_and_never_acknowledges_a_view(): void
 {
  [$first,$second]=$this->ids();
  $path='/billing/daily-records?month=2026-07&child_id='.$first.'&guardian_date=';
  $this->get($path.'2026-06-30')->assertNotFound();
  $this->get($path.'2026-07-01')->assertInertia(fn($page)=>$page
    ->component('Billing/DailyRecords/GuardianDay')
    ->where('child.id',$first)->where('check.date','2026-07-01')->where('check.status','unconfirmed')
    ->has('records',1)->has('check.history',0)->missing('children')->missing('check.source_hash')->missing('grouped'));
  $this->assertSame('unconfirmed',$this->guardianRow($first)['status']);
  $this->recordGuardian($first,'confirmed')->assertRedirect()->assertSessionHasNoErrors();
  $this->get($path.'2026-07-01')->assertInertia(fn($page)=>$page
    ->where('check.status','confirmed')->has('check.history',0)->missing('check.guardian'));
  $this->assertSame('unconfirmed',$this->guardianRow($second)['status']);
 }

 private function guardianRow(int $child): array
 {
  return app(PerformanceGuardianConfirmation::class)->forMonth($this->facility->id,'2026-07',$child,true)->first();
 }

 private function recordGuardian(int $child, string $status, array $overrides = [])
 {
  $row=$this->guardianRow($child);
  return $this->postJson('/billing/daily-records/guardian-confirmation', $overrides + [
   'child_id'=>$child,'date'=>$row['date'],'token'=>$row['token'],'status'=>$status,
   'at'=>'2026-08-02T09:00','method'=>'架空の確認方法','guardian'=>'架空保護者','note'=>'架空の照合メモ',
  ]);
 }

 public function test_guardian_confirmation_list_and_nonblocking_warning_use_the_selected_child_and_visit(): void
 {
  [$first,$second,$third]=$this->ids();
  $this->closeAll();
  $this->recordGuardian($first,'confirmed')->assertRedirect()->assertSessionHasNoErrors();
  $this->get('/billing/daily-records?month=2026-07&guardian=pending')->assertInertia(fn($page)=>$page
   ->has('guardianConfirmations',2)
   ->where('guardianConfirmations.0.child_id',$second)
   ->where('guardianConfirmations.0.date','2026-07-01')
   ->where('guardianConfirmations.0.label','未確認')
   ->where('guardianConfirmations.1.child_id',$third));
  $this->get('/billing/daily-records?month=2026-07&guardian=pending&overview=1&child_id='.$second)
   ->assertInertia(fn($page)=>$page->where('childId',null)->where('highlight',$second)
    ->where('guardianFilter','pending')->has('guardianConfirmations',2)->has('confirmedCells',1)
    ->where('confirmedCells.0.child_id',$first)->where('confirmedCells.0.label','確認済み')
    ->missing('confirmedCells.0.history')->missing('confirmedCells.0.token'));
  $this->get('/billing/daily-records?month=2026-07&child_id='.$first)->assertInertia(fn($page)=>$page
   ->has('guardianConfirmations',1)
   ->where('guardianConfirmations.0.label','確認済み')
   ->where('guardianConfirmations.0.history.0.method','架空の確認方法')
   ->where('guardianConfirmations.0.history.0.guardian','架空保護者')
   ->where('guardianConfirmations.0.history.0.recorded_by',auth()->user()->name));
  $row=collect($this->state()['rows'])->firstWhere('child_id',$second);
  $this->assertSame(1,$row['guardian_unconfirmed']);
  $this->assertSame('prepare',$row['action']);
  $this->act('prepare',$this->ids())->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame($this->ids(),BillingExport::sole()->child_ids);
  $stored=DB::connection()->getPdo()->query("SELECT payload FROM billing_workflow_events WHERE event_key LIKE 'guardian-actual:%'")->fetchColumn();
  $this->assertStringStartsWith('pii:v1:',$stored);
  $this->assertStringNotContainsString('架空保護者',$stored);
  $this->recordGuardian($first,'disputed')->assertUnprocessable();
 }

 public function test_disagreement_excludes_only_that_child_until_actuals_are_corrected_and_reconfirmed(): void
 {
  [$first,$second,$third]=$this->ids();
  $this->closeAll();
  $this->recordGuardian($first,'disputed')->assertRedirect()->assertSessionHasNoErrors();
  $this->recordGuardian($first,'confirmed')->assertUnprocessable();
  $this->recordGuardian($first,'recheck_pending')->assertUnprocessable();
  $row=collect($this->state()['rows'])->firstWhere('child_id',$first);
  $this->assertSame('guardian_review',$row['state']);
  $this->assertSame('2026-07-01',$row['guardian_dispute_date']);
  $this->act('prepare',[$first])->assertUnprocessable();
  $this->patchJson('/billing/'.$this->fixture['period']->id.'/confirm')->assertUnprocessable();
  $this->get(route('billing.performance-pdf-bundle',$this->fixture['period']->id))->assertDownload();
  $this->act('prepare',[$second,$third])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame([$second,$third],BillingExport::sole()->child_ids);

  $this->assertSame('内容相違あり',$this->guardianRow($first)['label']);
  $record=UsageRecord::where('child_id',$first)->sole();
  $previousToken=$this->guardianRow($first)['token'];
  $record->update(['check_out_time'=>'17:20']);
  $this->recordGuardian($first,'recheck_pending',['token'=>$previousToken])->assertUnprocessable();
  $this->recordGuardian($first,'recheck_pending')->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame('再確認待ち',$this->guardianRow($first)['label']);
  $this->act('close',[$first])->assertRedirect()->assertSessionHasNoErrors();
  $this->act('calculate',[$first])->assertRedirect()->assertSessionHasNoErrors();
  $this->act('prepare',[$first])->assertUnprocessable();

  $this->recordGuardian($first,'confirmed',['at'=>'2026-08-02T10:00'])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame(['確認済み','再確認待ち','内容相違あり'],array_column($this->guardianRow($first)['history'],'status'));
  $this->act('prepare',[$first])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame([$first],BillingExport::latest('id')->firstOrFail()->child_ids);
 }

 public function test_edit_after_confirmation_requires_recheck_and_foreign_or_paid_records_cannot_be_changed(): void
 {
  [$first,$second]=$this->ids();
  $this->recordGuardian($first,'confirmed')->assertRedirect()->assertSessionHasNoErrors();
  $token=$this->guardianRow($first)['token'];
  $record=UsageRecord::where('child_id',$first)->sole();
  $record->update(['pickup_done'=>!$record->pickup_done]);
  $this->assertSame('再確認待ち',$this->guardianRow($first)['label']);
  $this->recordGuardian($first,'confirmed',['token'=>$token])->assertUnprocessable();
  $other=Facility::create(['name'=>'別施設']);
  $foreign=Child::create(['facility_id'=>$other->id,'name'=>'別施設児童','contract_status'=>'active']);
  $this->recordGuardian($first,'disputed',['child_id'=>$foreign->id])->assertNotFound();
  $this->fixture['invoices'][1]->update(['paid_amount'=>10,'payment_status'=>'partial']);
  $this->recordGuardian($second,'confirmed')->assertUnprocessable();
  $this->assertSame('未確認',$this->guardianRow($second)['label']);
  $this->assertSame(['確認済み'],array_column($this->guardianRow($first)['history'],'status'));
 }
 public function test_board_get_is_read_only_and_has_one_server_selected_next_action():void {
  $before=DB::table('audit_logs')->count();$this->get('/billing/workflow?month=2026-07')->assertOk()->assertInertia(fn($p)=>$p->component('Billing/Board/Index')->where('board.primary.action','close')->has('board.rows',3)->where('board.month_label','2026年7月利用分（8月10日提出）'));
  $this->assertDatabaseCount('billing_child_cases',0);$this->assertDatabaseCount('billing_workflow_events',0);$this->assertSame($before,DB::table('audit_logs')->count());
 }
 public function test_filter_partition_and_counts_match_actual_rows_including_cap_wait_and_proxy_ready():void {
  $rows=$this->state()['rows'];$counts=$this->state()['filter_counts'];$this->assertSame(3,$counts['all']);$this->assertSame(3,$counts['attention']);
  foreach(['cap_wait','unpaid','grant_wait','resubmission_wait','correction_wait'] as $state){
   $row=['on_hold'=>false,'proxy_ready'=>false,'overpayment'=>null,'state'=>$state];
   $this->assertSame('waiting',\App\Services\Billing\BillingBoardPresentation::filter($row));
   $row['proxy_ready']=true;$this->assertSame('attention',\App\Services\Billing\BillingBoardPresentation::filter($row));
  }
  $ids=$this->ids();$this->act('hold',[$ids[0]],['reason'=>'【架空】相手からの受領待ち'])->assertRedirect();
  $state=$this->state();foreach(['attention','waiting','held'] as $group)$this->assertSame(count(array_filter($state['rows'],fn($r)=>$r['filter_group']===$group)),$state['filter_counts'][$group]);
  $this->assertSame(2,$state['filter_counts']['attention']);$this->assertSame(1,$state['filter_counts']['held']);
 }
 public function test_paid_hold_display_matches_server_guard_for_all_payment_signals():void {
  $id=$this->ids()[0];$invoice=$this->fixture['invoices'][0];
  foreach([['paid_amount'=>40],['paid_at'=>'2026-07-10'],['payment_status'=>'partial'],['payment_status'=>'paid']] as $signal){
   $invoice->update(['paid_amount'=>0,'paid_at'=>null,'payment_status'=>'unpaid']);$invoice->update($signal);
   $row=collect($this->state()['rows'])->firstWhere('child_id',$id);$this->assertFalse($row['can_hold']);$this->assertStringContainsString('入金記録',$row['hold_reason']);
   $this->act('hold',[$id],['reason'=>'【架空】保留の試行'])->assertStatus(422);
  }
  $this->assertDatabaseCount('billing_child_cases',0);
 }
 public function test_existing_overpayment_is_visible_without_mutating_invoice_or_financial_state():void {
  $invoice=$this->fixture['invoices'][0];$invoice->update(['paid_amount'=>800,'copayment_amount'=>200,'total_amount'=>200,'payment_status'=>'paid','paid_at'=>'2026-07-10']);$before=$invoice->fresh()->getRawOriginal();
  $row=collect($this->state()['rows'])->firstWhere('child_id',$invoice->child_id);$this->assertSame(600,$row['overpayment']);$this->assertSame('attention',$row['filter_group']);$this->assertFalse($row['can_hold']);$this->assertSame($before,$invoice->fresh()->getRawOriginal());
 }
 public function test_payment_review_is_available_without_financial_approval_and_keeps_tenant_history_private():void {
  $invoice=$this->fixture['invoices'][0];$invoice->update(['paid_amount'=>800,'total_amount'=>200,'copayment_amount'=>200,'paid_at'=>'2026-07-10','payment_status'=>'paid']);$before=$invoice->fresh()->getRawOriginal();
  $other=Facility::create(['name'=>'【架空】別施設']);\App\Models\AuditLog::create(['facility_id'=>$other->id,'action'=>'updated','auditable_type'=>GuardianInvoice::class,'auditable_id'=>$invoice->id,'new_values'=>['paid_amount'=>123456]]);
  $this->get('/billing/workflow/invoices/'.$invoice->id.'/payment-review')->assertOk()->assertInertia(fn($p)=>$p->component('Billing/Board/PaymentReview')->where('review.paid',800)->where('review.overpayment',600)->where('review.month','2026-07')->where('history.data',fn($rows)=>!str_contains(json_encode($rows),'123,456')));
  $this->assertSame($before,$invoice->fresh()->getRawOriginal());$this->assertDatabaseHas('audit_logs',['facility_id'=>$this->facility->id,'action'=>'billing.payment_reviewed','auditable_id'=>$invoice->id]);
  $this->get('/billing/invoices/'.$invoice->id)->assertSessionHasErrors('billing');
  $invoice->facility_id=$other->id;$invoice->save();$this->get('/billing/workflow/invoices/'.$invoice->id.'/payment-review')->assertForbidden();
 }
 public function test_overpayment_in_a_completed_month_remains_actionable_instead_of_claiming_everything_is_done():void {
  $this->closeAll();$ids=$this->ids();$this->act('prepare',$ids)->assertRedirect()->assertSessionHasNoErrors();$export=BillingExport::sole();$this->act('send',$ids,['export_id'=>$export->id,'date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();$this->act('deliver',$ids,['date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  foreach($ids as $id){$row=collect($this->state()['rows'])->firstWhere('child_id',$id);$this->act('payment',[$id],['date'=>'2026-08-02','amount'=>(int)$row['guardian_total']])->assertRedirect()->assertSessionHasNoErrors();$this->act('grant',[$id],['date'=>'2026-08-02','amount'=>(int)$row['insurance']])->assertRedirect()->assertSessionHasNoErrors();}
  $this->act('proxy',$ids,['date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();$this->assertSame('この月の請求・入金は完了しました',$this->state()['primary']['label']);
  $this->fixture['invoices'][0]->update(['paid_amount'=>800]);$state=$this->state();$row=collect($state['rows'])->firstWhere('child_id',$ids[0]);$this->assertSame('attention',$row['filter_group']);$this->assertSame('入金記録を確認',$row['label']);$this->assertNotSame('この月の請求・入金は完了しました',$state['primary']['label']);
 }
 public function test_duplicate_names_use_kana_then_selected_certificate_suffix_only_when_needed():void {
  [$a,$b,$c]=$this->fixture['children'];$a->update(['name'=>'【架空】同名児童','name_kana'=>'アオゾラ']);$b->update(['name'=>'【架空】同名児童','name_kana'=>'ホシゾラ']);
  $rows=collect($this->state()['rows'])->keyBy('child_id');$this->assertSame('アオゾラ',$rows[$a->id]['disambiguation']);$this->assertSame('ホシゾラ',$rows[$b->id]['disambiguation']);$this->assertNull($rows[$c->id]['disambiguation']);
  $b->update(['name_kana'=>'アオゾラ']);$rows=collect($this->state()['rows'])->keyBy('child_id');
  $this->assertSame('受給者証 …0001',$rows[$a->id]['disambiguation']);$this->assertSame('受給者証 …0002',$rows[$b->id]['disambiguation']);$this->assertNotSame($rows[$a->id]['display_name'],$rows[$b->id]['display_name']);
  foreach($rows as $row){$this->assertArrayNotHasKey('certificate_suffix',$row);$this->assertArrayNotHasKey('certificate_suffix',$row['role']);}
 }
 public function test_stale_delivery_names_changed_source_and_its_last_update_without_rewriting_paid_documents():void {
  $this->closeAll();$ids=$this->ids();$this->act('prepare',$ids)->assertRedirect()->assertSessionHasNoErrors();$export=BillingExport::sole();$this->act('send',$ids,['export_id'=>$export->id,'date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  $this->act('deliver',$ids,['date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  $event=\App\Models\BillingWorkflowEvent::where('event_key','invoice:'.$ids[0])->sole();$this->assertArrayHasKey('source_checks',$event->payload);
  $detail=BillingDetail::where('child_id',$ids[0])->sole();$before=$detail->getRawOriginal();
  $this->travelTo(Carbon::parse('2026-08-03 09:00:00','Asia/Tokyo'));$this->fixture['children'][0]->recipientCertificates()->sole()->update(['copayment_cap_monthly'=>5000]);
  $state=app(BillingWorkflow::class)->overview($this->facility->id,'2026-07',false);$task=collect($state['steps'][4]['tasks'])->firstWhere('child_id',$ids[0]);
  $this->assertTrue($task['stale']);$this->assertStringContainsString('受給者証・上限管理先',$task['stale_reason']);$this->assertStringContainsString('8/3 09:00',$task['stale_reason']);$this->assertSame($before,$detail->fresh()->getRawOriginal());
 }
 public function test_unrecorded_task_has_no_undo_state_and_legacy_stale_task_has_honest_fallback_reason():void {
  $method=new \ReflectionMethod(BillingWorkflow::class,'task');$workflow=app(BillingWorkflow::class);
  $task=$method->invoke($workflow,collect(),'invoice:1','【架空】確認',['amount'=>100]);$this->assertFalse($task['done']);$this->assertFalse($task['stale']);$this->assertNull($task['stale_reason']);
  $event=new \App\Models\BillingWorkflowEvent(['source_hash'=>str_repeat('0',64),'payload'=>['done'=>true]]);
  $task=$method->invoke($workflow,collect(['invoice:1'=>$event]),'invoice:1','【架空】確認',['amount'=>100]);$this->assertTrue($task['stale']);$this->assertStringContainsString('前回確認後',$task['stale_reason']);$this->assertStringNotContainsString('最終更新',$task['stale_reason']);
  $event->payload=['done'=>false];$task=$method->invoke($workflow,collect(['invoice:1'=>$event]),'invoice:1','【架空】確認',['amount'=>100]);$this->assertFalse($task['done']);$this->assertFalse($task['stale']);
 }
 public function test_draft_correction_does_not_hide_actual_closing_and_legacy_recalculation_preserves_paid_history():void {
  $ids=$this->ids();$invoice=$this->fixture['invoices'][0];$invoice->update(['paid_amount'=>40,'paid_at'=>'2026-07-10','payment_status'=>'partial']);
  $detail=BillingDetail::where('child_id',$ids[1])->sole();$correction=\App\Models\ErrorClaim::create(['facility_id'=>$this->facility->id,'billing_detail_id'=>$detail->id,'original_year_month'=>'2026-07','child_id'=>$ids[1],'claim_type'=>'partial_correction','reason'=>'架空の既存訂正参照','status'=>'draft']);
  $this->assertEqualsCanonicalizing($ids,$this->state()['primary']['ids']);
  $this->act('close',$this->ids())->assertRedirect()->assertSessionHasNoErrors();
  $paid=$invoice->fresh()->getRawOriginal();$reference=$correction->fresh()->getRawOriginal();
  foreach(range(1,2) as $attempt)$this->post('/billing/calculate',['year_month'=>'2026-07'])->assertRedirect('/billing/'.$this->fixture['period']->id)->assertSessionHasNoErrors();
  $this->assertSame($paid,$invoice->fresh()->getRawOriginal());$this->assertSame($reference,$correction->fresh()->getRawOriginal());$this->assertSame([],DB::select('PRAGMA foreign_key_check'));
 }
 public function test_memo_does_not_reopen_anyone_and_a_time_change_reopens_only_its_child():void {
  $this->closeAll();$ids=$this->ids();UsageRecord::where('child_id',$ids[0])->first()->update(['memo'=>'架空の連絡メモだけを変更']);
  $this->assertSame(['prepare','prepare','prepare'],array_column($this->state()['rows'],'action'));
  UsageRecord::where('child_id',$ids[0])->first()->update(['check_out_time'=>'17:10']);$rows=collect($this->state()['rows'])->keyBy('child_id');
  $this->assertFalse($rows[$ids[0]]['actual']['done']);$this->assertStringContainsString('2026-07-01',$rows[$ids[0]]['reason']);$this->assertTrue($rows[$ids[1]]['actual']['done']);$this->assertTrue($rows[$ids[2]]['actual']['done']);
 }
 public function test_hold_excludes_only_one_child_from_all_three_csvs_and_late_release_does_not_unlock_submitted_children():void {
  $ids=$this->ids();$this->closeAll();$this->act('hold',[$ids[2]],['reason'=>'架空：結果票の到着待ち'])->assertRedirect()->assertSessionHasNoErrors();
  $raw=DB::table('billing_child_cases')->where('child_id',$ids[2])->value('hold_reason');$this->assertStringNotContainsString('結果票',$raw);
  $this->act('prepare',[$ids[0],$ids[1]])->assertRedirect()->assertSessionHasNoErrors();$export=BillingExport::sole();$this->assertSame([$ids[0],$ids[1]],$export->child_ids);
  $zip=new \ZipArchive();$this->assertTrue($zip->open(Storage::path($export->file_path))===true);
  foreach(['K11','K61'] as $prefix){$found=false;for($n=0;$n<$zip->numFiles;$n++){if(!str_starts_with($zip->getNameIndex($n),$prefix))continue;$bytes=mb_convert_encoding($zip->getFromIndex($n),'UTF-8','SJIS-win');$this->assertStringNotContainsString('0000000003',$bytes);$this->assertStringContainsString('0000000001',$bytes);$found=true;}$this->assertTrue($found);}$zip->close();
  $before=BillingDetail::where('child_id',$ids[0])->first()->getRawOriginal();
  $this->act('send',[$ids[0],$ids[1]],['export_id'=>$export->id,'date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  $locked=BillingDetail::where('child_id',$ids[0])->first()->getRawOriginal();
  $this->act('release',[$ids[2]])->assertRedirect()->assertSessionHasNoErrors();
  $this->act('calculate',[$ids[2]])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame($locked,BillingDetail::where('child_id',$ids[0])->first()->getRawOriginal());$this->assertTrue(BillingClaimScope::locked($this->facility->id,'2026-07',$ids[0]));$this->assertFalse(BillingClaimScope::locked($this->facility->id,'2026-07',$ids[2]));
  $this->act('prepare',[$ids[2]])->assertRedirect()->assertSessionHasNoErrors();$this->assertDatabaseCount('billing_exports',2);
  $this->assertSame([],DB::select('PRAGMA foreign_key_check'));
 }
 public function test_hold_requires_reason_and_cannot_hide_paid_or_finalized_claims():void {
  $ids=$this->ids();$this->act('hold',[$ids[0]])->assertStatus(422);
  $this->fixture['invoices'][0]->update(['paid_amount'=>40,'payment_status'=>'partial']);$this->act('hold',[$ids[0]],['reason'=>'架空'])->assertStatus(422);
  $this->assertDatabaseCount('billing_child_cases',0);
 }
 public function test_tokens_conflict_only_for_the_affected_child_and_bulk_failure_is_atomic():void {
  $ids=$this->ids();$state=$this->state();$tokens=collect($state['rows'])->mapWithKeys(fn($r)=>[$r['child_id']=>$r['token']])->all();
  $this->act('hold',[$ids[0]],['reason'=>'架空：一時保留'])->assertRedirect();
  $this->postJson('/billing/workflow/action',['month'=>'2026-07','action'=>'close','child_ids'=>[$ids[1]],'tokens'=>$tokens,'confirmed'=>true])->assertRedirect()->assertSessionHasNoErrors();
  $this->postJson('/billing/workflow/action',['month'=>'2026-07','action'=>'close','child_ids'=>[$ids[0],$ids[2]],'tokens'=>$tokens,'confirmed'=>true])->assertStatus(422);
  $this->assertNull(BillingChildCase::where('child_id',$ids[2])->first());
 }
 public function test_submit_requires_exact_batch_children_and_file_digest():void {
  $ids=$this->ids();$this->closeAll();$this->act('prepare',$ids)->assertRedirect()->assertSessionHasNoErrors();$export=BillingExport::sole();
  $this->act('send',[$ids[0]],['export_id'=>$export->id,'date'=>'2026-08-02'])->assertStatus(422);$this->assertFalse($export->fresh()->is_submitted);
  Storage::put($export->file_path,'tampered');$this->act('send',$ids,['export_id'=>$export->id,'date'=>'2026-08-02'])->assertStatus(422);$this->assertFalse($export->fresh()->is_submitted);
 }

 public function test_priority_tie_excludes_only_the_affected_child_and_month_from_results_and_submission():void {
  [$tied,$stable,$ordinary]=$this->fixture['children'];
  $partners=collect([1,2])->map(fn($i)=>ExternalFacility::create([
   'facility_id'=>$this->facility->id,'name'=>'架空連携先'.$i,'service_type'=>'after_school','facility_number'=>'910000000'.$i,
  ]));
  foreach ([$tied,$stable] as $child) {
   $certificate=$child->recipientCertificates()->sole();
   $certificate->update(['is_cap_management_target'=>true,'cap_managing_facility_id'=>$this->facility->id]);
   $certificate->externalFacilities()->attach($partners->pluck('id')->all());
  }
  $this->closeAll();
  $record=function(string $key,array $data=[]):void {
   $workflow=app(BillingWorkflow::class)->overview($this->facility->id,'2026-07',false);
   $task=collect($workflow['steps'])->flatMap(fn($step)=>$step['tasks'])->firstWhere('key',$key);
   $this->postJson('/billing/workflow/record',[
    'month'=>'2026-07','key'=>$key,'token'=>$task['token'],'revision'=>$workflow['revision'],'confirmed'=>true,'data'=>$data,
   ])->assertRedirect()->assertSessionHasNoErrors();
  };
  foreach ($partners as $i=>$partner) {
   $record('list:'.$tied->id.':'.$partner->id,['total_amount'=>60000,'copayment_amount'=>6000]);
   $record('list:'.$stable->id.':'.$partner->id,['total_amount'=>60000,'copayment_amount'=>$i===0?0:6000]);
  }
  foreach ($partners as $partner) {
   $record('result_sent:'.$stable->id.':'.$partner->id);
  }

  $reports=CopaymentCapManagement::where('year_month','2026-07')->get()->keyBy('child_id');
  $pending=$reports[$tied->id];
  $row=collect($this->state()['rows'])->firstWhere('child_id',$tied->id);
  $this->assertSame('要確認',$row['label']);
  $this->assertSame('attention',$row['filter_group']);
  $this->assertStringContainsString('支給決定市町村',$row['reason']);
  $this->assertSame('draft',$pending->status);
  $this->assertSame('confirmed',$reports[$stable->id]->status);
  $this->assertSame(4600,(int)$reports[$stable->id]->details->sum('adjusted_amount'));
  $this->getJson('/billing/cap-management/'.$pending->id.'/pdf')->assertUnprocessable();
  $this->get('/billing/cap-management/export?year_month=2026-07')->assertOk();
  $standalone=mb_convert_encoding(Storage::get('billing_csv/1234567890/K412607.CSV'),'UTF-8','SJIS-win');
  $this->assertStringNotContainsString('0000000001',$standalone);
  $this->assertStringContainsString('0000000002',$standalone);
  $this->get('/billing/cap-management/pdf-bundle?year_month=2026-07')->assertOk();
  $pdfZip=new \ZipArchive();
  $this->assertTrue($pdfZip->open(Storage::path('cap-management/cap_'.$this->facility->id.'_202607.zip')));
  $this->assertSame(1,$pdfZip->numFiles);
  $this->assertStringEndsWith('_'.$stable->id.'.pdf',$pdfZip->getNameIndex(0));
  $pdfZip->close();

  $this->act('prepare',[$tied->id,$stable->id])->assertUnprocessable();
  $this->act('prepare',[$stable->id,$ordinary->id])->assertRedirect()->assertSessionHasNoErrors();
  $export=BillingExport::sole();
  $this->assertSame([$stable->id,$ordinary->id],$export->child_ids);
  $this->act('send',$export->child_ids,['export_id'=>$export->id,'date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  // 上限額管理結果票: 作成（単独のダウンロード・ZIP）と、ZIPを送付した日の送付が残る。ダウンロードだけでは送付にしない
  $capEvents=fn()=>\App\Models\NhifCapResultEvent::where('copayment_cap_management_id',$reports[$stable->id]->id)->orderBy('id')->get();
  $this->assertSame(['generated','generated','sent'],$capEvents()->pluck('kind')->all());
  $this->assertSame([null,$export->id,$export->id],$capEvents()->pluck('billing_export_id')->all());
  $this->assertSame(['1','1'],$capEvents()->where('kind','generated')->map(fn($e)=>$e->payload['category'])->values()->all());
  $this->assertSame('2026-08-02',$capEvents()->last()->occurred_on->toDateString());
  // 児童の受付結果を記録すると、送付した結果票の受付として残り、審査中は同じ月の結果票を作らない
  $this->act('receipt',[$stable->id],['receipt_status'=>'accepted','date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame('accepted',$capEvents()->last()->kind);
  $this->getJson('/billing/cap-management/export?year_month=2026-07')->assertUnprocessable();
  $tiedBill=$this->fixture['period']->billingDetails()->where('child_id',$tied->id)->sole();
  $this->assertSame('draft',$tiedBill->status);
  $this->assertNull($tiedBill->cap_management_result_code);
  $this->assertFalse(BillingChildCase::where('child_id',$tied->id)->sole()->on_hold);

  $nextMonth=CopaymentCapManagement::create([
   'child_id'=>$tied->id,'managing_facility_id'=>$this->facility->id,'year_month'=>'2026-08','cap_amount'=>4600,
   'management_result'=>'2','status'=>'created',
  ]);
  $this->get('/billing/cap-management/'.$nextMonth->id.'/pdf')->assertOk();
 }
 public function test_unknown_facility_and_child_tokens_never_allow_cross_facility_actions():void {
  $other=Facility::create(['name'=>'架空別施設']);$child=Child::create(['facility_id'=>$other->id,'name'=>'架空別児童']);
  $this->postJson('/billing/workflow/action',['month'=>'2026-07','action'=>'hold','child_ids'=>[$child->id],'tokens'=>[$child->id=>str_repeat('a',64)],'confirmed'=>true,'data'=>['reason'=>'架空']])->assertStatus(422);
  $this->assertDatabaseCount('billing_child_cases',0);
 }
 public function test_closing_guidance_blocks_early_buttons_and_preserves_existing_paid_data():void {
  $this->travelTo(Carbon::parse('2026-07-31 23:59:59','Asia/Tokyo'));
  $invoice=$this->fixture['invoices'][0];$invoice->update(['paid_amount'=>100,'payment_status'=>'paid','paid_at'=>'2026-07-02']);
  $before=$invoice->fresh()->getRawOriginal();$audit=DB::table('audit_logs')->count();$state=$this->state();
  $this->assertFalse($state['close_available']);$this->assertTrue($state['primary']['disabled']);$this->assertSame('close',$state['primary']['action']);
  $this->assertSame($this->ids(),$state['primary']['ids']);$this->assertStringContainsString('2026年8月1日',$state['close_notice']);$this->assertNull($state['practice_close_hint']);
  $this->act('close',$this->ids())->assertUnprocessable();$this->assertDatabaseCount('billing_child_cases',0);
  $this->assertSame($before,$invoice->fresh()->getRawOriginal());$this->assertSame($audit,DB::table('audit_logs')->count());
 }
 public function test_practice_hint_and_button_availability_follow_the_existing_month_boundary():void {
  $this->facility->update(['name'=>\App\Services\Billing\BillingPractice::FACILITY]);
  $this->travelTo(Carbon::parse('2026-07-31 23:59:59','Asia/Tokyo'));
  $this->assertStringContainsString('終了済みの月',$this->state()['practice_close_hint']);
  $this->travelTo(Carbon::parse('2026-08-01 00:00:00','Asia/Tokyo'));$state=$this->state();
  $this->assertTrue($state['close_available']);$this->assertFalse($state['primary']['disabled']??false);$this->assertNull($state['close_notice']);$this->assertNull($state['practice_close_hint']);
  $this->act('close',$this->ids())->assertRedirect()->assertSessionHasNoErrors();$this->assertSame('calculate',$this->state()['primary']['action']);
 }
 public function test_close_is_available_next_day_without_a_month_end_overdue_warning():void {
  $this->travelTo(Carbon::parse('2026-07-31 18:00:00','Asia/Tokyo'));$this->act('close',$this->ids())->assertStatus(422);
  $this->travelTo(Carbon::parse('2026-08-01 00:01:00','Asia/Tokyo'));$this->act('close',$this->ids())->assertRedirect()->assertSessionHasNoErrors();$this->assertSame('2026-08-02',$this->state()['close_target']);
 }
 public function test_required_checks_apply_before_any_workflow_event_exists():void {
  $this->assertDatabaseCount('billing_workflow_events',0);$this->patchJson('/billing/'.$this->fixture['period']->id.'/confirm')->assertStatus(422);$this->assertSame('draft',$this->fixture['period']->fresh()->status);
 }
 public function test_guardian_and_nhif_cash_are_independent_and_delivery_is_batched_with_the_actual_date():void {
  $ids=$this->ids();$this->closeAll();$this->act('prepare',$ids)->assertRedirect()->assertSessionHasNoErrors();$export=BillingExport::sole();
  $this->act('send',$ids,['export_id'=>$export->id,'date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  $this->act('deliver',$ids,['date'=>'2026-08-01','reference'=>'架空：手渡し'])->assertRedirect()->assertSessionHasNoErrors();
  foreach($ids as $id){$event=\App\Models\BillingWorkflowEvent::where('event_key','invoice:'.$id)->latest('id')->firstOrFail();$this->assertSame('2026-08-01',$event->payload['date']);}
  $first=collect($this->state()['rows'])->firstWhere('child_id',$ids[0]);
  $this->act('grant',[$ids[0]],['amount'=>(int)$first['insurance'],'date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  $first=collect($this->state()['rows'])->firstWhere('child_id',$ids[0]);$this->assertTrue($first['proxy_ready']);
  $this->act('proxy',[$ids[0]],['date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  $this->act('payment',[$ids[0]],['amount'=>(int)$first['guardian_total'],'date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame('complete',collect($this->state()['rows'])->firstWhere('child_id',$ids[0])['state']);
  $second=collect($this->state()['rows'])->firstWhere('child_id',$ids[1]);$this->act('grant',[$ids[1]],['amount'=>(int)$second['insurance'],'date'=>'2026-08-02'])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame('complete',collect($this->state()['rows'])->firstWhere('child_id',$ids[0])['state']);
 }
 public function test_an_error_for_one_child_does_not_stop_calculation_for_the_others():void {
  $ids=$this->ids();$this->act('close',$ids)->assertRedirect();
  $this->fixture['children'][0]->supportPlans()->delete();
  $this->act('calculate',$ids)->assertRedirect()->assertSessionHasNoErrors();$rows=collect($this->state()['rows'])->keyBy('child_id');
  $this->assertSame('calculation_error',$rows[$ids[0]]['state']);$this->assertSame('prepare',$rows[$ids[1]]['action']);$this->assertSame('prepare',$this->state()['primary']['action']);
 }
 public function test_prepare_requires_explicit_hold_reason_and_current_tokens_for_omitted_problem_children():void {
  $ids=$this->ids();$this->closeAll();UsageRecord::where('child_id',$ids[2])->first()->update(['check_out_time'=>null]);
  $this->act('prepare',[$ids[0],$ids[1]])->assertStatus(422);$this->assertDatabaseCount('billing_exports',0);$this->assertSame('draft',$this->fixture['period']->fresh()->status);
  $third=collect($this->state()['rows'])->firstWhere('child_id',$ids[2]);
  $this->act('prepare',[$ids[0],$ids[1]],['reason'=>'架空：時刻の確認を翌月に行う','defer_tokens'=>[$ids[2]=>$third['token']]])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertTrue(BillingChildCase::where('child_id',$ids[2])->sole()->on_hold);$this->assertFalse(BillingClaimScope::locked($this->facility->id,'2026-07',$ids[2]));
 }
 public function test_old_batch_download_keeps_identical_bytes_after_a_late_child_is_added():void {
  $ids=$this->ids();$this->closeAll();$this->act('hold',[$ids[2]],['reason'=>'架空：後日追加'])->assertRedirect();$this->act('prepare',[$ids[0],$ids[1]])->assertRedirect()->assertSessionHasNoErrors();$first=BillingExport::sole();$digest=hash('sha256',Storage::get($first->file_path));
  $this->act('send',[$ids[0],$ids[1]],['export_id'=>$first->id,'date'=>'2026-08-02'])->assertRedirect();
  $this->act('release',[$ids[2]])->assertRedirect();$this->act('calculate',[$ids[2]])->assertRedirect();$this->act('prepare',[$ids[2]])->assertRedirect()->assertSessionHasNoErrors();
  $second=BillingExport::latest('id')->firstOrFail();$this->assertNotSame($first->file_path,$second->file_path);$this->assertSame($digest,hash('sha256',Storage::get($first->file_path)));
  $this->get('/billing/workflow/exports/'.$first->id)->assertOk()->assertDownload($first->file_name);
 }
 public function test_missing_entire_detail_is_not_hidden_by_output_selection():void {
  $id=$this->ids()[2];$detail=BillingDetail::where('child_id',$id)->firstOrFail();GuardianInvoice::where('billing_detail_id',$detail->id)->delete();$detail->delete();
  config(['billing_workflow.required'=>false]);
  try{app(\App\Services\Billing\NhifCsvExportService::class)->generateBillingCsv($this->fixture['period']);$this->fail('Omitted child was accepted.');}
  catch(\Illuminate\Validation\ValidationException $e){$this->assertInstanceOf(\App\Exceptions\BillingIssueException::class,$e);$this->assertSame('billing_detail_missing',$e->issueCode);$this->assertStringNotContainsString('billing_detail_missing',$e->getMessage());}
 }
 public function test_monthly_clock_repair_uses_the_original_board_token_and_never_offers_paid_or_ambiguous_rows():void {
  [$paid,$open,$both]=$this->ids();
  $this->fixture['invoices'][0]->update(['paid_amount'=>10,'payment_status'=>'partial']);
  UsageRecord::whereIn('child_id',[$paid,$open,$both])->update(['check_out_time'=>null]);
  UsageRecord::where('child_id',$both)->update(['check_in_time'=>null]);
  $record=UsageRecord::where('child_id',$open)->sole();
  $token=collect($this->state()['rows'])->firstWhere('child_id',$open)['token'];
  $month=route('billing.daily-records.index',['month'=>'2026-07']);
  $this->get($month)->assertOk()->assertInertia(fn($page)=>$page->has('grouped',3)
   ->has('timeRepairs',1)->where('timeRepairs.'.$record->id.'.field','check_out_time')
   ->where('timeRepairs.'.$record->id.'.token',$token));
  $url=route('billing.board.actual',$record);
  $data=['month'=>'2026-07','child_id'=>$open,'token'=>$token,'status'=>'attended','check_in_time'=>'15:05',
   'check_out_time'=>'17:15','shortening_reason'=>'none','billing_target'=>false,'pickup_done'=>false,
   'dropoff_done'=>false,'repair_time'=>'check_out_time','return_to_month'=>true];
  $record->update(['check_in_time'=>'14:15']);
  $this->patchJson($url,$data)->assertUnprocessable();
  $this->assertNull($record->fresh()->check_out_time);
  $data['token']=collect($this->state()['rows'])->firstWhere('child_id',$open)['token'];
  $this->patchJson($url,$data)->assertRedirect($month)->assertSessionHasNoErrors();
  $this->assertSame('14:15',$record->fresh()->check_in_time);
  $this->assertSame('17:15',$record->fresh()->check_out_time);
  $this->get($month)->assertInertia(fn($page)=>$page->has('timeRepairs',0));
 }

 public function test_single_time_repair_preserves_valid_seconds_and_ignores_unrelated_fields(): void
 {
  $child=$this->ids()[0];
  $record=UsageRecord::where('child_id',$child)->sole();
  $record->update(['check_in_time'=>'15:05:27','check_out_time'=>null]);
  $record->refresh();
  $unchanged=fn()=>collect($record->fresh()->getRawOriginal())->except(['check_out_time','updated_at'])->all();
  $before=$unchanged();
  $row=collect($this->state()['rows'])->firstWhere('child_id',$child);
  $payload=['month'=>'2026-07','child_id'=>$child,'token'=>$row['token'],'check_in_time'=>'15:05','check_out_time'=>'17:00','status'=>'absent','shortening_reason'=>'traffic','billing_target'=>false,'pickup_done'=>true,'dropoff_done'=>true,'school_day'=>false];
  $url=route('billing.board.actual',$record);
  $this->patchJson($url,$payload+['repair_time'=>'check_in_time'])->assertUnprocessable();
  $this->patchJson($url,$payload+['repair_time'=>'check_out_time'])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame('17:00',$record->fresh()->check_out_time);
  $this->assertSame($before,$unchanged());
  $this->patchJson($url,$payload+['repair_time'=>'check_out_time'])->assertUnprocessable();
 }

 public function test_inline_actual_change_is_scoped_and_preserves_other_children_and_existing_context():void {
  $ids=$this->ids();$this->closeAll();$record=UsageRecord::where('child_id',$ids[0])->firstOrFail();$record->update(['billing_context'=>['extension_requested'=>false,'actual_support_minutes'=>120]]);
  $row=collect($this->state()['rows'])->firstWhere('child_id',$ids[0]);$other=UsageRecord::where('child_id',$ids[1])->firstOrFail()->getRawOriginal();
  $payload=['month'=>'2026-07','child_id'=>$ids[0],'token'=>$row['token'],'check_in_time'=>'15:05','check_out_time'=>'17:10','status'=>'attended','shortening_reason'=>'none','billing_target'=>true,'pickup_done'=>true,'dropoff_done'=>true];
  $this->patchJson('/billing/workflow/actual/'.$record->id,$payload)->assertRedirect()->assertSessionHasNoErrors();$this->assertSame(120,$record->fresh()->billing_context['actual_support_minutes']);$this->assertSame($other,UsageRecord::where('child_id',$ids[1])->firstOrFail()->getRawOriginal());
  $this->patchJson('/billing/workflow/actual/'.$record->id,$payload)->assertStatus(422);
 }
 public function test_manager_default_is_tenant_scoped_and_used_next_month_without_an_event():void {
  $child=$this->fixture['children'][0];$cert=$child->recipientCertificates()->sole();$cert->update(['is_cap_management_target'=>true]);
  $manager=\App\Models\ExternalFacility::create(['facility_id'=>$this->facility->id,'name'=>'架空の管理先','facility_number'=>'9876543210','service_type'=>'after_school']);$cert->externalFacilities()->attach($manager->id);
  $row=collect($this->state()['rows'])->firstWhere('child_id',$child->id);$this->postJson('/billing/workflow/record',['month'=>'2026-07','key'=>'role:'.$child->id,'token'=>$row['role']['token'],'revision'=>$this->state()['revision'],'confirmed'=>true,'data'=>['role'=>'other','manager_id'=>$manager->id,'persist'=>true]])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertSame($manager->id,$cert->fresh()->cap_managing_external_facility_id);
  $this->deleteJson('/external-facilities/'.$manager->id)->assertStatus(422);$this->assertNotNull($manager->fresh());
  $record=UsageRecord::where('child_id',$child->id)->firstOrFail()->replicate();$record->date='2026-08-01';$record->save();
  $next=app(BillingWorkflow::class)->overview($this->facility->id,'2026-08',false);$role=collect($next['roles'])->firstWhere('child_id',$child->id);$this->assertSame('other',$role['role']);$this->assertSame($manager->id,$role['manager_id']);$this->assertFalse($role['configured_event']);
 }
 public function test_locked_child_cannot_be_edited_or_recalculated_via_selected_operations():void {
  $ids=$this->ids();$this->closeAll();$this->act('prepare',$ids)->assertRedirect()->assertSessionHasNoErrors();$before=BillingDetail::where('child_id',$ids[0])->firstOrFail()->getRawOriginal();
  $this->act('calculate',[$ids[0]])->assertStatus(422);$this->act('hold',[$ids[0]],['reason'=>'架空'])->assertStatus(422);$this->assertSame($before,BillingDetail::where('child_id',$ids[0])->firstOrFail()->getRawOriginal());
 }
 public function test_upgrade_carries_existing_approval_without_fabricating_delivery_and_is_idempotent():void {
  $period=$this->fixture['period'];$period->update(['status'=>'submitted','submitted_at'=>now()]);$period->billingDetails()->get()->each(fn($d)=>$d->update(['status'=>'submitted']));
  $invoices=DB::table('guardian_invoices')->orderBy('id')->get()->toJson();$details=DB::table('billing_details')->orderBy('id')->get()->toJson();
  app(BillingBoard::class)->upgradeLegacyEvidence($this->facility->id,'2026-07');
  $this->assertDatabaseCount('billing_child_cases',3);$this->assertSame($invoices,DB::table('guardian_invoices')->orderBy('id')->get()->toJson());$this->assertSame($details,DB::table('billing_details')->orderBy('id')->get()->toJson());$this->assertDatabaseCount('billing_workflow_events',0);
  $audit=DB::table('audit_logs')->count();app(BillingBoard::class)->upgradeLegacyEvidence($this->facility->id,'2026-07');$this->assertSame($audit,DB::table('audit_logs')->count());
  foreach(BillingChildCase::all() as $case){$this->assertNotNull($case->finalized_at);$this->assertNotNull($case->submitted_at);$this->assertNull($case->grant_date);}
 }
 public function test_explicit_compatibility_mode_does_not_change_when_an_event_is_first_recorded():void {
  config(['billing_workflow.required'=>false]);$this->act('hold',[$this->ids()[0]],['reason'=>'架空'])->assertRedirect();
  $this->assertFalse($this->state()['required']);$this->assertDatabaseCount('billing_workflow_events',0);
  $state=app(BillingWorkflow::class)->overview($this->facility->id,'2026-07',false);$task=$state['steps'][0]['tasks'][0];
  $this->postJson('/billing/workflow/record',['month'=>'2026-07','key'=>'actual','token'=>$task['token'],'revision'=>$state['revision'],'confirmed'=>true])->assertRedirect();
  $this->assertFalse($this->state()['required']);
 }
 public function test_scoped_nested_eager_and_missing_loads_keep_the_exact_children():void {
  $ids=$this->ids();$period=BillingClaimScope::select($this->fixture['period'],[$ids[1]]);
  $period->load('billingDetails.child.guardians','billingDetails.recipientCertificate');$this->assertSame([$ids[1]],$period->billingDetails->pluck('child_id')->all());
  $period->unsetRelation('billingDetails')->loadMissing('billingDetails.child.guardians');$this->assertSame([$ids[1]],$period->billingDetails->pluck('child_id')->all());
  $period->load(['billingDetails'=>fn($q)=>$q->where('service_type','houday')]);$this->assertSame([$ids[1]],$period->billingDetails->pluck('child_id')->all());
 }
 public function test_single_child_payment_list_does_not_include_other_children_or_held_children_in_the_all_child_list():void {
  $ids=$this->ids();$this->closeAll();$this->act('hold',[$ids[2]],['reason'=>'架空：確認待ち'])->assertRedirect();
  $captured=null;\Illuminate\Support\Facades\View::composer('billing.beneficiary-payment-list-pdf',function($v)use(&$captured){$captured=$v->getData()['rows'];});
  $this->get('/billing/cap-management/payment-list?year_month=2026-07&child_id='.$ids[1])->assertOk();$this->assertCount(1,$captured);$this->assertSame($this->fixture['children'][1]->name,$captured->first()['child_name']);
  $this->get('/billing/cap-management/payment-list?year_month=2026-07')->assertOk();$this->assertCount(2,$captured);
 }
 public function test_returned_child_is_an_actionable_reclaim_row_without_reopening_the_original_financial_data():void {
  $ids=$this->ids();$detail=BillingDetail::where('child_id',$ids[1])->firstOrFail();$before=$detail->getRawOriginal();
  \App\Models\ClaimReturn::create(['facility_id'=>$this->facility->id,'child_id'=>$ids[1],'billing_detail_id'=>$detail->id,'year_month'=>'2026-07','status'=>'returned','original_amount'=>900,'return_reason'=>'架空：証番号の確認']);
  $row=collect($this->state()['rows'])->firstWhere('child_id',$ids[1]);$this->assertSame('resubmission',$row['state']);$this->assertSame('correction',$row['action']);$this->assertStringContainsString('証番号',$row['reason']);$this->assertSame($before,$detail->fresh()->getRawOriginal());
 }
 public function test_partial_daily_save_preserves_locked_children_and_rejects_locked_changes_atomically():void {
  $ids=$this->ids();$this->closeAll();$this->act('hold',[$ids[2]],['reason'=>'架空：確認待ち'])->assertRedirect();$this->act('prepare',[$ids[0],$ids[1]])->assertRedirect()->assertSessionHasNoErrors();
  $before=UsageRecord::where('child_id',$ids[0])->firstOrFail()->getRawOriginal();
  $records=UsageRecord::where('facility_id',$this->facility->id)->whereDate('date','2026-07-01')->orderBy('child_id')->get()->map(fn($r)=>$r->only(['child_id','status','check_in_time','check_out_time','pickup_done','dropoff_done','billing_target','memo','absent_reason','billing_context']))->all();$records[2]['check_out_time']='17:10';
  $this->postJson('/usage-records/bulk-store',['revision'=>\App\Services\DailyAttendanceRoster::currentRevision($this->facility->id,'2026-07-01')] + ['date'=>'2026-07-01','records'=>$records])->assertOk();$this->assertSame($before,UsageRecord::where('child_id',$ids[0])->firstOrFail()->getRawOriginal());
  $after=UsageRecord::where('child_id',$ids[2])->firstOrFail()->getRawOriginal();$records[0]['check_out_time']='17:20';$records[2]['check_out_time']='17:25';
  $this->postJson('/usage-records/bulk-store',['revision'=>\App\Services\DailyAttendanceRoster::currentRevision($this->facility->id,'2026-07-01')] + ['date'=>'2026-07-01','records'=>$records])->assertStatus(423);$this->assertSame($after,UsageRecord::where('child_id',$ids[2])->firstOrFail()->getRawOriginal());
 }
 public function test_unfinalized_child_can_correct_its_calendar_in_a_partially_finalized_month():void {
  $ids=$this->ids();$this->closeAll();$this->act('hold',[$ids[2]],['reason'=>'架空：確認待ち'])->assertRedirect();$this->act('prepare',[$ids[0],$ids[1]])->assertRedirect()->assertSessionHasNoErrors();
  $this->get('/school-calendar?month=2026-07')->assertInertia(fn(\Inertia\Testing\AssertableInertia $page) => $page
      ->where('locked', true)->where('hasEditableChildren', true));
  $other=UsageRecord::where('child_id',$ids[0])->firstOrFail()->getRawOriginal();$record=UsageRecord::where('child_id',$ids[2])->firstOrFail();$row=collect($this->state()['rows'])->firstWhere('child_id',$ids[2]);
  $this->patchJson('/billing/workflow/actual/'.$record->id,['month'=>'2026-07','child_id'=>$ids[2],'token'=>$row['token'],'status'=>'attended','check_in_time'=>'15:05','check_out_time'=>'17:05','pickup_done'=>true,'dropoff_done'=>true,'billing_target'=>true,'shortening_reason'=>'none','school_day'=>false])->assertRedirect()->assertSessionHasNoErrors();
  $this->assertFalse(\App\Services\SchoolDayCalendar::value($this->facility->id,$ids[2],'2026-07-01'));$this->assertSame($other,UsageRecord::where('child_id',$ids[0])->firstOrFail()->getRawOriginal());
 }
 public function test_catalog_errors_are_encrypted_and_board_projects_safe_concrete_guidance():void {
  $child=$this->fixture['children'][0];$id=$child->id;
  $child->supportPlans()->get()->each(fn($plan)=>$plan->update(['planned_start_time'=>null,'planned_end_time'=>null,'planned_duration_minutes'=>0]));
  $invoice=$this->fixture['invoices'][0];$before=$invoice->fresh()->getRawOriginal();
  $this->act('close',[$id])->assertRedirect()->assertSessionHasNoErrors();
  $this->act('calculate',[$id])->assertRedirect()->assertSessionHasNoErrors();
  $case=BillingChildCase::where('facility_id',$this->facility->id)->where('child_id',$id)->where('year_month','2026-07')->sole();
  $this->assertSame('planned_support_missing',json_decode($case->last_error,true)['code']);
  $this->assertStringNotContainsString('planned_support_missing',$case->getRawOriginal('last_error'));
  $row=collect($this->state()['rows'])->firstWhere('child_id',$id);$this->assertSame('calculation_error',$row['state']);
  $this->assertSame('planned_support_missing',$row['issue']['code']);$this->assertStringContainsString('2026-07-01',$row['reason']);
  $this->assertStringNotContainsString('planned_support_missing',$row['reason']);$this->assertStringNotContainsString('児童ID',$row['reason']);
  $this->assertSame($before,$invoice->fresh()->getRawOriginal());
 }
 public function test_export_catalog_keeps_existing_warning_levels_and_removes_repeated_child_name():void {
  $period=$this->fixture['period'];$child=$this->fixture['children'][0];
  $this->facility->update(['facility_code'=>'12','area_category_code'=>null]);
  $child->recipientCertificates()->firstOrFail()->update(['monthly_limit'=>1,'municipality_code'=>'12']);
  $period->billingDetails()->where('child_id',$child->id)->sole()->update(['total_days'=>2]);
  $warnings=app(\App\Services\Billing\BillingExportBundleService::class)->validate($period->fresh());
  foreach(['facility_code_invalid'=>'error','area_category_missing'=>'error','quantity_exceeded'=>'error','municipality_code_invalid'=>'warning'] as $code=>$level){
   $warning=collect($warnings)->firstWhere('code',$code);$this->assertNotNull($warning,$code);$this->assertSame($level,$warning['level']);
   $this->assertSame($level==='error'?'submission':'warning',$warning['issue']['blocks']);$this->assertStringNotContainsString($child->name,$warning['message']);
  }
 }

 public function test_guided_registration_only_fills_the_selected_gap_and_rejects_replays():void {
  [$child,$other]=$this->fixture['children'];
  $date='2026-07-02';
  $sibling=UsageRecord::create(['facility_id'=>$this->facility->id,'child_id'=>$other->id,'date'=>$date,'status'=>'cancel','memo'=>'既存の原簿']);
  $original=$sibling->refresh()->getRawOriginal();
  DB::table('daily_transport_assignments')->insert([
   'facility_id'=>$this->facility->id,'child_id'=>$child->id,'staff_id'=>auth()->user()->staff->id,
   'service_date'=>$date,'direction'=>'pickup','scheduled_time'=>'14:30','location'=>'学校','created_at'=>now(),'updated_at'=>now()]);
  $row=collect($this->state()['rows'])->firstWhere('child_id',$child->id);
  $input=['month'=>'2026-07','date'=>$date,'child_id'=>$child->id,'status'=>'cancel','confirmed'=>true,'token'=>$row['token']];
  $url=route('billing.board.actual.register');
  foreach([['date'=>'2026-07-03'],['child_id'=>$other->id],['status'=>'attended'],['confirmed'=>false]] as $invalid){
   $this->postJson($url,$invalid+$input)->assertUnprocessable();
  }
  $this->assertSame(1,UsageRecord::whereDate('date',$date)->count());
  $this->postJson($url,$input)->assertRedirect();
  $this->postJson($url,['status'=>'absent']+$input)->assertUnprocessable();
  $record=UsageRecord::whereDate('date',$date)->where('child_id',$child->id)->sole();
  $this->assertSame('cancel',$record->status);
  $this->assertFalse($record->pickup_done);
  $this->assertSame($original,$sibling->refresh()->getRawOriginal());
  $this->assertDatabaseHas('audit_logs',['auditable_type'=>UsageRecord::class,'auditable_id'=>$record->id,'action'=>'created']);
 }

 public function test_guided_review_separates_month_boundary_from_missing_data_and_guardian_evidence():void {
  $id=$this->ids()[0];
  $record=UsageRecord::where('child_id',$id)->sole();
  $original=$record->getRawOriginal();
  $get=fn()=>collect($this->state()['rows'])->firstWhere('child_id',$id);
  $this->travelTo(Carbon::parse('2026-07-31 23:59:59','Asia/Tokyo'));
  $row=$get();
  $this->assertSame('date',$row['kind']);
  $this->assertContains('opening',array_column($row['work'],'key'));
  $this->assertContains('guardian:2026-07-01',array_column($row['work'],'key'));
  $this->assertSame('detail',$row['diagnostics'][0]['fixes'][0]['action']);
  $this->assertStringNotContainsString('未入力',$row['diagnostics'][0]['why']);
  $this->travelTo(Carbon::parse('2026-08-01 00:00:00','Asia/Tokyo'));
  $this->assertSame('ready',$get()['kind']);
  $this->assertNotContains('opening',array_column($get()['work'],'key'));
  $this->assertSame($original,$record->fresh()->getRawOriginal());
  $this->assertFalse($get()['actual']['done']);
 }

 public function test_guided_review_reports_each_field_and_all_changed_days_before_reclosing():void {
  $id=$this->ids()[0];
  $first=UsageRecord::where('child_id',$id)->sole();
  $second=$first->replicate();
  $second->date='2026-07-02';$second->save();
  $this->act('close',[$id])->assertSessionHasNoErrors();
  $first->update(['check_in_time'=>null,'check_out_time'=>null]);
  $second->update(['check_out_time'=>'14:00']);
  $row=collect($this->state()['rows'])->firstWhere('child_id',$id);
  $this->assertTrue($row['actual']['changed']);
  $this->assertCount(3,array_filter($row['work'],fn($w)=>isset($w['field'])));
  $this->assertContains('changed',array_column($row['work'],'key'));
  $this->assertStringContainsString('2026-07-01 来所',implode(' ',$row['differences']));
  $this->assertStringContainsString('2026-07-02 退所',implode(' ',$row['differences']));
  $this->assertSame('fix',$row['kind']);
  $this->assertSame('review',$row['action']);
 }

 public function test_guided_review_distinguishes_format_deleted_visits_school_and_transport_changes():void {
  $id=$this->ids()[0];
  $first=UsageRecord::where('child_id',$id)->sole();
  $second=$first->replicate();
  $second->date='2026-07-02';$second->save();
  $this->act('close',[$id])->assertSessionHasNoErrors();
  $second->delete();
  $first->update(['check_in_time'=>'25:15']);
  DB::table('child_school_days')->where('child_id',$id)->update(['is_school_day'=>false]);
  DB::table('daily_transport_assignments')->insert([
   'facility_id'=>$this->facility->id,'child_id'=>$id,'staff_id'=>auth()->user()->staff->id,
   'service_date'=>'2026-07-03','direction'=>'pickup','scheduled_time'=>'14:30','location'=>'学校','created_at'=>now(),'updated_at'=>now()]);
  $row=collect($this->state()['rows'])->firstWhere('child_id',$id);
  $this->assertContains('2026-07-01 来所時刻の形式が不正',array_column($row['work'],'title'));
  $this->assertContains('2026-07-02 実績の削除',$row['differences']);
  $this->assertContains('2026-07-03 送迎予定の追加',$row['differences']);
  $this->assertContains('2026-07-01 学校日 あり → なし',$row['differences']);
  $this->assertContains('missing:2026-07-03',array_column($row['work'],'key'));
 }

 public function test_guided_review_keeps_concurrent_returns_and_claim_separate_and_scoped():void {
  [$id,$other]=$this->ids();
  $detail=BillingDetail::where('child_id',$id)->sole();
  $base=['facility_id'=>$this->facility->id,'child_id'=>$id,'billing_detail_id'=>$detail->id];
  $return=\App\Models\ClaimReturn::create($base+['year_month'=>'2026-07','status'=>'resubmitted','original_amount'=>900,'return_reason'=>'再提出後']);
  $open=\App\Models\ClaimReturn::create($base+['year_month'=>'2026-07','status'=>'returned','original_amount'=>900,'return_reason'=>'別の返戻']);
  $claim=\App\Models\ErrorClaim::create($base+['original_year_month'=>'2026-07','claim_type'=>'partial_correction','reason'=>'申立','status'=>'draft']);
  $row=collect($this->state()['rows'])->firstWhere('child_id',$id);
  $items=collect($row['work'])->keyBy('key');
  $this->assertSame('actual',$row['progress']);
  $plan=app(\App\Services\Billing\BillingAgenda::class)->project($this->state(),$this->facility->id,null,true);
  $flow=collect($plan['flow'])->keyBy('key');
  $this->assertSame(['actual'],$flow->where('current',true)->keys()->all());
  foreach(['actual','calculation','submission','acceptance'] as $key){
   $this->assertNotContains($id,$flow[$key]['completed_ids']);
   $this->assertSame(0,$flow[$key]['done']);
  }
  $this->assertGreaterThan(0,$flow['acceptance']['alerts']);
  $this->assertSame('external',$items['return:'.$return->id]['kind']);
  $this->assertSame('fix',$items['return:'.$open->id]['kind']);
  $this->assertSame('check',$items['claim:'.$claim->id]['kind']);
  $this->get($items['return:'.$open->id]['href'])->assertOk()->assertInertia(fn($p)=>$p->has('returns.data',1)->where('returns.data.0.id',$open->id));
  $this->get($items['claim:'.$claim->id]['href'])->assertOk()->assertInertia(fn($p)=>$p->has('claims.data',1)->where('claims.data.0.id',$claim->id));
  $this->get('/billing/returns?month=2026-07&child_id='.$other.'&case_id='.$return->id)->assertInertia(fn($p)=>$p->has('returns.data',0));
  $this->get('/billing/returns?overview=1&month=2026-07&child_id='.$other.'&case_id='.$return->id)
   ->assertInertia(fn($p)=>$p->has('returns.data',0)->where('targetCase',null));
  $this->get('/billing/returns?overview=1&month=2026-07&child_id='.$id.'&case_id='.$return->id)
   ->assertInertia(fn($p)=>$p->where('targetCase',$return->id)
     ->where('returns.data',fn($rows)=>collect($rows)->pluck('id')->contains($open->id)));
 }

 public function test_guided_review_preserves_all_export_reasons_and_never_sends_grant_to_parent_history():void {
  $this->closeAll();
  $id=$this->ids()[0];
  $ctx=['child_id'=>$id,'month'=>'2026-07','invoice_id'=>$this->fixture['invoices'][0]->id];
  $warnings=[];
  foreach(['municipality_code_invalid'=>'warning','certificate_number_missing'=>'error','quantity_exceeded'=>'error'] as $code=>$level){
   $warnings[]=\App\Services\Billing\IssueCatalog::warning($code,['days'=>2,'limit'=>1],$level,$ctx);
  }
  $this->mock(\App\Services\Billing\BillingExportBundleService::class,fn($mock)=>$mock->shouldReceive('validate')->once()->andReturn($warnings));
  $row=collect($this->state()['rows'])->firstWhere('child_id',$id);
  $this->assertSame('output_error',$row['state']);
  $this->assertSame('certificate_number_missing',$row['issue']['code']);
  $this->assertSame(['submission','submission','warning'],array_column($row['diagnostics'],'blocks'));
  $this->assertContains('hold',array_column($row['diagnostics'][1]['fixes'],'action'));
  $this->assertEqualsCanonicalizing(array_column($warnings,'code'),array_column($row['diagnostics'],'code'));
  foreach(['grant_amount_mismatch','grant_difference_reason','state_grant_wait'] as $code){
   $issue=\App\Services\Billing\IssueCatalog::describe($code,[],$ctx);
   $this->assertSame('detail',$issue['fixes'][0]['action']);
   $this->assertStringContainsString('国保連',$issue['fixes'][0]['label']);
  }
 }

 private function worklist():array {
  $page=null;
  $this->get('/billing/workflow?month=2026-07')->assertOk()->assertInertia(function($p)use(&$page){$page=$p->toArray()['props'];});
  return $page['board']['worklist']['stages'];
 }

 public function test_worklist_offers_confirmation_for_all_ready_children_without_visiting_each_preflight(): void
 {
  $this->closeAll();
  $submission=$this->worklist()['submission'];
  // 3名とも止める問題がなく、児童ごとに総合チェックを開かなくても確定が次の操作になる
  $this->assertSame('action',$submission['next']['kind']);
  $this->assertSame('prepare',$submission['next']['action']['task']['key']);
  $this->assertEqualsCanonicalizing($this->ids(),$submission['next']['action']['task']['ids']);
  $this->assertSame([],array_values(array_filter($submission['blocking'],fn($i)=>$i['scope']==='child')));
  // 3名に同じ原因（保護者の実績確認が未記録・各1日）があれば1件にまとめ、提出は止めない
  $guardian=array_values(array_filter($submission['advisory'],fn($i)=>$i['title']==='保護者の実績確認が未記録'));
  if(!$guardian)$guardian=array_values(array_filter($this->worklist()['actual']['advisory'],fn($i)=>$i['title']==='保護者の実績確認が未記録'));
  $this->assertCount(1,$guardian);
  $this->assertCount(3,$guardian[0]['children']);
  $this->assertSame([1,1,1],array_column($guardian[0]['children'],'count'));
  $this->assertFalse($guardian[0]['blocks']);
  $this->assertStringContainsString('guardian=pending',$guardian[0]['action']['href']);
  // 未確認は児童ごとに 保護者確認1・送迎の請求未連結2・児童に紐づく減算1 = 4件 × 3名。
  // 事業所・月の減算と予約照合（共通項目）は児童ごとに数えない
  $this->assertSame(12+13+1,$submission['next']['unverified']);
  $common=array_values(array_filter($submission['advisory'],fn($i)=>in_array($i['scope'],['office','external'],true)));
  $this->assertSame(['office','external'],array_column($common,'scope'));
 }

 public function test_worklist_blocks_only_the_disputed_child_once_and_confirms_the_others(): void
 {
  [$first,$second,$third]=$this->ids();
  $this->closeAll();
  $this->recordGuardian($first,'disputed')->assertRedirect()->assertSessionHasNoErrors();
  $stages=$this->worklist();
  $blocking=collect($stages)->flatMap(fn($s)=>$s['blocking'])->filter(fn($i)=>collect($i['children'])->pluck('id')->contains($first))->values();
  $this->assertCount(1,$blocking->unique('group'));
  $this->assertTrue($blocking[0]['blocks']);
  $this->assertSame([$first],collect($blocking[0]['children'])->pluck('id')->all());
  $prepare=collect(app(\App\Services\Billing\BillingAgenda::class)->project(\App\Services\Billing\BillingFocus::board($this->state(),$this->facility->id),$this->facility->id,null,true)['agenda']['pending'])->firstWhere('key','prepare');
  $this->assertEqualsCanonicalizing([$second,$third],$prepare['ids']);
  $this->act('prepare',[$first])->assertUnprocessable();
 }

 public function test_acknowledging_unverified_items_on_preparation_is_audited_and_only_allowed_for_preparation(): void
 {
  $this->closeAll();
  $this->act('hold',[$this->ids()[0]],['acknowledged'=>3,'reason'=>'架空'])->assertUnprocessable()->assertJsonValidationErrors('data.acknowledged');
  $rows=collect($this->state()['rows'])->keyBy('child_id');
  $this->postJson('/billing/workflow/action',['month'=>'2026-07','action'=>'prepare','child_ids'=>$this->ids(),
   'tokens'=>$rows->pluck('token','child_id')->all(),'confirmed'=>true])->assertUnprocessable()->assertJsonValidationErrors('data.acknowledged');
  $summary=\App\Services\Billing\BillingAcknowledgement::summary(
    app(\App\Services\Billing\BillingPreflight::class)->assess($this->facility,'2026-07',$this->ids()));
  $this->act('prepare',$this->ids(),['acknowledged'=>1]+$summary)->assertUnprocessable()->assertJsonValidationErrors('data.acknowledged');
  $summary['ack_basis'][$this->ids()[0]]=str_repeat('0',64);
  $this->act('prepare',$this->ids(),$summary)->assertUnprocessable()->assertJsonValidationErrors('data.acknowledged');
  $this->assertFalse(\App\Models\AuditLog::where('action','billing.prepare.unverified_acknowledged')->exists());
  $this->assertFalse(\App\Models\BillingPreflightRecord::where('kind','finalize')->exists());
  $this->act('prepare',$this->ids(),['acknowledged'=>12])->assertUnprocessable()->assertJsonValidationErrors('data.acknowledged');
  $this->assertDatabaseCount('billing_exports',0);
  $this->act('prepare',$this->ids())->assertRedirect()->assertSessionHasNoErrors();
  $log=\App\Models\AuditLog::where('action','billing.prepare.unverified_acknowledged')->sole();
  $this->assertSame($this->facility->id,$log->facility_id);
  $this->assertSame('2026-07',$log->new_values['year_month']);
  $this->assertSame($this->ids(),$log->new_values['child_ids']);
  $this->assertSame(12+13+1,$log->new_values['unverified']);
  $this->assertEqualsCanonicalizing($this->ids(),array_keys($log->new_values['ack_basis']));
 }
}
