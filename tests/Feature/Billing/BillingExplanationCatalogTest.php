<?php
namespace Tests\Feature\Billing;

use App\Exceptions\BillingIssueException;
use App\Services\Billing\{BillingGuide,IssueCatalog};
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BillingExplanationCatalogTest extends TestCase
{
 public function test_every_issue_has_the_four_parts_prevention_and_an_executable_fix():void {
  foreach(IssueCatalog::codes() as $code){
   $issue=IssueCatalog::describe($code,[],['month'=>'2026-11','child_id'=>7,'invoice_id'=>9,'date'=>'2026-11-02']);
   foreach(['title','what','why','after','prevent','blocks'] as $field)$this->assertNotEmpty($issue[$field],$code.':'.$field);
   $this->assertNotEmpty($issue['fixes'],$code);
   foreach($issue['fixes'] as $fix){$this->assertNotEmpty($fix['label']);$this->assertNotEmpty($fix['when']);$this->assertTrue(!empty($fix['href'])||in_array($fix['action']??null,['hold','detail','reload'],true),$code);}
   $this->assertDoesNotMatchRegularExpression('/児童ID|SQLSTATE|pii:v1:|\{value[0-9]+\}/u',$issue['what']);
   $this->assertStringNotContainsString($code,$issue['what']);
  }
 }
 public function test_every_source_diagnostic_and_warning_code_is_registered():void {
  foreach(['BillingCompletenessGuard','BillingCalculationService','BillingBoard','BillingWorkflow','BillingTimeAssessment','BillingExportBundleService','StaffingComplianceService'] as $class){
   $source=file_get_contents(app_path('Services/Billing/'.$class.'.php'));
   preg_match_all(<<<'REGEX'
/(?:IssueCatalog::(?:raise|warning)|->(?:fail|billingFail))\(\s*(?:\$record,\s*)?'([a-z][a-z_]+)'/
REGEX
   ,$source,$matches);
   foreach($matches[1] as $code)$this->assertTrue(IssueCatalog::has($code),$class.':'.$code);
   $this->assertStringNotContainsString('ValidationException::withMessages',$source,$class);
  }
  foreach(['planned_time_missing','billing_time_unconfirmed','base_code_period_mismatch','base_code_missing','base_code_conditions_mismatch','base_code_ambiguous','extension_code_unresolved','certificate_overlap','certificate_missing_date'] as $code)$this->assertTrue(IssueCatalog::has($code));
 }
 public function test_all_blocked_states_include_a_fix_even_before_a_case_exists():void {
  // Exercise projection with absent optional records, not a copy of its own definitions.
  foreach(['held','actual','actual_error','calculation_error','uncalculated','cap_wait','certificate','prepared','rejected','submitted','invoice','unpaid','grant_wait','proxy','resubmission','resubmission_wait','correction','correction_wait','output_error','invoice_correction'] as $state){
   $row=['state'=>$state,'child_id'=>7,'invoice_id'=>null,'can_hold'=>false,'reason'=>'old failure','actual'=>['issues'=>[]],'role'=>[],'tasks'=>[]];
   $issue=IssueCatalog::forRow($row,'2026-11');$this->assertNotNull($issue,$state);$this->assertNotEmpty($issue['fixes'],$state);
   $this->assertNotContains('hold',array_column($issue['fixes'],'action'),$state);
  }
 }
 public function test_all_main_row_workflow_and_inline_actions_have_the_four_before_action_fields():void {
  $guide=BillingGuide::all();
  foreach(['close','calculate','prepare','send','invoice','hold','release','receipt','payment','grant','deliver','proxy','review','detail','correction','navigate','role','save_actual','list_received','list_sent','result_self','result_other','result_sent','actual','acceptance','invoice_delivered','proxy_delivered','setup','undo','notice_review','notice_undo','invoice_correction','correction_open','correction_notified','correction_payment','correction_refund','correction_closed','correction_cancelled','correction_reversed'] as $action){
   $this->assertArrayHasKey($action,$guide['actions']);
   foreach(['changes','undo','next_outside','why_now'] as $key)$this->assertNotEmpty($guide['actions'][$action][$key],$action.':'.$key);
   $this->assertArrayHasKey($guide['actions'][$action]['stage'],$guide['stages']);
  }
  foreach($guide['stages'] as $stage)foreach(['summary','why','outside','deadline_basis','common_mistakes'] as $key)$this->assertNotEmpty($stage[$key]);
  foreach($guide['documents'] as $document)foreach(['purpose','maker','recipient','inspect'] as $key)$this->assertNotEmpty($document[$key]);
 }
 public function test_all_board_copy_references_exist_and_vue_does_not_embed_explanatory_copy():void {
  $ui=BillingGuide::all()['ui'];
  $this->assertStringNotContainsString('児童ID',json_encode($ui,JSON_UNESCAPED_UNICODE));
  foreach(['resources/js/Pages/Billing/Board/HouseholdReview.vue','resources/js/Pages/Billing/Board/Index.vue','resources/js/Pages/Billing/Board/PaymentReview.vue','resources/js/Components/BillingWorkflowTask.vue','resources/js/Components/BillingIssuePanel.vue','resources/js/Components/BillingActionGuide.vue','resources/js/Components/BillingNoticePanel.vue','resources/js/Pages/Billing/Board/InvoiceCorrection.vue','resources/js/Components/BillingFlowMap.vue','resources/js/Components/BillingWorklist.vue','resources/js/Components/BillingCalendar.vue','resources/js/Components/BillingDonePanel.vue','resources/js/Components/BillingGlossaryText.vue'] as $file){
   $source=file_get_contents(base_path($file));$this->assertDoesNotMatchRegularExpression('/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}]/u',$source,$file);
   preg_match_all("/\\bt\\('([^']+)'\\s*[,)]/",$source,$matches);foreach($matches[1] as $key)$this->assertArrayHasKey($key,$ui,$file);
  }
  foreach(['BillingBoard','BillingBoardPresentation','BillingWorkflow','BillingCalculationService','ServiceCodeResolver'] as $class){
   preg_match_all("/BillingGuide::text\\('([^']+)'/",file_get_contents(app_path('Services/Billing/'.$class.'.php')),$matches);
   foreach($matches[1] as $key)$this->assertArrayHasKey($key,$ui,$class);
  }
 }
 public function test_paid_comparison_contains_all_amounts_but_no_internal_identifier():void {
  $issue=IssueCatalog::describe('paid_copayment_change',['month'=>'2026-11','before'=>2000,'after'=>4600,'paid'=>2000],['month'=>'2026-11','child_id'=>7,'invoice_id'=>9]);
  foreach(['2000円','4600円','2026-11'] as $value)$this->assertStringContainsString($value,$issue['what']);
  $this->assertStringNotContainsString('児童ID',$issue['what']);$this->assertStringNotContainsString('paid_copayment_change',$issue['what']);
  $this->assertSame(route('billing.board.payment-review',9),$issue['fixes'][0]['href']);
 }
 public function test_quantity_alternatives_only_offer_hold_when_the_existing_guard_allows_it():void {
  foreach([true,false] as $canHold){$issue=IssueCatalog::describe('quantity_exceeded',['month'=>'2026-11','days'=>10,'limit'=>5],['month'=>'2026-11','child_id'=>7,'can_hold'=>$canHold]);
   $this->assertStringContainsString('10日',$issue['what']);$this->assertStringContainsString('5日',$issue['what']);$this->assertCount($canHold?3:2,$issue['fixes']);
   $this->assertStringContainsString('自治体・国保連',$issue['why']);$this->assertStringNotContainsString('返戻対象',$issue['what']);
  }
 }
 public function test_structured_and_legacy_saved_errors_are_readable_without_exposing_raw_exceptions():void {
  $exception=new BillingIssueException('billing_detail_missing',['date'=>'2026-11-02']);
  $issue=IssueCatalog::unpack(IssueCatalog::pack($exception));$this->assertSame('billing_detail_missing',$issue['code']);$this->assertStringContainsString('2026-11-02',$issue['what']);
  $legacy=IssueCatalog::unpack('2026-11-02（児童ID 1007） [billing_detail_missing] old failure');$this->assertSame('billing_detail_missing',$legacy['code']);$this->assertStringNotContainsString('1007',$legacy['what']);
  foreach(['SQLSTATE[23000] secret query','pii:v1:secret data',IssueCatalog::pack(ValidationException::withMessages(['billing'=>'raw database exception']))] as $text){$safe=IssueCatalog::unpack($text);$this->assertSame('calculation_unknown',$safe['code']);$this->assertDoesNotMatchRegularExpression('/SQLSTATE|pii:v1|secret|raw database/',$safe['what']);}
 }
 public function test_legacy_prerequisite_forwarding_preserves_concrete_values():void {
  $text=IssueCatalog::message('close_too_early',['value1'=>'2026-12-01']);
  $issue=IssueCatalog::fromReason($text);$this->assertSame('close_too_early',$issue['code']);$this->assertSame('2026-12-01',$issue['values']['value1']);
 }
 public function test_warning_levels_are_supplied_by_the_existing_validator_and_not_reclassified():void {
  foreach(['error'=>'submission','warning'=>'warning'] as $level=>$blocks){$warning=IssueCatalog::warning('staffing_insufficient',['date'=>'2026-11-02','children'=>12,'actual'=>2,'required'=>3],$level,['date'=>'2026-11-02']);$this->assertSame($level,$warning['level']);$this->assertSame($blocks,$warning['issue']['blocks']);$this->assertSame('2026-11-02',$warning['date']);}
 }
}
