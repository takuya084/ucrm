<?php
namespace Tests\Feature\Billing;
use App\Models\{AuditLog,BillingChildCase,BillingExport,Child,Facility,GuardianInvoice,GuardianInvoiceCorrectionEvent,MonthlyShift,ShiftEntry,Staff,UsageRecord,User};
use App\Services\Billing\{BillingBoard,BillingClaimScope,BillingGuide,GuardianInvoiceCorrection};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Storage};
use Tests\TestCase;

class BillingBoardRemediesTest extends TestCase {
 use RefreshDatabase;
 private Facility $facility;private array $fixture;private User $actor;
 protected function setUp():void {
  parent::setUp();$this->travelTo(Carbon::parse('2026-08-02 12:00:00','Asia/Tokyo'));
  $this->facility=Facility::create(['name'=>'【架空】修正確認施設','facility_code'=>'1234567890','area_category_code'=>'01','capacity_per_day'=>10,'area_unit_price'=>10,'billing_type'=>'free','is_active'=>true]);
  $this->actor=User::factory()->create(['email'=>'remedies-admin@example.test']);Staff::create(['facility_id'=>$this->facility->id,'user_id'=>$this->actor->id,'name'=>'【架空】判断担当','role'=>'admin','is_active'=>true]);$this->actingAs($this->actor);
  require_once base_path('tests/Fixtures/guardian-print.php');$this->fixture=guardianPrintFixture($this->facility,2);
  $this->fixture['period']->update(['status'=>'draft']);$this->fixture['period']->billingDetails()->get()->each(fn($d)=>$d->update(['status'=>'draft']));
  foreach($this->fixture['invoices'] as $invoice)$invoice->update(['paid_amount'=>0,'paid_at'=>null,'payment_status'=>'unpaid']);
  foreach($this->fixture['children'] as $child)$child->update(['name'=>'【架空】'.$child->name]);
  $shift=MonthlyShift::create(['facility_id'=>$this->facility->id,'year'=>2026,'month'=>7]);
  foreach(['leader','staff'] as $role){$staff=Staff::create(['facility_id'=>$this->facility->id,'user_id'=>User::factory()->create(['email'=>'remedies-'.$role.'@example.test'])->id,'name'=>'【架空】配置職員','role'=>$role,'is_active'=>true]);ShiftEntry::create(['monthly_shift_id'=>$shift->id,'staff_id'=>$staff->id,'date'=>'2026-07-01','work_type'=>'日勤']);}
  config(['billing_workflow.required'=>true]);Storage::fake('local');
 }
 protected function tearDown():void {$this->travelBack();parent::tearDown();}
 private function state():array {return app(BillingBoard::class)->state($this->facility->id,'2026-07');}
 private function id(int $index=0):int {return $this->fixture['children'][$index]->id;}
 private function row(int $index=0):array {return collect($this->state()['rows'])->firstWhere('child_id',$this->id($index));}
 private function act(string $action,?array $ids=null,array $data=[]){$ids??=[$this->id(),$this->id(1)];$rows=collect($this->state()['rows'])->keyBy('child_id');
  if ($action==='prepare' && !isset($data['acknowledged'])) {
    $data+=\App\Services\Billing\BillingAcknowledgement::summary(
     app(\App\Services\Billing\BillingPreflight::class)->assess($this->facility,'2026-07',$ids));
   }
   return $this->postJson(route('billing.board.action'),['month'=>'2026-07','action'=>$action,'child_ids'=>$ids,'tokens'=>collect($ids)->mapWithKeys(fn($id)=>[$id=>$rows[$id]['token']])->all(),'confirmed'=>true,'data'=>$data]);}
 private function calculate():void {$this->act('close')->assertRedirect();$this->act('calculate')->assertRedirect();}
 private function insufficient():array {ShiftEntry::whereHas('staff',fn($q)=>$q->where('facility_id',$this->facility->id)->where('role','staff'))->delete();return collect($this->state()['office_notices'])->firstWhere('code','staffing_insufficient');}
 private function notice(array $notice,string $decision='checked',string $reason='【架空】実際の勤務と算定の取扱いを確認',bool $undo=false){return $this->postJson(route('billing.board.notice'),['month'=>'2026-07','key'=>$notice['key'],'token'=>$notice['token'],'event_revision'=>$notice['event_revision'],'decision'=>$decision,'reason'=>$reason,'undo'=>$undo,'confirmed'=>true]);}
 private function ledger():array {return app(GuardianInvoiceCorrection::class)->state($this->facility->id,$this->fixture['invoices'][0]->fresh());}
 private function correction(string $kind,array $extra=[]){$invoice=$this->fixture['invoices'][0]->fresh();$state=$this->ledger();$proposal=app(GuardianInvoiceCorrection::class)->proposal($this->facility->id,$invoice);return $this->postJson(route('billing.board.invoice-correction.record',$invoice),array_replace(['kind'=>$kind,'token'=>$state['token'],'proposal_id'=>$state['proposal_id'],'row_token'=>$proposal['row_token'],'after'=>$proposal['after'],'date'=>'2026-08-01','confirmed'=>true],$extra));}
 private function paidChange(int $rate=20):array {
  $this->calculate();$invoice=$this->fixture['invoices'][0];$invoice->update(['paid_amount'=>100,'paid_at'=>'2026-07-02','payment_status'=>'paid']);$before=$invoice->fresh()->getRawOriginal();
  $this->fixture['children'][0]->recipientCertificates()->firstOrFail()->update(['copayment_rate'=>$rate]);$this->act('calculate',[$this->id()])->assertRedirect();return $before;
 }
 public function test_office_blockers_are_distinct_from_staffing_decisions_and_label_ready_rows():void {
  $this->calculate();$this->facility->update(['facility_code'=>'12','area_category_code'=>null]);$notice=$this->insufficient();$state=$this->state();
  $this->assertTrue($notice['blocks_submission']);$this->assertSame('navigate',$state['primary']['action']);$this->assertSame(route('facility.edit'),$state['primary']['href']);
  $this->assertSame('提出可（事業所設定の不備で待ち）',$this->row()['label']);
  $this->assertNotContains('staffing_insufficient',array_column($state['office_issues'],'code'));$this->assertContains('facility_code_invalid',array_column($state['office_issues'],'code'));
 }
 public function test_notice_requires_reason_keeps_money_and_records_actor_and_audit():void {
  $this->calculate();$notice=$this->insufficient();$before=$this->fixture['period']->billingDetails()->get()->map->getRawOriginal()->all();
  $this->notice($notice,'checked',' ')->assertUnprocessable();$this->assertDatabaseCount('billing_workflow_events',0);
  $this->notice($notice)->assertRedirect();$current=collect($this->state()['office_notices'])->firstWhere('key',$notice['key']);
  $this->assertTrue($current['review']['done']);$this->assertFalse($current['blocks_submission']);$this->assertSame('【架空】判断担当',$current['review']['actor']);$this->assertNotEmpty($current['review']['recorded_at']);
  $this->assertSame($before,$this->fixture['period']->billingDetails()->get()->map->getRawOriginal()->all());
  $event=\App\Models\BillingWorkflowEvent::where('event_key',$notice['key'])->sole();$this->assertStringNotContainsString('実際の勤務',DB::table('billing_workflow_events')->where('id',$event->id)->value('payload'));
  $this->assertDatabaseHas('audit_logs',['action'=>'billing.notice_reviewed','facility_id'=>$this->facility->id]);
 }
 public function test_awaiting_answer_stays_blocked_and_source_changes_invalidate_a_confirmation():void {
  $this->calculate();$notice=$this->insufficient();$this->notice($notice,'awaiting')->assertRedirect();$current=collect($this->state()['office_notices'])->firstWhere('key',$notice['key']);
  $this->assertTrue($current['review']['waiting']);$this->assertTrue($current['blocks_submission']);
  $this->notice($current,'checked')->assertRedirect();$current=collect($this->state()['office_notices'])->firstWhere('key',$notice['key']);$this->assertTrue($current['review']['done']);
  ShiftEntry::whereHas('monthlyShift',fn($q)=>$q->where('facility_id',$this->facility->id))->firstOrFail()->update(['start_time'=>'09:00']);
  $changed=collect($this->state()['office_notices'])->firstWhere('key',$notice['key']);$this->assertTrue($changed['review']['stale']);$this->assertTrue($changed['blocks_submission']);
  $this->notice($current)->assertUnprocessable();$this->notice($changed,'checked','【架空】記録を訂正',true)->assertRedirect();$this->assertDatabaseHas('audit_logs',['action'=>'billing.notice_review_cancelled','facility_id'=>$this->facility->id]);
 }
 public function test_recorded_notice_does_not_disappear_and_explicit_decision_allows_the_batch():void {
  $this->calculate();$notice=$this->insufficient();$this->act('prepare')->assertUnprocessable();$this->notice($notice,'reduction')->assertRedirect();
  $this->assertCount(1,$this->state()['office_notices']);$this->act('prepare')->assertRedirect()->assertSessionHasNoErrors();$this->assertDatabaseCount('billing_exports',1);
 }
 public function test_other_facility_cannot_reuse_a_notice_confirmation_token():void {
  $this->calculate();$notice=$this->insufficient();$other=Facility::create(['name'=>'【架空】別施設']);$actor=User::factory()->create(['email'=>'remedies-other@example.test']);Staff::create(['facility_id'=>$other->id,'user_id'=>$actor->id,'name'=>'【架空】別担当','role'=>'admin','is_active'=>true]);$this->actingAs($actor);
  $this->notice($notice)->assertNotFound();$this->assertDatabaseMissing('audit_logs',['action'=>'billing.notice_reviewed','facility_id'=>$other->id]);
 }
 public function test_missing_certificate_shows_nearby_dates_and_returns_to_the_same_board_after_repair():void {
  $this->calculate();$child=$this->fixture['children'][0];$cert=$child->recipientCertificates()->firstOrFail();$cert->update(['valid_from'=>'2026-08-01']);
  $child->recipientCertificates()->create(['status'=>'expired','valid_from'=>'2026-01-01','valid_to'=>'2026-06-30','service_type'=>'houday']);
  $child->recipientCertificates()->create(['status'=>'pending','valid_from'=>'2026-07-01','valid_to'=>'2026-12-31','service_type'=>'houday']);
  $this->act('calculate',[$child->id])->assertRedirect();$issue=$this->row()['issue'];$this->assertSame('certificate_missing_date',$issue['code']);$this->assertSame('2026-07-01',$issue['target_date']);$this->assertCount(3,$issue['certificates']);
  $this->assertContains('登録状態：申請中',array_column($issue['certificates'],'status'));foreach($issue['certificates'] as $candidate)$this->assertStringContainsString('/children/'.$child->id.'/certificates/',$candidate['href']);
  $this->patch(route('children.certificates.update',['child'=>$child->id,'certificate'=>$cert->id,'billing_month'=>'2026-07']),['monthly_limit'=>23,'status'=>'active','valid_from'=>'2026-07-01','valid_to'=>'2027-12-31','service_type'=>'houday'])->assertRedirect(route('billing.workflow.index',['month'=>'2026-07']));
  $this->act('calculate',[$child->id])->assertRedirect();$this->assertSame('ready',$this->row()['state']);
 }
 public function test_quantity_exceeded_links_to_the_selected_certificate_and_hides_paid_hold_choice():void {
  $child=$this->fixture['children'][0];$cert=$child->recipientCertificates()->firstOrFail();$cert->update(['monthly_limit'=>1]);$record=UsageRecord::where('child_id',$child->id)->firstOrFail()->replicate();$record->date='2026-07-02';$record->save();
  DB::table('child_school_days')->insert(['facility_id'=>$this->facility->id,'child_id'=>$child->id,'date'=>'2026-07-02','is_school_day'=>true,'created_at'=>now(),'updated_at'=>now()]);
  $this->calculate();$issue=$this->row()['issue'];$this->assertSame('quantity_exceeded',$issue['code']);$this->assertCount(3,$issue['fixes']);$this->assertStringContainsString('/certificates/'.$cert->id.'/edit',$issue['fixes'][1]['href']);
  $this->fixture['invoices'][0]->update(['paid_amount'=>100,'payment_status'=>'partial','paid_at'=>'2026-07-02']);$this->assertNotContains('hold',array_column($this->row()['issue']['fixes'],'action'));
 }
 public function test_paid_change_shows_real_amounts_change_source_and_both_paths_without_mutation():void {
  $before=$this->paidChange();$row=$this->row();$this->assertSame('paid_copayment_change',$row['issue']['code']);$this->assertSame(200,$row['issue']['values']['after']);$this->assertContains('受給者証の登録内容',$row['issue']['source_comparison']['labels']);
  $this->assertStringContainsString('100円',$row['issue']['what']);$this->assertStringContainsString('200円',$row['issue']['what']);$this->assertStringContainsString('/correction',collect($row['issue']['fixes'])->last()['href']);$this->assertSame($before,$this->fixture['invoices'][0]->fresh()->getRawOriginal());
 }
 public function test_wrong_input_can_be_restored_and_the_original_paid_bill_can_be_recalculated():void {
  $before=$this->paidChange();$this->fixture['children'][0]->recipientCertificates()->firstOrFail()->update(['copayment_rate'=>10]);$this->act('calculate',[$this->id()])->assertRedirect();$this->assertSame('ready',$this->row()['state']);$this->assertSame($before,$this->fixture['invoices'][0]->fresh()->getRawOriginal());
 }
 public function test_additional_payment_is_separate_encrypted_append_only_and_never_automatic():void {
  $before=$this->paidChange();$this->correction('opened',['reason'=>'【架空】受給者証の原本で訂正を確認'])->assertRedirect();$this->assertSame(100,$this->ledger()['balance']);$this->assertSame(100,$this->ledger()['paid']);
  $this->correction('closed')->assertUnprocessable();$this->correction('payment',['amount'=>100])->assertUnprocessable();$this->correction('notified')->assertRedirect();$this->correction('payment',['amount'=>101])->assertUnprocessable();$this->correction('payment',['amount'=>100])->assertRedirect();$this->assertSame(0,$this->ledger()['balance']);$this->assertFalse($this->ledger()['closed']);$this->correction('closed')->assertRedirect();
  $this->assertTrue($this->ledger()['closed']);$this->assertSame($before,$this->fixture['invoices'][0]->fresh()->getRawOriginal());
  $raw=DB::table('guardian_invoice_correction_events')->value('payload');$this->assertStringNotContainsString('原本',$raw);$this->assertStringNotContainsString('【架空】',$raw);
  $event=GuardianInvoiceCorrectionEvent::firstOrFail();try{$event->update(['kind'=>'closed']);$this->fail('Ledger must be append-only');}catch(\LogicException $e){$this->assertStringContainsString('append-only',$e->getMessage());}
  $this->assertDatabaseHas('audit_logs',['action'=>'billing.invoice_correction_payment','facility_id'=>$this->facility->id]);
 }
 public function test_refund_retains_original_payment_and_only_actual_refund_changes_the_balance():void {
  $before=$this->paidChange(5);$this->correction('opened',['reason'=>'【架空】負担額の訂正'])->assertRedirect();$this->assertSame(-50,$this->ledger()['balance']);$this->correction('notified')->assertRedirect();$this->correction('refund',['amount'=>50])->assertRedirect();$this->correction('cancelled',['reason'=>'【架空】取消の試行'])->assertUnprocessable();$this->correction('closed')->assertRedirect();$this->assertSame(50,$this->ledger()['paid']);$this->assertSame($before,$this->fixture['invoices'][0]->fresh()->getRawOriginal());
 }
 public function test_replay_and_arbitrary_amounts_are_rejected_and_other_facilities_cannot_access_ledger():void {
  $this->paidChange();$state=$this->ledger();$proposal=app(GuardianInvoiceCorrection::class)->proposal($this->facility->id,$this->fixture['invoices'][0]->fresh());$input=['kind'=>'opened','token'=>$state['token'],'row_token'=>$proposal['row_token'],'after'=>200,'reason'=>'【架空】確認','confirmed'=>true];
  $this->postJson(route('billing.board.invoice-correction.record',$this->fixture['invoices'][0]),array_replace($input,['after'=>999]))->assertUnprocessable();
  $this->postJson(route('billing.board.invoice-correction.record',$this->fixture['invoices'][0]),$input)->assertRedirect();$this->postJson(route('billing.board.invoice-correction.record',$this->fixture['invoices'][0]),$input)->assertUnprocessable();$this->assertDatabaseCount('guardian_invoice_correction_events',1);
  $other=Facility::create(['name'=>'【架空】別施設']);$actor=User::factory()->create(['email'=>'remedies-other@example.test']);Staff::create(['facility_id'=>$other->id,'user_id'=>$actor->id,'name'=>'【架空】別担当','role'=>'admin','is_active'=>true]);$this->actingAs($actor);
  $invoice=$this->fixture['invoices'][0];$this->get(route('billing.board.invoice-correction',$invoice))->assertForbidden();$this->postJson(route('billing.board.invoice-correction.record',$invoice),$input)->assertForbidden();$this->get(route('billing.board.invoice-correction.pdf',$invoice))->assertForbidden();
 }
 public function test_existing_financial_update_routes_cannot_overwrite_an_invoice_with_correction_history():void {
  $this->paidChange();$this->correction('opened',['reason'=>'【架空】確認'])->assertRedirect();$invoice=$this->fixture['invoices'][0];$before=$invoice->fresh()->getRawOriginal();
  try{$invoice->update(['paid_amount'=>0]);$this->fail('Original cash was overwritten');}catch(\Illuminate\Validation\ValidationException $e){$this->assertStringContainsString('元の請求書',$e->getMessage());}
  foreach(['notes'=>'【架空】元の記録の上書き','payment_method'=>'bank_transfer','facility_id'=>999] as $field=>$value){
   try{$invoice->fresh()->update([$field=>$value]);$this->fail('Original invoice field was overwritten: '.$field);}catch(\Illuminate\Validation\ValidationException $e){$this->assertStringContainsString('元の請求書',$e->getMessage());}
  }
  $this->assertSame($before,$invoice->fresh()->getRawOriginal());
 }
 public function test_other_children_can_submit_without_putting_a_paid_correction_on_hold_or_in_their_zip():void {
  $before=$this->paidChange();$this->correction('opened',['reason'=>'【架空】訂正確認'])->assertRedirect();$row=$this->row();$this->act('prepare',[$this->id(1)],['reason'=>'【架空】訂正を確認する児童は今回のファイルに含めない','defer_tokens'=>[$this->id()=>$row['token']]])->assertRedirect()->assertSessionHasNoErrors();
  $case=BillingChildCase::where('facility_id',$this->facility->id)->where('child_id',$this->id())->sole();$this->assertFalse($case->on_hold);$this->assertNull($case->finalized_at);$this->assertSame([$this->id(1)],BillingExport::sole()->child_ids);
  $this->assertSame([$this->id(1)],BillingClaimScope::eligible($this->fixture['period']->fresh())->claimChildIds);$this->assertSame($before,$this->fixture['invoices'][0]->fresh()->getRawOriginal());$this->assertDatabaseHas('audit_logs',['action'=>'billing.correction_excluded_from_batch','facility_id'=>$this->facility->id]);
 }
 public function test_correction_pdf_is_available_without_weakening_normal_invoice_validation():void {
  $this->paidChange();$this->correction('opened',['reason'=>'【架空】確認'])->assertRedirect();$invoice=$this->fixture['invoices'][0];$before=$invoice->fresh()->getRawOriginal();
  $response=$this->get(route('billing.board.invoice-correction.pdf',$invoice))->assertOk()->assertHeader('content-type','application/pdf');$this->assertStringStartsWith('%PDF',$response->getContent());$this->assertStringContainsString('/ToUnicode',$response->getContent());$this->assertSame($before,$invoice->fresh()->getRawOriginal());$this->assertDatabaseHas('audit_logs',['action'=>'billing.invoice_correction_exported','facility_id'=>$this->facility->id]);
 }
 public function test_mistaken_correction_cash_record_is_reversed_by_append_only_evidence_and_rechecked():void {
  $before=$this->paidChange();$this->correction('opened',['reason'=>'【架空】訂正'])->assertRedirect();$this->correction('notified')->assertRedirect();$this->correction('payment',['amount'=>100])->assertRedirect();$this->correction('closed')->assertRedirect();
  $payment=GuardianInvoiceCorrectionEvent::where('kind','payment')->sole();$original=$payment->getRawOriginal();
  $this->correction('reversed',['target_id'=>$payment->id,'reason'=>'【架空】入金日の入力ミスを確認'])->assertRedirect();
  $this->assertFalse($this->ledger()['closed']);$this->assertTrue($this->ledger()['open']);$this->assertSame(100,$this->ledger()['balance']);$this->assertSame($original,$payment->fresh()->getRawOriginal());
  $this->correction('payment',['amount'=>100,'date'=>'2026-07-31'])->assertRedirect();$this->correction('closed')->assertRedirect();$this->assertSame($before,$this->fixture['invoices'][0]->fresh()->getRawOriginal());
 }
 public function test_paid_child_is_never_automatically_put_on_hold_by_a_partial_batch():void {
  $this->paidChange();$row=$this->row();$this->act('prepare',[$this->id(1)],['reason'=>'【架空】含めない','defer_tokens'=>[$this->id()=>$row['token']]])->assertUnprocessable();
  $this->assertFalse(BillingChildCase::where('child_id',$this->id())->sole()->on_hold);$this->assertDatabaseCount('billing_exports',0);
 }
}
