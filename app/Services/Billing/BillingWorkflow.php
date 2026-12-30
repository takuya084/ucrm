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
  return Schema::hasTable('billing_workflow_events') && BillingWorkflowEvent::where('facility_id',$facility)->where('year_month',$month)
   ->where('event_key','not like',PerformanceGuardianConfirmation::EVENT_PREFIX.'%')->exists();
 }
 private function latest(int $facility,string $month) {
  if(!Schema::hasTable('billing_workflow_events'))return collect();
  return BillingWorkflowEvent::where('facility_id',$facility)->where('year_month',$month)
   ->where('event_key','not like',PerformanceGuardianConfirmation::EVENT_PREFIX.'%')->orderBy('id')->get()->keyBy('event_key');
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
     $when=$check['updated_at']?\App\Services\Billing\BillingGuide::text('php_85229e53e3').Carbon::parse($check['updated_at'])->timezone('Asia/Tokyo')->format('n/j H:i').'）':'';
     $changes[]=$label.\App\Services\Billing\BillingGuide::text('php_efe0172f70').$when;
    }
   }
   $staleReason=$changes?implode('。',$changes).\App\Services\Billing\BillingGuide::text('php_4b30918bfa'):\App\Services\Billing\BillingGuide::text('php_24e87f916a');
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
  return $this->projectMonth($facilityId, $month, $checkBilling, false);
 }

 /** Read fresh closing evidence inside the calculation transaction, without building later tasks. */
 public function actualChildren(int $facilityId, string $month): array {
  return $this->projectMonth($facilityId, $month, false, true)['actual_children'];
 }

 /** Both inputs are scoped to the same facility, month and optional child. */
 public static function actualIssues(iterable $records, \Illuminate\Support\Collection $assignments): array {
  $issues=[];
  $recorded=[];
  foreach($records as $record){
   $recorded[$record->child_id][$record->date->format('Y-m-d')]=true;
   if($record->status==='attended'){
    if(self::timeProblems($record->only(['check_in_time','check_out_time'])))
     $issues[]=['record_id'=>$record->id,'child_id'=>$record->child_id,'date'=>$record->date->format('Y-m-d'),'code'=>'actual_time_unconfirmed','values'=>['date'=>$record->date->format('Y-m-d')],'message'=>IssueCatalog::message('actual_time_unconfirmed',['date'=>$record->date->format('Y-m-d')])];
   }
  }
  foreach($assignments->unique(fn($a)=>$a->child_id.'|'.$a->service_date) as $assignment){
   if(!isset($recorded[$assignment->child_id][substr($assignment->service_date,0,10)]))
    $issues[]=['child_id'=>$assignment->child_id,'date'=>substr($assignment->service_date,0,10),'code'=>'attendance_missing','values'=>['date'=>substr($assignment->service_date,0,10)],'message'=>IssueCatalog::message('attendance_missing',['date'=>substr($assignment->service_date,0,10)])];
  }
  return $issues;
 }

 private function projectMonth(int $facilityId, string $month, bool $checkBilling, bool $actualOnly): array {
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
  $issues=self::actualIssues($records,$assignments);
  $period=BillingPeriod::where('facility_id',$facilityId)->where('year_month',$month)->first();
  $details=$period?$period->billingDetails()->with(['recipientCertificate.externalFacilities','child.guardians','billingDetailLines','dailyServiceRecords'])->get()->keyBy('child_id'):collect();
  $invoices=GuardianInvoice::where('facility_id',$facilityId)->where('year_month',$month)->get()->keyBy('child_id');
  $ids=$records->pluck('child_id')->merge($assignments->pluck('child_id'))->merge($cases->keys())->merge($details->keys())->merge($invoices->keys())->unique();
  $children=Child::where('facility_id',$facilityId)->whereIn('id',$ids)->with(['recipientCertificates.externalFacilities','guardians'])->get()
   ->sortBy(fn($c)=>[$c->name_kana?:$c->name,$c->id])->values();
  $external=ExternalFacility::where('facility_id',$facilityId)->orderBy('id')->get()->keyBy('id');
  $actual=$this->task($events,'actual',\App\Services\Billing\BillingGuide::text('php_1f5dc294fb'),$actualHash,['action'=>'actual','child_id'=>null],$legacyActualHash);
  $actual['can_record']=$records->isNotEmpty()&&!$issues&&now('Asia/Tokyo')->toDateString()>$end->toDateString();
  $actual['reason']=$records->isEmpty()?\App\Services\Billing\BillingGuide::text('php_57c51e9bab'):($issues?\App\Services\Billing\BillingGuide::text('php_62994cdd41'):(!$actual['can_record']?\App\Services\Billing\BillingGuide::text('php_d5726675e7'):null));
  $actual['done']=$actual['done']&&$actual['can_record'];
  $listTasks=[];$resultTasks=[];$invoiceTasks=[];$roles=[];$proxyTasks=[];$actualChildren=[];
  $recordsByChild=$records->groupBy('child_id');
  $assignmentsByChild=$assignments->groupBy('child_id');
  $issuesByChild=collect($issues)->groupBy('child_id');
  foreach($children as $child){
   $childRecords=$recordsByChild->get($child->id,collect());
   $childSource=$this->childSource($childRecords,$assignmentsByChild->get($child->id,collect()),$child->id,$calendar);
   $childHash=$this->hash($childSource);$case=$cases->get($child->id);
   $childIssues=$issuesByChild->get($child->id,collect())->all();
   $closed=$case?->closed_hash!==null?hash_equals($case->closed_hash,$childHash):$actual['done'];
   $childActual=$actual;$childActual['done']=$closed&&!$childIssues;
   $actualChildren[$child->id]=['child_id'=>$child->id,'name'=>$child->name,'name_kana'=>$child->name_kana,'hash'=>$childHash,'snapshot'=>$childSource,
    'done'=>$childActual['done'],'issues'=>$childIssues,'case_revision'=>$case?->revision??0,
    'changed'=>$case?->closed_hash!==null&&!$closed,'closed_at'=>$case?->closed_at?->toIso8601String(),
    'reason'=>$this->changeReason($case?->closed_snapshot,$childSource)];
   if ($actualOnly) continue;
   $detail=$details->get($child->id);$invoice=$invoices->get($child->id);
   $serviceDate=$childRecords->filter(fn($r)=>$r->child_id===$child->id&&$r->billing_target&&in_array($r->status,['attended','absent_notice'],true))->map(fn($r)=>$r->date->format('Y-m-d'))->min();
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
    $listTasks[]=$extra+['key'=>'setup:'.$child->id,'label'=>\App\Services\Billing\BillingGuide::text('php_09b03c1e00'),'done'=>false,'stale'=>false,'can_record'=>false,'reason'=>\App\Services\Billing\BillingGuide::text('php_fcf980dea5'),'token'=>$this->hash($base),'action'=>'setup'];
   }elseif($role==='self'){
    foreach($parties as $party){
     $task=$this->task($events,'list:'.$child->id.':'.$party->id,\App\Services\Billing\BillingGuide::text('php_a8954f2a04'),[$base,$party->only(['id','name','facility_number'])],$extra+['action'=>'list_received','party_id'=>$party->id,'party_name'=>$party->name,'waiting'=>true],[$legacyBase,$party->only(['id','name','facility_number'])]);
     $task['can_record']=$childActual['done']&&$detail!==null;$task['reason']=!$childActual['done']?\App\Services\Billing\BillingGuide::text('php_92a8874008'):(!$detail?\App\Services\Billing\BillingGuide::text('php_9858bc7d9b'):null);
     if(($events->get($task['key'])?->payload['waived']??false)&&$task['done'])$task['label']=\App\Services\Billing\BillingGuide::text('php_c5a02c346b');
     $listTasks[]=$task;
    }
   }elseif($role==='other'){
    $task=$this->task($events,'list:'.$child->id.':'.$manager->id,\App\Services\Billing\BillingGuide::text('php_ce582e7f3e'),$base,$extra+['action'=>'list_sent','party_id'=>$manager->id,'party_name'=>$manager->name],$legacyBase);
    $task['can_record']=$childActual['done']&&$detail!==null;$task['reason']=!$childActual['done']?\App\Services\Billing\BillingGuide::text('php_92a8874008'):(!$detail?\App\Services\Billing\BillingGuide::text('php_9858bc7d9b'):null);if(($events->get($task['key'])?->payload['waived']??false)&&$task['done'])$task['label']=\App\Services\Billing\BillingGuide::text('php_f974d7d7b4');$listTasks[]=$task;
   }
   $childLists=array_values(array_filter($listTasks,fn($t)=>$t['child_id']===$child->id));
   $listsReady=!array_filter($childLists,fn($t)=>!$t['done']);
   $management=$role==='self'?CopaymentCapManagement::where('managing_facility_id',$facilityId)->where('child_id',$child->id)->where('year_month',$month)->with('details')->first():null;
   $managed=$management?->details->first(fn($d)=>$d->facility_id===$facilityId);
   $allocationIssue=$management&&$management->status!=='confirmed'&&!BillingClaimScope::locked($facilityId,$month,$child->id)
    ?app(CopaymentCapService::class)->allocationIssue($management):null;
   $allocationCurrent=$allocationIssue===null&&$managed&&$management->status!=='draft'&&$detail&&(int)$managed->total_amount===(int)$detail->total_amount&&(int)$managed->copayment_amount===(int)$detail->copayment_amount&&(int)$management->cap_amount===(int)$detail->copayment_cap;
   $resultSource=[$base,array_map(fn($t)=>[$t['key'],$t['done'],$t['token']],$childLists),
    $management?->only(['management_result','cap_amount']),$management?->details->map(fn($d)=>$d->only(['billable_facility_id','billable_facility_type','total_amount','copayment_amount','adjusted_amount']))->all(),
    $detail?->only(['cap_management_result_code','cap_managing_facility_code','cap_result_amount','copayment_cap_applied','insurance_amount'])];
   $legacyResultSource=[$legacyBase,array_map(fn($t)=>[$t['key'],$t['done'],$t['legacy_token']??$t['token']],$childLists),
    $management?->only(['id','management_result','cap_amount']),$management?->details->map(fn($d)=>$d->only(['id','billable_facility_id','total_amount','copayment_amount','adjusted_amount']))->all(),
    $detail?->only(['cap_management_result_code','cap_managing_facility_code','cap_result_amount','copayment_cap_applied','insurance_amount'])];
   if(in_array($role,['self','other'],true)){
    $task=$this->task($events,'result:'.$child->id,$role==='self'?\App\Services\Billing\BillingGuide::text('php_c6e0c4171b'):\App\Services\Billing\BillingGuide::text('php_72fff8c389'),$resultSource,$extra+['action'=>$role==='self'?'result_self':'result_other','party_id'=>$manager?->id,'party_name'=>$manager?->name,'waiting'=>$role==='other',
     'amount'=>$role==='self'?$managed?->adjusted_amount:$detail?->cap_result_amount,'result_code'=>$role==='self'?$management?->management_result:$detail?->cap_management_result_code,'manager_code'=>$role==='self'?$facility->facility_code:$manager?->facility_number],$legacyResultSource);
    $task['can_record']=$childActual['done']&&$listsReady&&$detail!==null&&($role==='other'||$allocationCurrent);
    $task['reason']=!$childActual['done']?\App\Services\Billing\BillingGuide::text('php_92a8874008'):(!$listsReady?\App\Services\Billing\BillingGuide::text('php_ef38f56368'):(!$detail?\App\Services\Billing\BillingGuide::text('php_9858bc7d9b'):($role==='self'&&!$allocationCurrent?\App\Services\Billing\BillingGuide::text('php_e5f491cf80'):null)));
    if ($allocationIssue !== null && $childActual['done'] && $listsReady && $detail) {
     $task['done']=false;
     $task['reason']=IssueCatalog::message($allocationIssue);
     $task['allocation_issue']=$allocationIssue;
    }
    $resultTasks[]=$task;
    if($role==='self')foreach($parties as $party){
     $sent=$this->task($events,'result_sent:'.$child->id.':'.$party->id,\App\Services\Billing\BillingGuide::text('php_9463d21553'),[$resultSource,$task['done'],$party->only(['id','name','facility_number'])],$extra+['action'=>'result_sent','management_id'=>$management?->id,'party_id'=>$party->id,'party_name'=>$party->name],[$legacyResultSource,$task['done'],$party->only(['id','name','facility_number'])]);
     $sent['can_record']=$task['done'];$sent['reason']=$task['done']?null:\App\Services\Billing\BillingGuide::text('php_244f549299');$resultTasks[]=$sent;
    }
   }
   $invoiceSource=[$base,$detail?->only(['id','copayment_cap_applied','insurance_amount','cap_result_amount']),$invoice?->only(['id','guardian_id','copayment_amount','other_charges','total_amount','due_date','notes']),$child->guardians->map(fn($g)=>$g->only(['id','name']))->all()];
   $legacyInvoiceSource=$invoiceSource;$legacyInvoiceSource[0]=$legacyBase;
   $delivered=$this->task($events,'invoice:'.$child->id,\App\Services\Billing\BillingGuide::text('php_e16994465e'),$invoiceSource,$extra+['action'=>'invoice_delivered','amount'=>$invoice?->total_amount,'payment_status'=>$invoice?->payment_status,'paid_amount'=>$invoice?->paid_amount],$legacyInvoiceSource);
   $childResults=array_filter($resultTasks,fn($t)=>$t['child_id']===$child->id);
   $delivered['can_record']=$childActual['done']&&$listsReady&&!array_filter($childResults,fn($t)=>!$t['done'])&&$role!=='unknown'&&$invoice!==null&&$detail!==null&&BillingClaimScope::locked($facilityId,$month,$child->id);
   $delivered['reason']=!$childActual['done']?\App\Services\Billing\BillingGuide::text('php_92a8874008'):(!$listsReady||array_filter($childResults,fn($t)=>!$t['done'])?\App\Services\Billing\BillingGuide::text('php_ec8a8b10f3'):(!$invoice?\App\Services\Billing\BillingGuide::text('php_d80bb171db'):(!$period?->isLocked()?\App\Services\Billing\BillingGuide::text('php_59a672c8c7'):null)));
   if($checkBilling&&$delivered['can_record']){
    try{app(BillingCompletenessGuard::class)->assertInvoice($invoice);}catch(ValidationException $e){$delivered['can_record']=false;$delivered['done']=false;$delivered['reason']=collect($e->errors())->flatten()->first();}
   }
   if($detail||$invoice)$invoiceTasks[]=$delivered;
   if($detail||$invoice)$proxyTasks[]=$this->task($events,'proxy:'.$child->id,\App\Services\Billing\BillingGuide::text('php_7ea6f578a2'),($case?->grant_date?[$invoiceSource,$case->only(['grant_amount','grant_date'])]:[$invoiceSource,$events->get('grant')?->source_hash,$events->get('grant')?->payload]),$extra+['action'=>'proxy_delivered'],[$legacyInvoiceSource,$events->get('grant')?->source_hash,$events->get('grant')?->payload]);
  }
  if ($actualOnly) return ['actual_children'=>array_values($actualChildren)];
  $exports=$period?BillingExport::where('billing_period_id',$period->id)->where('facility_id',$facilityId)->where('kind','bundle')->orderByDesc('id')->get():collect();
  $submitted=$exports->firstWhere('is_submitted',true);
  $claimSource=[$actualHash,$details->map(fn($d)=>$d->getRawOriginal())->all(),$submitted?->only(['id','file_name','file_size','submitted_at']),array_map(fn($t)=>[$t['key'],$t['done'],$t['token']],array_merge($listTasks,$resultTasks))];
  $legacyClaimSource=$claimSource;$legacyClaimSource[3]=array_map(fn($t)=>[$t['key'],$t['done'],$t['legacy_token']??$t['token']],array_merge($listTasks,$resultTasks));
  $accepted=$this->task($events,'acceptance',\App\Services\Billing\BillingGuide::text('php_5cdc0f02a1'),$claimSource,['action'=>'acceptance','child_id'=>null],$legacyClaimSource);
  $upstream=$actual['done']&&!array_filter(array_merge($listTasks,$resultTasks),fn($t)=>!$t['done']);
  $accepted['can_record']=$upstream&&$submitted!==null;
  $receipt=$events->get('acceptance');
  if($receipt&&hash_equals($receipt->source_hash,$accepted['token'])&&($receipt->payload['receipt_status']??null)==='rejected')$accepted['rejected']=true;
  $accepted['reason']=!$upstream?\App\Services\Billing\BillingGuide::text('php_e7a6f9fd92'):(!$submitted?\App\Services\Billing\BillingGuide::text('php_bb2392c2fd'):null);
  $billingError=null;
  if($checkBilling&&$period){try{app(BillingCompletenessGuard::class)->assertPeriod($period);}catch(ValidationException $e){$billingError=collect($e->errors())->flatten()->first();$accepted['can_record']=false;$accepted['done']=false;$accepted['reason']=$billingError;}}
  $grant=$this->task($events,'grant',\App\Services\Billing\BillingGuide::text('php_5e9a1012d2'),[$period?->only(['id','payment_decided_at','payment_decided_amount','payment_difference_note']),$submitted?->id],['action'=>'grant','child_id'=>null,'amount'=>$period?->payment_decided_amount]);
  $grant['can_record']=$period?->payment_decided_at!==null&&$period?->payment_decided_amount!==null&&$submitted!==null;
  $grant['reason']=$grant['can_record']?null:\App\Services\Billing\BillingGuide::text('php_e55107a673');
  foreach($proxyTasks as &$proxy){
   $id=$proxy['child_id'];$case=$cases->get($id);$detail=$details->get($id);
   $received=$case?->grant_date!==null?($detail&&(int)$case->grant_amount===(int)$detail->insurance_amount):$grant['done'];
   $ready=($actualChildren[$id]['done']??false)&&!array_filter(array_merge($listTasks,$resultTasks),fn($t)=>$t['child_id']===$id&&!$t['done']);
   $proxy['can_record']=$received&&$ready;$proxy['reason']=$received?($ready?null:\App\Services\Billing\BillingGuide::text('php_609e3a6abc')):\App\Services\Billing\BillingGuide::text('php_fe204d0941');$proxy['done']=$proxy['done']&&$received;
  }unset($proxy);
  return ['month'=>$month,'claim_month'=>$next->format('Y-m'),'revision'=>$revision,'adopted'=>$events->isNotEmpty(),'period_id'=>$period?->id,'period_status'=>$period?->status,
   'actual_children'=>array_values($actualChildren),'actual_issues'=>$issues,'actual_records'=>$records->count(),'roles'=>$roles,'external_facilities'=>$external->values()->map(fn($e)=>$e->only(['id','name','facility_number']))->all(),
   'steps'=>[$this->step(1,\App\Services\Billing\BillingGuide::text('php_a4da190595'),$next->copy()->day(2)->toDateString(),[$actual]),
    $this->step(2,\App\Services\Billing\BillingGuide::text('php_1d2fa84454'),$next->copy()->day(config('billing_workflow.list_day'))->toDateString(),$listTasks),
    $this->step(3,\App\Services\Billing\BillingGuide::text('php_a9f3c59bf0'),$next->copy()->day(config('billing_workflow.result_day'))->toDateString(),$resultTasks),
    $this->step(4,\App\Services\Billing\BillingGuide::text('php_3e3342ccfe'),$next->copy()->day(config('billing_workflow.submission_day'))->toDateString(),($details->isNotEmpty()||$records->contains(fn($r)=>$r->billing_target&&in_array($r->status,['attended','absent_notice'],true)))?[$accepted]:[]),
    $this->step(5,\App\Services\Billing\BillingGuide::text('php_9bfcf0069f'),null,$invoiceTasks)],
   'later'=>['grant'=>$grant,'proxy'=>$proxyTasks,'unpaid'=>$invoices->filter(fn($i)=>!$i->isPaid())->count()],
   'billing_error'=>$billingError];
 }
 public function assertUpstream(int $facility,string $month,?int $child=null,?array $selected=null):void {
  if(!config('billing_workflow.required',true))return;
  $overview=$this->overview($facility,$month,false);$cases=BillingClaimScope::cases($facility,$month);
  $ids=$child!==null?[$child]:($selected??array_column($overview['actual_children'],'child_id'));
  foreach($ids as $id){
   if($cases->get($id)?->on_hold){if($child!==null)$this->billingFail('workflow_held');continue;}
   if(BillingClaimScope::locked($facility,$month,(int)$id))continue; // Already approved evidence remains fixed; financial integrity is still checked by the output guard.
   $actual=collect($overview['actual_children'])->firstWhere('child_id',$id);
   if(!$actual||!$actual['done'])$this->billingFail('workflow_actual_not_closed', ['value1'=>($actual['name']??\App\Services\Billing\BillingGuide::text('check_record'))]);
   foreach(array_slice($overview['steps'],1,2) as $step)foreach($step['tasks'] as $task){
    if($task['child_id']===$id&&!$task['done'])$this->billingFail('upstream_incomplete', ['value1'=>($task['name']??''), 'value2'=>$task['label']]);
   }
  }
 }
    public static function timeProblems(array $record): array
    {
        $fields = ['check_in_time'=>'来所', 'check_out_time'=>'退所'];
        $errors = [];
        foreach (['check_in_time','check_out_time'] as $field) {
            $value = $record[$field] ?? null;
            if (!$value) $errors[$field] = $fields[$field].'時刻が未入力';
            elseif (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $value)) {
                $errors[$field] = $fields[$field].'時刻の形式が不正';
            }
        }
        if (!$errors && strcmp(substr($record['check_out_time'],0,5), substr($record['check_in_time'],0,5)) <= 0) {
            $errors['check_out_time'] = '退所が来所以前。両方の時刻を原簿と照合';
        }
        return $errors;
    }

 public function childSource($records,$assignments,int $child,$calendar=null):array {
  return [$records->where('child_id',$child)->map(function($r)use($calendar){$row=$r->only(['id','child_id','date','status','check_in_time','check_out_time','pickup_done','dropoff_done','billing_target','billing_context','is_school_day','service_type']);$row['date']=$r->date->format('Y-m-d');$day=$calendar?->get($r->child_id.'|'.$row['date']);$row['school_day']=$day?(bool)$day->is_school_day:null;return $row;})->values()->all(),
   $assignments->where('child_id',$child)->map(fn($a)=>[(int)$a->child_id,$a->service_date])->unique()->values()->all()];
 }
 private function changeReason(?array $before,array $after):?string {
  if(!$before||$before===$after)return null;
  $old=collect($before[0]??[])->keyBy('id');
  foreach($after[0] as $row)if(($old->get($row['id'])??null)!==$row){$date=substr((string)$row['date'],0,10);return $date.\App\Services\Billing\BillingGuide::text('php_e923aa802d');}
  return \App\Services\Billing\BillingGuide::text('php_480f6bbe00');
 }
 public function canNotifyGrant(int $facility,string $month,?int $child=null):bool {
  if($child!==null){$case=BillingClaimScope::cases($facility,$month)->get($child);if($case?->grant_date!==null){$detail=BillingDetail::where('child_id',$child)->whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facility)->where('year_month',$month))->first();return $detail&&(int)$case->grant_amount===(int)$detail->insurance_amount;}}
  return !config('billing_workflow.required',true)||$this->overview($facility,$month,false)['later']['grant']['done'];
 }
 private function billingFail(string $code,array $values=[]):never {IssueCatalog::raise($code,$values,'billing');}
 private function fail(string $code,array $values=[]):never {IssueCatalog::raise($code,$values,'workflow');}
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
  if(!Schema::hasTable('billing_workflow_events'))$this->fail('workflow_upgrade_required');
  DB::transaction(function()use($facilityId,$month,$input,$actor){
   Facility::whereKey($facilityId)->lockForUpdate()->firstOrFail();
   $overview=$this->overview($facilityId,$month,false);
   if(isset($input['event_revision'])?(int)($this->latest($facilityId,$month)->get($input['key'])?->id??0)!==(int)$input['event_revision']:$overview['revision']!==(int)$input['revision'])$this->fail('concurrent_update');
   $key=$input['key'];$undo=(bool)($input['undo']??false);$data=$input['data']??[];
   $payload=['done'=>!$undo,'recorded_at'=>now('Asia/Tokyo')->toIso8601String(),'reference'=>$data['reference']??null,'reason'=>$data['reason']??null,'date'=>$data['date']??null];
   if($undo&&empty($data['reason']))$this->fail('undo_reason_required');
   $child=null;
   if(str_starts_with($key,'role:')){
    $child=(int)substr($key,5);$role=collect($overview['roles'])->firstWhere('child_id',$child);
    if(!$role||!hash_equals($role['token'],$input['token']))$this->fail('certificate_changed');
    if(!$undo){
     if(!$role['certificate_id'])$this->fail('certificate_missing');
     $certificate=\App\Models\RecipientCertificate::findOrFail($role['certificate_id']);
     if(!$certificate->is_cap_management_target)$this->fail('cap_not_target');
     if(!in_array($data['role']??null,['self','other'],true))$this->fail('cap_manager_required');
     $manager=null;if($data['role']==='other')$manager=ExternalFacility::where('facility_id',$facilityId)->find((int)($data['manager_id']??0));
     if($data['role']==='other'&&!$manager)$this->fail('external_facility_invalid');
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
    if(!$task||!hash_equals($task['token'],$input['token']))$this->fail('task_changed');
    if(!$undo&&!$task['can_record'])$this->fail($task['reason']??\App\Services\Billing\BillingGuide::text('php_915e63bdaa'));
    $child=$task['child_id'];$action=$task['action'];
    if(!$undo){
     if(isset($data['date']))$this->pastDate($data['date']);
     if(($data['waived']??false)&&empty($data['reason']))$this->fail('waiver_reason_required');
     if($action==='list_received')$this->saveIncomingList($facilityId,$month,$task,$data);
     if(in_array($action,['result_self','result_other'],true))$payload+=$this->applyResult($facilityId,$month,$task,$data,$overview['steps'][1]['tasks']);
     if($action==='acceptance'){
      if(!in_array($data['receipt_status']??null,['accepted','rejected'],true))$this->fail('receipt_result_required');
      $payload['receipt_status']=$data['receipt_status'];$payload['done']=$data['receipt_status']==='accepted';
     }
     if($action==='grant'){
      if(!isset($data['amount'])||(int)$data['amount']!==(int)$task['amount'])$this->fail('grant_amount_mismatch',['expected'=>$task['amount'],'actual'=>$data['amount']??null]);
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
  if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!Carbon::hasFormat($date,'Y-m-d')||$date>now('Asia/Tokyo')->toDateString())$this->fail('actual_date_invalid');
 }
 private function saveIncomingList(int $facility,string $month,array $task,array $data):void {
  if(!($data['waived']??false)&&(!isset($data['total_amount'],$data['copayment_amount'])||$data['copayment_amount']>$data['total_amount']))$this->fail('incoming_list_invalid');
  $child=Child::where('facility_id',$facility)->findOrFail($task['child_id']);$bill=$this->detail($facility,$month,$child->id);
  if($data['waived']??false){
   if((int)$bill->copayment_cap<=0||(int)$bill->copayment_amount<(int)$bill->copayment_cap)$this->fail('waiver_cap_not_reached');
   if(!BillingClaimScope::locked($facility,$month,$child->id))app(CopaymentCapService::class)->calculateCap($child,$month,$facility,$facility);
   return;
  }
  $existing=CopaymentCapManagement::where('managing_facility_id',$facility)->where('child_id',$child->id)->where('year_month',$month)->with('details')->first();
  $line=$existing?->details->first(fn($d)=>$d->billable_facility_type===ExternalFacility::class&&$d->billable_facility_id===$task['party_id']);
  if(BillingClaimScope::locked($facility,$month,$child->id)){
   if(!$line||(int)$line->total_amount!==(int)$data['total_amount']||(int)$line->copayment_amount!==(int)$data['copayment_amount'])$this->fail('cap_amount_locked');
   return;
  }
  if($existing&&$existing->status==='confirmed')$existing->update(['status'=>'created','confirmed_at'=>null]);
  $management=app(CopaymentCapService::class)->calculateCap($child,$month,$facility,$facility);
  if(!$management||$management->managing_facility_id!==$facility)$this->fail('cap_manager_not_self');
  $line=$management->details()->where('billable_facility_type',ExternalFacility::class)->where('billable_facility_id',$task['party_id'])->first();
  if(!$line)$this->fail('cap_partner_missing');
  $line->update(['total_amount'=>(int)$data['total_amount'],'copayment_amount'=>(int)$data['copayment_amount'],'amounts_recorded'=>true]);
  app(CopaymentCapService::class)->calculateCap($child,$month,$facility,$facility);
 }
 private function applyResult(int $facility,string $month,array $task,array $data,array $listTasks):array {
  $bill=$this->detail($facility,$month,$task['child_id']);app(BillingCompletenessGuard::class)->assertDetail($bill);
  if($task['action']==='result_self'){
   $management=CopaymentCapManagement::where('managing_facility_id',$facility)->where('child_id',$task['child_id'])->where('year_month',$month)->with('details')->sole();
   if ($management->status !== 'confirmed' && !BillingClaimScope::locked($facility,$month,$task['child_id'])) {
    $waivedPartyIds=collect($listTasks)
     ->filter(fn ($list) => $list['child_id'] === $task['child_id'] && $list['action'] === 'list_received' && $list['done'] && ($list['record']['waived'] ?? false))
     ->map(fn ($list) => (int) $list['party_id'])->all();
    $cap=app(CopaymentCapService::class);
    $cap->assertReadyForConfirmation($management,$waivedPartyIds);
    $cap->recomputeAllocation($management);
    $management->refresh()->load('details');
    $bill->refresh();
   }
   $line=$management->details->firstWhere('facility_id',$facility);
   if(!$line||(int)$line->total_amount!==(int)$bill->total_amount||(int)$line->copayment_amount!==(int)$bill->copayment_amount||(int)$management->cap_amount!==(int)$bill->copayment_cap)$this->fail('cap_source_changed');
   $amount=$line?->adjusted_amount;$code=$management->management_result;$manager=Facility::findOrFail($facility)->facility_code;
  }else{
   $amount=$data['amount']??null;$code=$data['result_code']??null;
   $manager=ExternalFacility::where('facility_id',$facility)->findOrFail($task['party_id'])->facility_number;
  }
  if($amount===null||!in_array((string)$code,['1','2','3'],true)||!preg_match('/^\d{10}$/D',(string)$manager))$this->fail('cap_result_invalid');
  $max=min((int)$bill->copayment_amount,max(0,(int)$bill->copayment_cap));
  if((int)$amount<0||(int)$amount>$max)$this->fail('cap_result_exceeds_limit',['actual'=>$amount,'limit'=>$max]);
  if($task['action']==='result_other'&&(((string)$code==='1'&&(int)$amount!==0)||((string)$code==='2'&&(int)$amount!==(int)$bill->copayment_amount)))$this->fail('cap_result_code_mismatch');
  $values=['cap_management_result_code'=>(string)$code,'cap_managing_facility_code'=>(string)$manager,'cap_result_amount'=>(int)$amount,
   'copayment_cap_applied'=>(int)$amount,'insurance_amount'=>(int)$bill->total_amount-(int)$amount];
  if(BillingClaimScope::locked($facility,$month,$task['child_id'])){
   foreach($values as $field=>$value)if((string)$bill->$field!==(string)$value)$this->fail('cap_amount_locked');
  }else {
   $paid=GuardianInvoice::where('facility_id',$facility)->where('child_id',$task['child_id'])->where('year_month',$month)->get()->contains(fn($i)=>(int)$i->paid_amount>0||in_array($i->payment_status,['paid','partial'],true));
   if($paid&&(int)$bill->copayment_cap_applied!==(int)$amount)$this->fail('cap_paid_amount_change');
   $bill->update($values);
  }
  if(isset($management)&&$management->status!=='confirmed')$management->update(['status'=>'confirmed','confirmed_at'=>now()]);
  return ['amount'=>(int)$amount,'result_code'=>(string)$code,'manager_code'=>(string)$manager];
 }
}
