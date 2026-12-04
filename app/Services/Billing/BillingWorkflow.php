<?php
namespace App\Services\Billing;

use App\Models\{BillingWorkflowEvent, BillingPeriod, BillingDetail, BillingExport, Child, CopaymentCapManagement, ExternalFacility, Facility, GuardianInvoice, UsageRecord};
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/** Monthly business progress is derived from source evidence and explicit acknowledgements. */
final class BillingWorkflow
{
 public function hash(mixed $data):string {return hash_hmac('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION),config('app.key'));}
 public function adopted(int $facility,string $month):bool {
  return Schema::hasTable('billing_workflow_events') && BillingWorkflowEvent::where('facility_id',$facility)->where('year_month',$month)->exists();
 }
 private function latest(int $facility,string $month) {
  if(!Schema::hasTable('billing_workflow_events'))return collect();
  return BillingWorkflowEvent::where('facility_id',$facility)->where('year_month',$month)->orderBy('id')->get()->keyBy('event_key');
 }
 private function task($events,string $key,string $label,mixed $source,array $extra=[],mixed $legacySource=null):array {
  $hash=$this->hash($source);$event=$events->get($key);$marked=(bool)($event?->payload['done']??false);
  $legacyToken=$legacySource===null?$hash:$this->hash($legacySource);
  $done=$marked && (hash_equals($event->source_hash,$hash)||hash_equals($event->source_hash,$legacyToken));
  $staleReason=null;
  if($marked&&!$done){
   $changes=[];$previous=$event->payload['source_checks']??[];
   foreach($extra['source_checks']??[] as $label=>$check){
    if(isset($previous[$label])&&$previous[$label]['hash']!==$check['hash']){
     $when=$check['updated_at']?'（関連データ最終更新：'.Carbon::parse($check['updated_at'])->timezone('Asia/Tokyo')->format('n/j H:i').'）':'';
     $changes[]=$label.'が前回確認時と異なります'.$when;
    }
   }
   $staleReason=$changes?implode('。',$changes).'。再確認してください。':'前回確認後に照合対象の内容が変更されています。実績・受給者証・請求明細・書類の記録を確認してください。';
  }
  return $extra+['stale_reason'=>$staleReason,'key'=>$key,'label'=>$label,'token'=>$hash,'legacy_token'=>$legacyToken,'done'=>$done,'stale'=>$marked&&!$done,
   'event_revision'=>(int)($event?->id??0),'recorded_at'=>$done?($event->payload['recorded_at']??null):null,
   'record'=>$done?array_intersect_key($event->payload,array_flip(['reference','total_amount','copayment_amount','amount','date','waived','reason','receipt_status','result_code'])):null,
   'can_record'=>true,'reason'=>null];
 }
 private function step(int $number,string $title,?string $deadline,array $tasks):array {
  $total=count($tasks);$done=count(array_filter($tasks,fn($t)=>$t['done']));
  $blocked=count(array_filter($tasks,fn($t)=>!$t['done']&&!$t['can_record']));
  $waiting=count(array_filter($tasks,fn($t)=>!$t['done']&&($t['waiting']??false)));
  return compact('number','title','deadline','tasks','total','done','blocked','waiting')+[
   'status'=>$total===0?'not_required':($done===$total?'complete':($blocked?'blocked':($waiting?'waiting':'active'))),
   'overdue'=>$total>$done&&$deadline&&$deadline<now('Asia/Tokyo')->toDateString(),
  ];
 }
 public function overview(int $facilityId,string $month,bool $checkBilling=true):array {
  $start=Carbon::createFromFormat('!Y-m',$month,'Asia/Tokyo');$end=$start->copy()->endOfMonth();$next=$start->copy()->addMonth();
  $events=$this->latest($facilityId,$month);$revision=(int)($events->max('id')??0);
  $facility=Facility::findOrFail($facilityId);
  $records=UsageRecord::where('facility_id',$facilityId)->where('date','like',$month.'%')->orderBy('id')->get();
  $calendar=DB::table('child_school_days')->where('facility_id',$facilityId)->where('date','like',$month.'%')->get()->keyBy(fn($day)=>$day->child_id.'|'.substr($day->date,0,10));
  $assignments=DB::table('daily_transport_assignments')->where('facility_id',$facilityId)->where('service_date','like',$month.'%')->orderBy('id')->get();
  $cases=BillingClaimScope::cases($facilityId,$month);
  $legacyActualData=$records->map(fn($r)=>$r->only(['id','child_id','date','status','check_in_time','check_out_time','pickup_done','dropoff_done','billing_target','memo','billing_context','is_school_day','service_type','absent_reason']))->all();
  $legacyActualHash=$this->hash([$legacyActualData,$assignments->map(fn($a)=>[(int)$a->child_id,$a->service_date])->all()]);
  $actualData=$records->map(fn($r)=>$r->only(['id','child_id','date','status','check_in_time','check_out_time','pickup_done','dropoff_done','billing_target','billing_context','is_school_day','service_type']))->all();
  $actualHash=$this->hash([$actualData,$assignments->map(fn($a)=>[(int)$a->child_id,$a->service_date])->all()]);
  $issues=[];
  foreach($records as $record){
   if($record->status==='attended'){
    $in=$record->check_in_time;$out=$record->check_out_time;
    if(!$in||!$out||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$in)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$out)||strcmp(substr($out,0,5),substr($in,0,5))<=0)
     $issues[]=['child_id'=>$record->child_id,'date'=>$record->date->format('Y-m-d'),'message'=>'来所・退所の実績時刻を確認してください。'];
   }
  }
  foreach($assignments->unique(fn($a)=>$a->child_id.'|'.$a->service_date) as $assignment){
   if(!$records->contains(fn($r)=>$r->child_id===$assignment->child_id&&$r->date->format('Y-m-d')===substr($assignment->service_date,0,10)))
    $issues[]=['child_id'=>$assignment->child_id,'date'=>substr($assignment->service_date,0,10),'message'=>'送迎予定に対応する出欠記録がありません。'];
  }
  $period=BillingPeriod::where('facility_id',$facilityId)->where('year_month',$month)->first();
  $details=$period?$period->billingDetails()->with(['recipientCertificate.externalFacilities','child.guardians','billingDetailLines','dailyServiceRecords'])->get()->keyBy('child_id'):collect();
  $invoices=GuardianInvoice::where('facility_id',$facilityId)->where('year_month',$month)->get()->keyBy('child_id');
  $ids=$records->pluck('child_id')->merge($assignments->pluck('child_id'))->merge($cases->keys())->merge($details->keys())->merge($invoices->keys())->unique();
  $children=Child::where('facility_id',$facilityId)->whereIn('id',$ids)->with('recipientCertificates.externalFacilities')->get()
   ->sortBy(fn($c)=>[$c->name_kana?:$c->name,$c->id])->values();
  $external=ExternalFacility::where('facility_id',$facilityId)->orderBy('id')->get()->keyBy('id');
  $actual=$this->task($events,'actual','利用実績を確認して締める',$actualHash,['action'=>'actual','child_id'=>null],$legacyActualHash);
  $actual['can_record']=$records->isNotEmpty()&&!$issues&&now('Asia/Tokyo')->toDateString()>$end->toDateString();
  $actual['reason']=$records->isEmpty()?'利用実績がありません。':($issues?'未入力・不整合の実績があります。':(!$actual['can_record']?'利用月の翌月1日から締められます。':null));
  $actual['done']=$actual['done']&&$actual['can_record'];
  $listTasks=[];$resultTasks=[];$invoiceTasks=[];$roles=[];$proxyTasks=[];$actualChildren=[];
  foreach($children as $child){
   $childSource=$this->childSource($records,$assignments,$child->id,$calendar);
   $childHash=$this->hash($childSource);$case=$cases->get($child->id);
   $childIssues=array_values(array_filter($issues,fn($issue)=>(int)$issue['child_id']===$child->id));
   $closed=$case?->closed_hash!==null?hash_equals($case->closed_hash,$childHash):$actual['done'];
   $childActual=$actual;$childActual['done']=$closed&&!$childIssues;
   $actualChildren[$child->id]=['child_id'=>$child->id,'name'=>$child->name,'name_kana'=>$child->name_kana,'hash'=>$childHash,'snapshot'=>$childSource,
    'done'=>$childActual['done'],'issues'=>$childIssues,'case_revision'=>$case?->revision??0,
    'changed'=>$case?->closed_hash!==null&&!$closed,'closed_at'=>$case?->closed_at?->toIso8601String(),
    'reason'=>$this->changeReason($case?->closed_snapshot,$childSource)];
   $detail=$details->get($child->id);$invoice=$invoices->get($child->id);
   $serviceDate=$records->filter(fn($r)=>$r->child_id===$child->id&&$r->billing_target&&in_array($r->status,['attended','absent_notice'],true))->map(fn($r)=>$r->date->format('Y-m-d'))->min();
   $cert=\App\Services\RecipientCertificateSelection::forMonth($child->recipientCertificates,$month,$detail?->recipient_certificate_id,$serviceDate);
   $partiesSource=$cert?->externalFacilities->map(fn($e)=>[(int)$e->id,(string)$e->facility_number])->sortBy(fn($row)=>$row[0])->values()->all();
   $roleSource=[$cert?->only(['id','is_cap_management_target','is_free_of_charge','copayment_cap_monthly','cap_managing_facility_id','cap_managing_external_facility_id']),$partiesSource];
   $legacyRoleSource=[$cert?->getRawOriginal(),$cert?->externalFacilities->map(fn($e)=>[$e->id,$e->name,$e->facility_number])->all()];
   $legacyCurrentRoleSource=[$cert?->only(['id','is_cap_management_target','is_free_of_charge','copayment_cap_monthly','cap_managing_facility_id']),$partiesSource];
   $roleEvent=$events->get('role:'.$child->id);
   $override=$roleEvent&&(hash_equals($roleEvent->source_hash,$this->hash($roleSource))||hash_equals($roleEvent->source_hash,$this->hash($legacyRoleSource))||hash_equals($roleEvent->source_hash,$this->hash($legacyCurrentRoleSource)))&&($roleEvent->payload['done']??false)?$roleEvent->payload:null;
   $role=!$cert?'unknown':(!$cert->is_cap_management_target||$cert->is_free_of_charge||($cert->copayment_cap_monthly!==null&&(int)$cert->copayment_cap_monthly===0)?'none':($override['role']??($cert->cap_managing_facility_id===$facilityId?'self':($cert->cap_managing_external_facility_id?'other':'unknown'))));
   $manager=$role==='other'?$external->get((int)($override['manager_id']??$cert?->cap_managing_external_facility_id??0)):null;
   if($role==='other'&&!$manager)$role='unknown';
   $parties=$cert?->externalFacilities->filter(fn($e)=>$external->has($e->id))->values()??collect();
   $claiming=$detail!==null||$invoice!==null||$records->contains(fn($r)=>$r->child_id===$child->id&&$r->billing_target&&in_array($r->status,['attended','absent_notice'],true));
   if(!$claiming)$role='none';
   $roleInfo=['certificate_suffix'=>$cert?->certificate_number?mb_substr((string)$cert->certificate_number,-4):null,'no_claim'=>!$claiming,'child_id'=>$child->id,'name'=>$child->name,'role'=>$role,'manager_id'=>$manager?->id,'token'=>$this->hash($roleSource),'certificate_id'=>$cert?->id,'configured_event'=>$override!==null,'default_saved'=>$role==='none'||($role==='self'&&$cert?->cap_managing_facility_id===$facilityId)||($role==='other'&&(int)$cert?->cap_managing_external_facility_id===(int)$manager?->id),
    'calculation'=>$detail?['detail_id'=>$detail->id,'total_amount'=>(int)$detail->total_amount,'copayment_before_cap'=>(int)$detail->copayment_amount,'monthly_cap'=>(int)$detail->copayment_cap]:null];$roles[]=$roleInfo;
   $base=[$childHash,$child->id,$role,$manager?->only(['id','facility_number']),$roleSource,
    $cert?->only(['certificate_number','service_type','valid_from','valid_to','copayment_rate'])];
   $amountSource=$detail?->only(['id','total_units','total_amount','copayment_amount','copayment_cap']);
   $base[]=$amountSource;
   $legacyBase=[$legacyActualHash,$child->id,$role,$manager?->only(['id','facility_number']),[$cert?->only(['id','is_cap_management_target','is_free_of_charge','copayment_cap_monthly','cap_managing_facility_id']),$partiesSource],$cert?->only(['certificate_number','service_type','valid_from','valid_to','copayment_rate']),$amountSource];
   $extra=['child_id'=>$child->id,'name'=>$child->name,'role'=>$role,'source_checks'=>[
    '実績・送迎予定'=>['hash'=>$childHash,'updated_at'=>$records->where('child_id',$child->id)->max('updated_at')?->toIso8601String()],
    '受給者証・上限管理先'=>['hash'=>$this->hash([$roleSource,$cert?->only(['certificate_number','service_type','valid_from','valid_to','copayment_rate'])]),'updated_at'=>$cert?->updated_at?->toIso8601String()],
    '請求明細'=>['hash'=>$this->hash($amountSource),'updated_at'=>$detail?->updated_at?->toIso8601String()],
   ]];
   if($role==='unknown'){
    $listTasks[]=$extra+['key'=>'setup:'.$child->id,'label'=>'受給者証と管理事業所を確認','done'=>false,'stale'=>false,'can_record'=>false,'reason'=>'児童ごとの管理役割を設定してください。','token'=>$this->hash($base),'action'=>'setup'];
   }elseif($role==='self'){
    foreach($parties as $party){
     $task=$this->task($events,'list:'.$child->id.':'.$party->id,'利用者負担額一覧表を受領済みとして記録',[$base,$party->only(['id','name','facility_number'])],$extra+['action'=>'list_received','party_id'=>$party->id,'party_name'=>$party->name,'waiting'=>true],[$legacyBase,$party->only(['id','name','facility_number'])]);
     $task['can_record']=$childActual['done']&&$detail!==null;$task['reason']=!$childActual['done']?'利用実績を締めてください。':(!$detail?'月次請求を計算してください。':null);
     if(($events->get($task['key'])?->payload['waived']??false)&&$task['done'])$task['label']='一覧表の提出不要を通知済み';
     $listTasks[]=$task;
    }
   }elseif($role==='other'){
    $task=$this->task($events,'list:'.$child->id.':'.$manager->id,'利用者負担額一覧表を送付済みとして記録',$base,$extra+['action'=>'list_sent','party_id'=>$manager->id,'party_name'=>$manager->name],$legacyBase);
    $task['can_record']=$childActual['done']&&$detail!==null;$task['reason']=!$childActual['done']?'利用実績を締めてください。':(!$detail?'月次請求を計算してください。':null);if(($events->get($task['key'])?->payload['waived']??false)&&$task['done'])$task['label']='一覧表提出不要の連絡を受領済み';$listTasks[]=$task;
   }
   $childLists=array_values(array_filter($listTasks,fn($t)=>$t['child_id']===$child->id));
   $listsReady=!array_filter($childLists,fn($t)=>!$t['done']);
   $management=$role==='self'?CopaymentCapManagement::where('managing_facility_id',$facilityId)->where('child_id',$child->id)->where('year_month',$month)->with('details')->first():null;
   $managed=$management?->details->first(fn($d)=>$d->facility_id===$facilityId);
   $allocationCurrent=$managed&&$detail&&(int)$managed->total_amount===(int)$detail->total_amount&&(int)$managed->copayment_amount===(int)$detail->copayment_amount&&(int)$management->cap_amount===(int)$detail->copayment_cap;
   $resultSource=[$base,array_map(fn($t)=>[$t['key'],$t['done'],$t['token']],$childLists),
    $management?->only(['management_result','cap_amount']),$management?->details->map(fn($d)=>$d->only(['billable_facility_id','billable_facility_type','total_amount','copayment_amount','adjusted_amount']))->all(),
    $detail?->only(['cap_management_result_code','cap_managing_facility_code','cap_result_amount','copayment_cap_applied','insurance_amount'])];
   $legacyResultSource=[$legacyBase,array_map(fn($t)=>[$t['key'],$t['done'],$t['legacy_token']??$t['token']],$childLists),
    $management?->only(['id','management_result','cap_amount']),$management?->details->map(fn($d)=>$d->only(['id','billable_facility_id','total_amount','copayment_amount','adjusted_amount']))->all(),
    $detail?->only(['cap_management_result_code','cap_managing_facility_code','cap_result_amount','copayment_cap_applied','insurance_amount'])];
   if(in_array($role,['self','other'],true)){
    $task=$this->task($events,'result:'.$child->id,$role==='self'?'管理結果を確認して請求へ反映':'管理結果票を受領し、請求へ反映',$resultSource,$extra+['action'=>$role==='self'?'result_self':'result_other','party_id'=>$manager?->id,'party_name'=>$manager?->name,'waiting'=>$role==='other',
     'amount'=>$role==='self'?$managed?->adjusted_amount:$detail?->cap_result_amount,'result_code'=>$role==='self'?$management?->management_result:$detail?->cap_management_result_code,'manager_code'=>$role==='self'?$facility->facility_code:$manager?->facility_number],$legacyResultSource);
    $task['can_record']=$childActual['done']&&$listsReady&&$detail!==null&&($role==='other'||$allocationCurrent);
    $task['reason']=!$childActual['done']?'利用実績を締めてください。':(!$listsReady?'一覧表のやり取りを完了してください。':(!$detail?'月次請求を計算してください。':($role==='self'&&!$allocationCurrent?'上限管理の金額を再確認してください。確定済みなら上限管理の明細で確定を戻して再計算してください。':null)));
    $resultTasks[]=$task;
    if($role==='self')foreach($parties as $party){
     $sent=$this->task($events,'result_sent:'.$child->id.':'.$party->id,'管理結果票を送付済みとして記録',[$resultSource,$task['done'],$party->only(['id','name','facility_number'])],$extra+['action'=>'result_sent','management_id'=>$management?->id,'party_id'=>$party->id,'party_name'=>$party->name],[$legacyResultSource,$task['done'],$party->only(['id','name','facility_number'])]);
     $sent['can_record']=$task['done'];$sent['reason']=$task['done']?null:'管理結果を請求へ反映してください。';$resultTasks[]=$sent;
    }
   }
   $invoiceSource=[$base,$detail?->only(['id','copayment_cap_applied','insurance_amount','cap_result_amount']),$invoice?->only(['id','guardian_id','copayment_amount','other_charges','total_amount','due_date','notes']),$child->guardians->map(fn($g)=>$g->only(['id','name']))->all()];
   $legacyInvoiceSource=$invoiceSource;$legacyInvoiceSource[0]=$legacyBase;
   $delivered=$this->task($events,'invoice:'.$child->id,'保護者へ請求書を配布済みとして記録',$invoiceSource,$extra+['action'=>'invoice_delivered','amount'=>$invoice?->total_amount,'payment_status'=>$invoice?->payment_status,'paid_amount'=>$invoice?->paid_amount],$legacyInvoiceSource);
   $childResults=array_filter($resultTasks,fn($t)=>$t['child_id']===$child->id);
   $delivered['can_record']=$childActual['done']&&$listsReady&&!array_filter($childResults,fn($t)=>!$t['done'])&&$role!=='unknown'&&$invoice!==null&&$detail!==null&&BillingClaimScope::locked($facilityId,$month,$child->id);
   $delivered['reason']=!$childActual['done']?'利用実績を締めてください。':(!$listsReady||array_filter($childResults,fn($t)=>!$t['done'])?'上限管理の結果を確認してください。':(!$invoice?'利用者請求で請求書を生成してください。':(!$period?->isLocked()?'請求金額を確定してください。':null)));
   if($checkBilling&&$delivered['can_record']){
    try{app(BillingCompletenessGuard::class)->assertInvoice($invoice);}catch(ValidationException $e){$delivered['can_record']=false;$delivered['done']=false;$delivered['reason']=collect($e->errors())->flatten()->first();}
   }
   if($detail||$invoice)$invoiceTasks[]=$delivered;
   if($detail||$invoice)$proxyTasks[]=$this->task($events,'proxy:'.$child->id,'代理受領通知書を保護者へ配布済みとして記録',($case?->grant_date?[$invoiceSource,$case->only(['grant_amount','grant_date'])]:[$invoiceSource,$events->get('grant')?->source_hash,$events->get('grant')?->payload]),$extra+['action'=>'proxy_delivered'],[$legacyInvoiceSource,$events->get('grant')?->source_hash,$events->get('grant')?->payload]);
  }
  $exports=$period?BillingExport::where('billing_period_id',$period->id)->where('facility_id',$facilityId)->where('kind','bundle')->orderByDesc('id')->get():collect();
  $submitted=$exports->firstWhere('is_submitted',true);
  $claimSource=[$actualHash,$details->map(fn($d)=>$d->getRawOriginal())->all(),$submitted?->only(['id','file_name','file_size','submitted_at']),array_map(fn($t)=>[$t['key'],$t['done'],$t['token']],array_merge($listTasks,$resultTasks))];
  $legacyClaimSource=$claimSource;$legacyClaimSource[3]=array_map(fn($t)=>[$t['key'],$t['done'],$t['legacy_token']??$t['token']],array_merge($listTasks,$resultTasks));
  $accepted=$this->task($events,'acceptance','国保連の受付結果を確認して記録',$claimSource,['action'=>'acceptance','child_id'=>null],$legacyClaimSource);
  $upstream=$actual['done']&&!array_filter(array_merge($listTasks,$resultTasks),fn($t)=>!$t['done']);
  $accepted['can_record']=$upstream&&$submitted!==null;
  $receipt=$events->get('acceptance');
  if($receipt&&hash_equals($receipt->source_hash,$accepted['token'])&&($receipt->payload['receipt_status']??null)==='rejected')$accepted['rejected']=true;
  $accepted['reason']=!$upstream?'実績確認・上限管理を完了してください。':(!$submitted?'提出用データを出力し、外部で送信後に送信済みを記録してください。':null);
  $billingError=null;
  if($checkBilling&&$period){try{app(BillingCompletenessGuard::class)->assertPeriod($period);}catch(ValidationException $e){$billingError=collect($e->errors())->flatten()->first();$accepted['can_record']=false;$accepted['done']=false;$accepted['reason']=$billingError;}}
  $grant=$this->task($events,'grant','国保連からの入金を確認して記録',[$period?->only(['id','payment_decided_at','payment_decided_amount','payment_difference_note']),$submitted?->id],['action'=>'grant','child_id'=>null,'amount'=>$period?->payment_decided_amount]);
  $grant['can_record']=$period?->payment_decided_at!==null&&$period?->payment_decided_amount!==null&&$submitted!==null;
  $grant['reason']=$grant['can_record']?null:'支払決定額と日付を記録し、実際の入金を確認してください。';
  foreach($proxyTasks as &$proxy){
   $id=$proxy['child_id'];$case=$cases->get($id);$detail=$details->get($id);
   $received=$case?->grant_date!==null?($detail&&(int)$case->grant_amount===(int)$detail->insurance_amount):$grant['done'];
   $ready=($actualChildren[$id]['done']??false)&&!array_filter(array_merge($listTasks,$resultTasks),fn($t)=>$t['child_id']===$id&&!$t['done']);
   $proxy['can_record']=$received&&$ready;$proxy['reason']=$received?($ready?null:'この児童の実績・上限管理を確認してください。'):'国保連からの実際の入金と請求額の一致を確認してください。';$proxy['done']=$proxy['done']&&$received;
  }unset($proxy);
  return ['month'=>$month,'claim_month'=>$next->format('Y-m'),'revision'=>$revision,'adopted'=>$events->isNotEmpty(),'period_id'=>$period?->id,'period_status'=>$period?->status,
   'actual_children'=>array_values($actualChildren),'actual_issues'=>$issues,'actual_records'=>$records->count(),'roles'=>$roles,'external_facilities'=>$external->values()->map(fn($e)=>$e->only(['id','name','facility_number']))->all(),
   'steps'=>[$this->step(1,'利用実績を締める',$next->copy()->day(2)->toDateString(),[$actual]),
    $this->step(2,'利用者負担額一覧表のやり取り',$next->copy()->day(config('billing_workflow.list_day'))->toDateString(),$listTasks),
    $this->step(3,'上限管理の結果を確定する',$next->copy()->day(config('billing_workflow.result_day'))->toDateString(),$resultTasks),
    $this->step(4,'国保連へ請求する',$next->copy()->day(config('billing_workflow.submission_day'))->toDateString(),($details->isNotEmpty()||$records->contains(fn($r)=>$r->billing_target&&in_array($r->status,['attended','absent_notice'],true)))?[$accepted]:[]),
    $this->step(5,'保護者へ請求する',null,$invoiceTasks)],
   'later'=>['grant'=>$grant,'proxy'=>$proxyTasks,'unpaid'=>$invoices->filter(fn($i)=>!$i->isPaid())->count()],
   'billing_error'=>$billingError];
 }
 public function assertUpstream(int $facility,string $month,?int $child=null,?array $selected=null):void {
  if(!config('billing_workflow.required',true))return;
  $overview=$this->overview($facility,$month,false);$cases=BillingClaimScope::cases($facility,$month);
  $ids=$child!==null?[$child]:($selected??array_column($overview['actual_children'],'child_id'));
  foreach($ids as $id){
   if($cases->get($id)?->on_hold){if($child!==null)$this->billingFail('この児童は月遅れの保留中です。請求ボードで再開してください。');continue;}
   if(BillingClaimScope::locked($facility,$month,(int)$id))continue; // Already approved evidence remains fixed; financial integrity is still checked by the output guard.
   $actual=collect($overview['actual_children'])->firstWhere('child_id',$id);
   if(!$actual||!$actual['done'])$this->billingFail(($actual['name']??'児童ID '.$id).'：利用実績を確認して締めてください。');
   foreach(array_slice($overview['steps'],1,2) as $step)foreach($step['tasks'] as $task){
    if($task['child_id']===$id&&!$task['done'])$this->billingFail(($task['name']??'').'：'.$task['label'].'が未完了です。請求ボードの該当行で確認してください。');
   }
  }
 }
 public function childSource($records,$assignments,int $child,$calendar=null):array {
  return [$records->where('child_id',$child)->map(function($r)use($calendar){$row=$r->only(['id','child_id','date','status','check_in_time','check_out_time','pickup_done','dropoff_done','billing_target','billing_context','is_school_day','service_type']);$row['date']=$r->date->format('Y-m-d');$day=$calendar?->get($r->child_id.'|'.$row['date']);$row['school_day']=$day?(bool)$day->is_school_day:null;return $row;})->values()->all(),
   $assignments->where('child_id',$child)->map(fn($a)=>[(int)$a->child_id,$a->service_date])->unique()->values()->all()];
 }
 private function changeReason(?array $before,array $after):?string {
  if(!$before||$before===$after)return null;
  $old=collect($before[0]??[])->keyBy('id');
  foreach($after[0] as $row)if(($old->get($row['id'])??null)!==$row){$date=substr((string)$row['date'],0,10);return $date.'の出欠・時刻・請求条件が変更されたため再確認が必要です。';}
  return '出欠記録または送迎予定が追加・削除されたため再確認が必要です。';
 }
 public function canNotifyGrant(int $facility,string $month,?int $child=null):bool {
  if($child!==null){$case=BillingClaimScope::cases($facility,$month)->get($child);if($case?->grant_date!==null){$detail=BillingDetail::where('child_id',$child)->whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facility)->where('year_month',$month))->first();return $detail&&(int)$case->grant_amount===(int)$detail->insurance_amount;}}
  return !config('billing_workflow.required',true)||$this->overview($facility,$month,false)['later']['grant']['done'];
 }
 private function billingFail(string $message):never {throw ValidationException::withMessages(['billing'=>$message]);}
 private function fail(string $message):never {throw ValidationException::withMessages(['workflow'=>$message]);}
 public function upgradeValidEvidence(int $facilityId,string $month):void {
  if(!Schema::hasTable('billing_workflow_events'))return;
  $overview=$this->overview($facilityId,$month,false);$latest=$this->latest($facilityId,$month);
  $rows=collect($overview['steps'])->flatMap(fn($s)=>$s['tasks'])->merge([$overview['later']['grant']])->merge($overview['later']['proxy']);
  foreach($overview['roles'] as $role)if($role['configured_event'])$rows->push(['key'=>'role:'.$role['child_id'],'token'=>$role['token'],'done'=>true]);
  foreach($rows as $row){
   $event=$latest->get($row['key']);
   if(!$event||!($row['done']??false)||!($event->payload['done']??false)||hash_equals($event->source_hash,$row['token']))continue;
   $payload=$event->payload;$payload['signature_upgraded_from']=$event->id;
   $migrated=BillingWorkflowEvent::create(['facility_id'=>$facilityId,'year_month'=>$month,'event_key'=>$event->event_key,'child_id'=>$event->child_id,'actor_id'=>$event->actor_id,'source_hash'=>$row['token'],'payload'=>$payload]);
   \App\Models\AuditLog::record('billing.evidence_signature_upgraded',$migrated,['event_id'=>$event->id],['event_id'=>$migrated->id]);
  }
 }
 public function record(int $facilityId,string $month,array $input,int $actor):void {
  if(!Schema::hasTable('billing_workflow_events'))$this->fail('請求業務の準備が完了していません。更新後のマイグレーションを確認してください。');
  DB::transaction(function()use($facilityId,$month,$input,$actor){
   Facility::whereKey($facilityId)->lockForUpdate()->firstOrFail();
   $overview=$this->overview($facilityId,$month,false);
   if(isset($input['event_revision'])?(int)($this->latest($facilityId,$month)->get($input['key'])?->id??0)!==(int)$input['event_revision']:$overview['revision']!==(int)$input['revision'])$this->fail('別の担当者が更新しました。画面を再読み込みして確認してください。');
   $key=$input['key'];$undo=(bool)($input['undo']??false);$data=$input['data']??[];
   $payload=['done'=>!$undo,'recorded_at'=>now('Asia/Tokyo')->toIso8601String(),'reference'=>$data['reference']??null,'reason'=>$data['reason']??null,'date'=>$data['date']??null];
   if($undo&&empty($data['reason']))$this->fail('確認を取り消す理由を入力してください。');
   $child=null;
   if(str_starts_with($key,'role:')){
    $child=(int)substr($key,5);$role=collect($overview['roles'])->firstWhere('child_id',$child);
    if(!$role||!hash_equals($role['token'],$input['token']))$this->fail('受給者証の内容が変わりました。再読み込みしてください。');
    if(!$undo){
     if(!$role['certificate_id'])$this->fail('当月の有効な受給者証を確認してください。');
     $certificate=\App\Models\RecipientCertificate::findOrFail($role['certificate_id']);
     if(!$certificate->is_cap_management_target)$this->fail('上限管理対象の受給者証で設定してください。');
     if(!in_array($data['role']??null,['self','other'],true))$this->fail('管理する事業所を選択してください。');
     $manager=null;if($data['role']==='other')$manager=ExternalFacility::where('facility_id',$facilityId)->find((int)($data['manager_id']??0));
     if($data['role']==='other'&&!$manager)$this->fail('自事業所に登録された他社事業所を選んでください。');
     $payload+=['role'=>$data['role'],'manager_id'=>$manager?->id];
     if(($data['persist']??false)&&!BillingClaimScope::locked($facilityId,$month,$child)){
      $certificate->update(['cap_managing_facility_id'=>$data['role']==='self'?$facilityId:null,'cap_managing_external_facility_id'=>$manager?->id]);
      if($manager)$certificate->externalFacilities()->syncWithoutDetaching([$manager->id]);
      $role=$this->overview($facilityId,$month,false)['roles'];$role=collect($role)->firstWhere('child_id',$child);
     }
    }
    $hash=$role['token'];
   }else{
    $tasks=collect($overview['steps'])->flatMap(fn($step)=>$step['tasks'])->merge([$overview['later']['grant']])->merge($overview['later']['proxy']);
    $task=$tasks->firstWhere('key',$key);
    if(!$task||!hash_equals($task['token'],$input['token']))$this->fail('確認対象の内容が変わりました。画面を再読み込みしてください。');
    if(!$undo&&!$task['can_record'])$this->fail($task['reason']??'先の確認を完了してください。');
    $child=$task['child_id'];$action=$task['action'];
    if(!$undo){
     if(isset($data['date']))$this->pastDate($data['date']);
     if(($data['waived']??false)&&empty($data['reason']))$this->fail('一覧表が不要となる理由・確認した連絡を記録してください。');
     if($action==='list_received')$this->saveIncomingList($facilityId,$month,$task,$data);
     if(in_array($action,['result_self','result_other'],true))$payload+=$this->applyResult($facilityId,$month,$task,$data);
     if($action==='acceptance'){
      if(!in_array($data['receipt_status']??null,['accepted','rejected'],true))$this->fail('外部システムで確認した受付結果を選択してください。');
      $payload['receipt_status']=$data['receipt_status'];$payload['done']=$data['receipt_status']==='accepted';
     }
     if($action==='grant'){
      if(!isset($data['amount'])||(int)$data['amount']!==(int)$task['amount'])$this->fail('入金額と記録済みの支払決定額が一致しません。支払内容を確認してください。');
      $this->pastDate($data['date']??null);$payload+=['amount'=>(int)$data['amount'],'date'=>$data['date']];
     }
     if($action==='invoice_delivered'){
      $invoice=GuardianInvoice::where('facility_id',$facilityId)->where('year_month',$month)->where('child_id',$child)->sole();
      app(BillingCompletenessGuard::class)->assertInvoice($invoice);
     }
    }
    $fresh=$this->overview($facilityId,$month,false);
    $freshTasks=collect($fresh['steps'])->flatMap(fn($step)=>$step['tasks'])->merge([$fresh['later']['grant']])->merge($fresh['later']['proxy']);
    $freshTask=$freshTasks->firstWhere('key',$key);$hash=$freshTask['token'];
    if(!$undo&&isset($freshTask['source_checks']))$payload['source_checks']=$freshTask['source_checks'];
    if(in_array($action,['list_received','list_sent'],true))$payload['waived']=(bool)($data['waived']??false);
    if($action==='list_received')$payload+=['total_amount'=>$data['total_amount']??null,'copayment_amount'=>$data['copayment_amount']??null];
   }
   if($key==='actual'&&!$undo){foreach($overview['actual_children'] as $row){
    $case=\App\Models\BillingChildCase::firstOrNew(['facility_id'=>$facilityId,'child_id'=>$row['child_id'],'year_month'=>$month]);
    $case->fill(['closed_hash'=>$row['hash'],'closed_snapshot'=>$row['snapshot'],'closed_at'=>now(),'revision'=>(int)$case->revision+1])->save();
   }}
   BillingWorkflowEvent::create(['facility_id'=>$facilityId,'year_month'=>$month,'event_key'=>$key,'child_id'=>$child,
    'actor_id'=>$actor,'source_hash'=>$hash,'payload'=>$payload]);
  });
 }
 private function detail(int $facility,string $month,int $child):BillingDetail {
  return BillingDetail::where('child_id',$child)->whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facility)->where('year_month',$month))->with('billingPeriod')->sole();
 }
 private function pastDate(mixed $date):void {
  if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!Carbon::hasFormat($date,'Y-m-d')||$date>now('Asia/Tokyo')->toDateString())$this->fail('実際に確認した日付を今日以前で入力してください。');
 }
 private function saveIncomingList(int $facility,string $month,array $task,array $data):void {
  if(!($data['waived']??false)&&(!isset($data['total_amount'],$data['copayment_amount'])||$data['copayment_amount']>$data['total_amount']))$this->fail('受け取った一覧表の総費用額と利用者負担額を確認してください。');
  $child=Child::where('facility_id',$facility)->findOrFail($task['child_id']);$bill=$this->detail($facility,$month,$child->id);
  if($data['waived']??false){
   if((int)$bill->copayment_cap<=0||(int)$bill->copayment_amount<(int)$bill->copayment_cap)$this->fail('自事業所だけで上限額に達していないため、一覧表の受領を確認してください。');
   if(!BillingClaimScope::locked($facility,$month,$child->id))app(CopaymentCapService::class)->calculateCap($child,$month,$facility,$facility);
   return;
  }
  $existing=CopaymentCapManagement::where('managing_facility_id',$facility)->where('child_id',$child->id)->where('year_month',$month)->with('details')->first();
  $line=$existing?->details->first(fn($d)=>$d->billable_facility_type===ExternalFacility::class&&$d->billable_facility_id===$task['party_id']);
  if(BillingClaimScope::locked($facility,$month,$child->id)){
   if(!$line||(int)$line->total_amount!==(int)$data['total_amount']||(int)$line->copayment_amount!==(int)$data['copayment_amount'])$this->fail('請求確定後の金額は変更できません。正式な訂正手続を確認してください。');
   return;
  }
  if($existing&&$existing->status==='confirmed')$existing->update(['status'=>'created','confirmed_at'=>null]);
  $management=app(CopaymentCapService::class)->calculateCap($child,$month,$facility,$facility);
  if(!$management||$management->managing_facility_id!==$facility)$this->fail('受給者証の上限管理事業所を自事業所として確認してください。');
  $line=$management->details()->where('billable_facility_type',ExternalFacility::class)->where('billable_facility_id',$task['party_id'])->first();
  if(!$line)$this->fail('受給者証の併用先事業所を確認してください。');
  $line->update(['total_amount'=>(int)$data['total_amount'],'copayment_amount'=>(int)$data['copayment_amount']]);
  app(CopaymentCapService::class)->calculateCap($child,$month,$facility,$facility);
 }
 private function applyResult(int $facility,string $month,array $task,array $data):array {
  $bill=$this->detail($facility,$month,$task['child_id']);app(BillingCompletenessGuard::class)->assertDetail($bill);
  if($task['action']==='result_self'){
   $management=CopaymentCapManagement::where('managing_facility_id',$facility)->where('child_id',$task['child_id'])->where('year_month',$month)->with('details')->sole();
   $line=$management->details->firstWhere('facility_id',$facility);
   if(!$line||(int)$line->total_amount!==(int)$bill->total_amount||(int)$line->copayment_amount!==(int)$bill->copayment_amount||(int)$management->cap_amount!==(int)$bill->copayment_cap)$this->fail('請求明細と上限管理の計算元が一致しません。上限管理の確定を戻して再計算してください。');
   $amount=$line?->adjusted_amount;$code=$management->management_result;$manager=Facility::findOrFail($facility)->facility_code;
  }else{
   $amount=$data['amount']??null;$code=$data['result_code']??null;
   $manager=ExternalFacility::where('facility_id',$facility)->findOrFail($task['party_id'])->facility_number;
  }
  if($amount===null||!in_array((string)$code,['1','2','3'],true)||!preg_match('/^\d{10}$/D',(string)$manager))$this->fail('管理結果の金額・結果区分・管理事業所番号（10桁）を確認してください。');
  $max=min((int)$bill->copayment_amount,max(0,(int)$bill->copayment_cap));
  if((int)$amount<0||(int)$amount>$max)$this->fail('管理後の負担額が自事業所の利用者負担額・上限額を超えています。');
  if($task['action']==='result_other'&&(((string)$code==='1'&&(int)$amount!==0)||((string)$code==='2'&&(int)$amount!==(int)$bill->copayment_amount)))$this->fail('管理結果区分と自事業所の負担額が一致しません。区分1は0円、区分2は調整前の負担額です。');
  $values=['cap_management_result_code'=>(string)$code,'cap_managing_facility_code'=>(string)$manager,'cap_result_amount'=>(int)$amount,
   'copayment_cap_applied'=>(int)$amount,'insurance_amount'=>(int)$bill->total_amount-(int)$amount];
  if(BillingClaimScope::locked($facility,$month,$task['child_id'])){
   foreach($values as $field=>$value)if((string)$bill->$field!==(string)$value)$this->fail('請求確定後の金額は変更できません。正式な訂正手続を確認してください。');
  }else {
   $paid=GuardianInvoice::where('facility_id',$facility)->where('child_id',$task['child_id'])->where('year_month',$month)->get()->contains(fn($i)=>(int)$i->paid_amount>0||in_array($i->payment_status,['paid','partial'],true));
   if($paid&&(int)$bill->copayment_cap_applied!==(int)$amount)$this->fail('入金記録のある請求の負担額は変更できません。訂正内容を確認してください。');
   $bill->update($values);
  }
  if(isset($management)&&$management->status!=='confirmed')$management->update(['status'=>'confirmed','confirmed_at'=>now()]);
  return ['amount'=>(int)$amount,'result_code'=>(string)$code,'manager_code'=>(string)$manager];
 }
}
