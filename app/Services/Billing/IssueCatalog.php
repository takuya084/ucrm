<?php
namespace App\Services\Billing;

use App\Exceptions\BillingIssueException;
use Illuminate\Validation\ValidationException;

/** Presentation only: callers retain responsibility for every guard and warning level. */
final class IssueCatalog
{
 public const BLOCKED_STATES = [
  'invoice_correction'=>'state_correction','held'=>'state_held','actual'=>'state_actual','actual_error'=>'actual_time_unconfirmed',
  'calculation_error'=>'calculation_unknown','uncalculated'=>'state_uncalculated','cap_wait'=>'state_cap_wait',
  'certificate'=>'state_certificate','prepared'=>'state_prepared','rejected'=>'state_rejected',
  'submitted'=>'state_submitted','invoice'=>'state_invoice','unpaid'=>'state_unpaid',
  'grant_wait'=>'state_grant_wait','proxy'=>'state_proxy','resubmission'=>'state_resubmission',
  'resubmission_wait'=>'state_resubmission_wait','correction'=>'state_correction',
  'correction_wait'=>'state_correction_wait','output_error'=>'calculation_unknown',
  'guardian_review'=>'guardian_performance_disputed',
 ];
 public static function codes():array {return array_keys(IssueDefinitions::all());}
 public static function has(string $code):bool {return isset(IssueDefinitions::all()[$code]);}
 public static function message(string $code,array $values=[]):string {
  $definition=IssueDefinitions::all()[$code]??IssueDefinitions::all()['calculation_unknown'];
  $replace=[];
  foreach($values as $key=>$value)if(is_scalar($value)||$value===null)$replace['{'.$key.'}']=$value===null||$value===''?BillingGuide::text('not_recorded'):(string)$value;
  return preg_replace('/\{[a-zA-Z0-9_]+\}/u',BillingGuide::text('check_record'),strtr($definition['text'],$replace));
 }
 public static function raise(string $code,array $values=[],string $field='billing'):never {
  // A forwarded prerequisite may still arrive as a legacy human reason.
  if(!self::has($code)){$issue=self::fromReason($code);$code=$issue['code'];$values=$issue['values'];}
  throw new BillingIssueException($code,$values,$field);
 }
 public static function describe(string $code,array $values=[],array $context=[],?string $level=null):array {
  if(!self::has($code))$code='calculation_unknown';
  $d=IssueDefinitions::all()[$code];
  if(isset($values['date'])&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',(string)$values['date']))$context['date']=$values['date'];
  $fix=self::fix($d['fix'],$d['fix_label'],$context);
  if(in_array($code,['facility_code_invalid','area_category_missing'],true))$fix['href'].=$code==='facility_code_invalid'?'#facility-code':'#area-category';
  // 明細書の根拠（決定サービスコード・契約）は、該当する受給者証の入力欄へ直接移動する
  if(str_starts_with($code,'nhif_')&&$d['fix']==='certificate'&&!empty($context['certificate_id'])&&!empty($context['child_id']))
   $fix['href']=route('children.certificates.edit',array_filter(['child'=>$context['child_id'],'certificate'=>$context['certificate_id'],'billing_month'=>$context['month']??null])).(str_starts_with($code,'nhif_decision_')?'#certificate-decision_service_code':'#certificate-contracts');
  $fixes=[$fix];
  if($code==='quantity_exceeded'){
   $fixes=[self::fix('actual',BillingGuide::text('quantity_fix_actual'),$context),self::fix('certificate',BillingGuide::text('quantity_fix_certificate'),$context)];
   $fixes[0]['when']=BillingGuide::text('quantity_when_actual');$fixes[1]['when']=BillingGuide::text('quantity_when_certificate');
   if($context['can_hold']??false)$fixes[]=['label'=>BillingGuide::text('quantity_fix_hold'),'when'=>BillingGuide::text('quantity_when_hold'),'action'=>'hold'];
  }
  return ['code'=>$code,'values'=>$values,'title'=>$d['title'],'what'=>self::message($code,$values),'why'=>$d['why'],
   'fixes'=>$fixes,'after'=>$d['after'],'prevent'=>$d['prevent'],'blocks'=>$level===null?$d['blocks']:($level==='error'?'submission':'warning'),
   'glossary'=>array_values(array_filter(['上限管理','支給量','月遅れ'],fn($term)=>str_contains($d['text'],$term)))];
 }
 private static function fix(string $kind,string $label,array $context):array {
  $fix=['label'=>$label,'when'=>BillingGuide::text('compare_evidence')];$child=$context['child_id']??null;$month=$context['month']??null;
  if($kind==='household')return $fix+['href'=>route('billing.workflow.index',['month'=>$month,'resume_stage'=>'cap','child_id'=>$child]).'#households'];
  if($kind==='reload')return $fix+['action'=>'reload'];
  if($kind==='payment'&&!empty($context['invoice_id']))return $fix+['href'=>route('billing.board.payment-review',$context['invoice_id'])];
  if($kind==='facility')return $fix+['href'=>route('facility.edit')];
  if($kind==='settings')return $fix+['href'=>route('billing.settings.service-codes')];
  if($kind==='shifts'){
   $date=$context['date']??($month?($month.'-01'):now('Asia/Tokyo')->toDateString());
   return $fix+['href'=>route('shifts.index',['year'=>(int)substr($date,0,4)]).'#shift-month-'.(int)substr($date,5,2)];
  }
  if($kind==='certificate'&&$child)return $fix+['href'=>route('children.show',['child'=>$child,'tab'=>'cert'])];
  if($kind==='actual'&&!empty($context['date']))return $fix+['href'=>route('usage-records.index',['date'=>$context['date'],'billing_month'=>$month,'child_id'=>$child]).($child?'#usage-'.$child:'')];
  if($kind==='guardian_confirmation')return $fix+['href'=>route('billing.daily-records.index',['month'=>$month,'child_id'=>$child,'guardian'=>'pending']).'#guardian-confirmations'];
  if($kind==='billing_reduction')return $fix+['href'=>route('billing.reductions.index',['month'=>$month,'child_id'=>$child,'service_type'=>$context['service_type']??null])];
  if($kind==='cap_management'&&!empty($context['cap_management_id']))return $fix+['href'=>route('billing.cap-management.show',$context['cap_management_id']).'#cap-nhif'];
  if($kind==='cap_management')return $fix+['href'=>route('billing.cap-management.index',array_filter(['month'=>$month]))];
  if($kind==='billing_calculation')return $fix+['href'=>route('billing.workflow.index',['month'=>$month,'child_id'=>$child])];
  if($kind==='billing_monthly_reduction')return $fix+['href'=>route('billing.reductions.index',['month'=>$month,'child_id'=>$child,'service_type'=>$context['service_type']??null]).'#monthly-reduction'];
  if($kind==='billing_new_designation')return $fix+['href'=>route('billing.reductions.index',['month'=>$month,'child_id'=>$child,'service_type'=>$context['service_type']??null]).'#new-designation-rate'];
  if($kind==='professional_support')return $fix+['href'=>route('billing.professional-support.index',['month'=>$month,'child_id'=>$child])];
  if($kind==='extension_support')return $fix+['href'=>route('billing.extension-support.index',['month'=>$month,'child_id'=>$child])];
  if($kind==='transport_reconciliation')return $fix+['href'=>route('billing.daily-records.index',['month'=>$month,'child_id'=>$child,'transport'=>'alerts']).'#transport-reconciliation'];
  if($child)return $fix+['action'=>'detail'];
  return $fix+['href'=>route('billing.workflow.index',array_filter(['month'=>$month]))];
 }
 /** Persist only code + concrete values in the existing encrypted column. Old records remain readable. */
 public static function pack(ValidationException $exception,array $extra=[]):string {
  $payload=$exception instanceof BillingIssueException?['code'=>$exception->issueCode,'values'=>$exception->issueValues]:['code'=>'calculation_unknown','values'=>[]];
  return json_encode(['billing_issue'=>1]+$payload+array_intersect_key($extra,array_flip(['changed_sources','source_comparison_available'])),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
 }
 public static function unpack(?string $text,array $context=[]):?array {
  if(!$text)return null;
  $data=json_decode($text,true);
  if(is_array($data)&&($data['billing_issue']??null)===1&&isset($data['code'])){
   $issue=self::describe($data['code'],is_array($data['values']??null)?$data['values']:[],$context);
   if(isset($data['source_comparison_available'])){
    $issue['source_comparison_available']=(bool)$data['source_comparison_available'];
    $issue['changed_sources']=array_values(array_map(fn($key)=>BillingGuide::text('source_'.$key),array_intersect($data['changed_sources']??[],['actual','certificate','cap','plan'])));
   }
   return $issue;
  }
  // Read legacy codes without ever showing a raw exception, SQL, internal ID or ciphertext.
  if(preg_match('/\[([a-z_]+)\]/',$text,$m)&&self::has($m[1])){
   preg_match('/\d{4}-\d{2}-\d{2}/',$text,$date);return self::describe($m[1],['date'=>$date[0]??null],$context);
  }
  return self::fromReason($text,$context);
 }
 public static function fromReason(?string $text,array $context=[]):array {
  foreach(IssueDefinitions::all() as $code=>$definition){
   $pattern='';$keys=[];
   foreach(preg_split('/(\{[a-zA-Z0-9_]+\})/',$definition['text'],-1,PREG_SPLIT_DELIM_CAPTURE) as $part){
    if(preg_match('/^\{([a-zA-Z0-9_]+)\}$/D',$part,$key)){$keys[]=$key[1];$pattern.='(.+?)';}
    else $pattern.=preg_quote($part,'~');
   }
   if(preg_match('~^'.$pattern.'$~us',(string)$text,$matches)){
    array_shift($matches);return self::describe($code,array_combine($keys,$matches)?:[],$context);
   }
  }
  return self::describe('calculation_unknown',[],$context);
 }
 public static function warning(string $code,array $values,string $level,array $context=[]):array {
  return ['code'=>$code,'values'=>$values,'level'=>$level,'message'=>self::message($code,$values),'issue'=>self::describe($code,$values,$context,$level)]+array_intersect_key($context,array_flip(['child_id','date']));
 }
 public static function forRow(array $row,string $month):?array {
  $context=['service_type'=>$row['service_type']??null,'child_id'=>$row['child_id'],'invoice_id'=>$row['invoice_id'],'month'=>$month,'date'=>$row['state']==='guardian_review'?($row['guardian_dispute_date']??null):null,'can_hold'=>$row['can_hold']];
  if(isset($row['issue']))return self::describe($row['issue']['code'],$row['issue']['values'],$context);
  if($row['state']==='calculation_error')return self::unpack($row['reason'],$context);
  if($row['state']==='actual_error'&&!empty($row['actual']['issues'][0]['code'])){$actual=$row['actual']['issues'][0];return self::describe($actual['code'],$actual['values'],$context);}
  $code=self::BLOCKED_STATES[$row['state']]??null;
  if(!$code)return null;
  $values=['month'=>$month,'date'=>$context['date'],'party'=>$row['role']['manager_name']??$row['tasks'][0]['party_name']??BillingGuide::text('partner')];
  return self::describe($code,$values,$context);
 }
}
