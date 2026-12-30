<?php
namespace App\Services\Billing;

use App\Models\{AuditLog,BillingChildCase,BillingDetail,BillingExport,BillingPeriod,BillingWorkflowEvent,Child,ClaimReturn,ErrorClaim,Facility,GuardianInvoice};
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB,Schema};
use Illuminate\Validation\ValidationException;

/** One child / one service month. Progress is projected from evidence, documents and cash records. */
final class BillingBoard
{
 private array $catalog=[];
 public function __construct(private BillingWorkflow $workflow, private PerformanceGuardianConfirmation $guardianConfirmation, private TransportBillingReconciliation $transport){}
 private function fail(string $code,array $values=[]):never {IssueCatalog::raise($code,$values,'board');}
 public function state(int $facility,string $month):array {
  $this->catalog=[];
  $overview=$this->workflow->overview($facility,$month,false);$cases=BillingClaimScope::cases($facility,$month);
  $period=$overview['period_id']?BillingPeriod::findOrFail($overview['period_id']):null;
  $details=$period?->billingDetails()->with(['child.guardians','recipientCertificate'])->get()->keyBy('child_id')??collect();
  $invoices=GuardianInvoice::where('facility_id',$facility)->where('year_month',$month)->get()->keyBy('child_id');
  $correctionEvents=Schema::hasTable('guardian_invoice_correction_events')?\App\Models\GuardianInvoiceCorrectionEvent::where('facility_id',$facility)->whereIn('guardian_invoice_id',$invoices->pluck('id'))->orderBy('id')->get()->groupBy('guardian_invoice_id'):collect();
  $tasks=collect($overview['steps'])->slice(1,2)->flatMap(fn($s)=>$s['tasks']);
  $guardianRows=$this->guardianConfirmation->forMonth($facility,$month)->groupBy('child_id');
  $interoffice=app(InterofficeBillingReview::class)->forMonth($facility,$month,$overview);
  $office=Facility::findOrFail($facility);
  $extensionRows=app(ExtensionSupportReview::class)->forMonth($office,$month,period:$period)
   ->filter(fn($row)=>!$row['historical']&&$row['issues'])->groupBy('child_id');
  $extensionAlerts=$extensionRows->map->count();
  $transportRows=$this->transport->forMonth($office,$month,$period)->filter(fn($leg)=>$leg['alerts'])->groupBy('child_id');
  $transportAlerts=$transportRows->map->count();
  $reservation=app(ReservationAttendanceReview::class)->forMonth($office,$month,$overview);
  $reservationRows=collect($reservation['rows']);
  $reservationAlerts=$reservationRows->whereIn('status',ReservationAttendanceReview::ATTENTION)->countBy('child_id');
  $reservationBilling=$reservationRows->where('billing_review',true)->countBy('child_id');
  $reservationUnchecked=$reservationRows->whereIn('status',['not_checked','unavailable'])->countBy('child_id');
  $deliveries=collect($overview['steps'][4]['tasks'])->keyBy('child_id');$proxies=collect($overview['later']['proxy'])->keyBy('child_id');
  $events=Schema::hasTable('billing_workflow_events')?BillingWorkflowEvent::where('facility_id',$facility)->where('year_month',$month)->orderBy('id')->get()->keyBy('event_key'):collect();
  $resolved=ClaimReturn::where('facility_id',$facility)->where('year_month',$month)->where('status','resolved')->get(['id','child_id'])->groupBy('child_id');
  $returns=ClaimReturn::where('facility_id',$facility)->whereNotIn('status',['resolved'])->with('child:id,name')->get();
  $corrections=ErrorClaim::where('facility_id',$facility)->whereNotIn('status',['rejected'])->with('child:id,name')->get();
  $reduction = app(BillingReductionReview::class);$reductionReviews=[];
  $rows=[];$tomorrow=Carbon::createFromFormat('!Y-m',$month,'Asia/Tokyo')->addMonth();
  $closeAvailable=now('Asia/Tokyo')->toDateString()>=$tomorrow->toDateString();
  $closeNotice=BillingGuide::text('close_opens_on',['date'=>$tomorrow->format('Y年n月j日')]);
  foreach($overview['actual_children'] as $actual){
   $id=$actual['child_id'];$case=$cases->get($id);$detail=$details->get($id);$invoice=$invoices->get($id);
   $invoiceCorrection=$invoice&&$correctionEvents->has($invoice->id)?app(GuardianInvoiceCorrection::class)->state($facility,$invoice,$correctionEvents->get($invoice->id)):null;
   $role=collect($overview['roles'])->firstWhere('child_id',$id);$childTasks=$tasks->where('child_id',$id)->values()->all();
   $finalized=$detail&&$period?->isLocked()&&(!$case||$case->finalized_at!==null||in_array($detail->status,['confirmed','submitted','corrected'],true));
   $submitted=$case?->submitted_at!==null||($period&&in_array($period->status,['submitted','completed'],true)&&$case===null&&$detail!==null);
   if($finalized&&$case===null)$actual['done']=true; // Existing confirmed documents are already approved, not a new manual acknowledgement.
   $calculationHash=$this->calculationHash($facility,$month,$id,$actual['hash']);
   $calculated=$detail!==null&&($finalized||($case===null?true:($case->calculated_hash!==null&&hash_equals($case->calculated_hash,$calculationHash))));
   $professional = app(ProfessionalSupportBilling::class);
   $professionIssues = [];
   if (!$finalized && !BillingBoardPresentation::hasPayment($invoice)) {
    $professionalReview = $professional->assessMonth($facility,$month,$id);
    $professionIssues = $professionalReview['issues'];
    if ($detail) {
     $differences = $professional->differences($detail,$professionalReview['charges']);
     $professionIssues += $differences;
     if ($differences) $calculated = false;
    }
   }
   $error=$case?->error_hash===$calculationHash?$case?->last_error:null;
   $state='ready';$label=\App\Services\Billing\BillingGuide::text('php_0b3c06f14a');$action='prepare';$reason=null;$pending=null;
   if($case?->on_hold){$state='held';$label=\App\Services\Billing\BillingGuide::text('php_55662aa6df');$action='release';$reason=$case->hold_reason;}
   elseif($role['no_claim']??false){$state='no_claim';$label=\App\Services\Billing\BillingGuide::text('php_87a0f61bfb');$action=null;}
   elseif($actual['issues']){$state='actual_error';$label=\App\Services\Billing\BillingGuide::text('php_c37cb39f92');$action='review';$reason=$actual['issues'][0]['message'];}
   elseif(!$actual['done']){$state='actual';$label=$actual['changed']?\App\Services\Billing\BillingGuide::text('php_d8be75190b'):\App\Services\Billing\BillingGuide::text('php_a8713049ec');$action='close';$reason=$actual['reason'];}
   elseif($error){$state='calculation_error';$label=\App\Services\Billing\BillingGuide::text('php_4217608556');$action='calculate';$reason=$error;}
   elseif(!$calculated){$state='uncalculated';$label=\App\Services\Billing\BillingGuide::text('php_6f74b26e15');$action='calculate';}
   else {
    $pending=collect($childTasks)->first(fn($t)=>!$t['done']);
    if($pending&&!$finalized){$state='cap_wait';$label=($pending['waiting']??false)?\App\Services\Billing\BillingGuide::text('php_e585632c01'):\App\Services\Billing\BillingGuide::text('php_13cc69703f');$action='detail';$reason=isset($pending['allocation_issue'])?$pending['reason']:$pending['label'].(!empty($pending['party_name'])?'（'.$pending['party_name'].'）':'');}
    elseif($role['role']==='unknown'&&!$finalized){$state='certificate';$label=\App\Services\Billing\BillingGuide::text('php_3b111ade15');$action='detail';$reason=\App\Services\Billing\BillingGuide::text('php_2741baeb88');}
    elseif(!$finalized){
     try {
      $guard = app(BillingCompletenessGuard::class);
      if ($case === null) {
       $guard->assertDetail($detail);
      } else {
       $guard->assertBaseAggregation($detail);
       $guard->assertOtherDailyAdditions($detail);
       $guard->assertRateAdditions($detail);
       $guard->assertClaimAmounts($detail);
      }
     } catch (ValidationException $e) {
      $state='calculation_error';$label=BillingGuide::text('php_861c2ecbec');$action='calculate';$reason=IssueCatalog::pack($e);
     }
    }elseif(!$submitted){$state='prepared';$label=\App\Services\Billing\BillingGuide::text('php_6a13aa2fb9');$action='send';}
    elseif(($case?->receipt_status??null)==='rejected'){$state='rejected';$label=\App\Services\Billing\BillingGuide::text('php_dde860ac57');$action='correction';$reason=\App\Services\Billing\BillingGuide::text('php_6692b4cb86');}
    elseif(!$invoice){$state='submitted';$label=\App\Services\Billing\BillingGuide::text('php_1a90cbe84f');$action='invoice';}
    elseif(!($deliveries->get($id)['done']??false)){$state='invoice';$label=\App\Services\Billing\BillingGuide::text('php_c54a37af09');$action='deliver';}
    elseif(!($invoiceCorrection&&$invoiceCorrection['closed']&&$invoiceCorrection['balance']===0)&&!$invoice->isPaid()&&(int)$invoice->total_amount>0){$state='unpaid';$label=\App\Services\Billing\BillingGuide::text('php_eae00e805d');$action='payment';}
    elseif(!$this->grantReady($case,$detail,$overview)){$state='grant_wait';$label=\App\Services\Billing\BillingGuide::text('php_7432ab050f');$action='grant';}
    elseif(!($proxies->get($id)['done']??false)){$state='proxy';$label=\App\Services\Billing\BillingGuide::text('php_582a2f6db9');$action='proxy';}
    else{$state='complete';$label=\App\Services\Billing\BillingGuide::text('php_ee10cfa4aa');$action=null;}
   }
   if($submitted&&$state!=='rejected'&&$case?->receipt_status!=='accepted'&&!($overview['steps'][3]['tasks'][0]['done']??false)){
    $acceptance=['status'=>$case?->receipt_status,'needed'=>true];
   }else $acceptance=['status'=>'accepted','needed'=>false];
   $progress=$state;
   $childReturns=$returns->where('child_id',$id)->where('year_month',$month);
   $childClaims=$corrections->where('child_id',$id)->where('original_year_month',$month);
   $returned=$childReturns->first();
   $correction=$childClaims->first();
   if($returned&&!$case?->on_hold){$state=$returned->status==='resubmitted'?'resubmission_wait':'resubmission';$label=$returned->status==='resubmitted'?\App\Services\Billing\BillingGuide::text('php_85a20b2c0d'):\App\Services\Billing\BillingGuide::text('php_c4155b5711');$action='correction';$reason=$returned->return_reason;}
   elseif($correction&&!$case?->on_hold&&($actual['done']||$finalized)){
    $state=$correction->status==='draft'||$correction->needsSubmissionCheck()?'correction':'correction_wait';
    $label=BillingGuide::text(match(true){
     $correction->needsSubmissionCheck()=>'error_claim_check_submission',
     $correction->status==='accepted'=>'php_9993300396',
     $correction->status==='submitted'=>'php_6a3f2e3a75',
     default=>'php_28eeb4d3c8',
    });
    $action='correction';$reason=$correction->reason;
   }
   if($invoiceCorrection&&$invoiceCorrection['open']&&in_array($state,['invoice','unpaid','grant_wait','proxy','complete'],true)){$state='invoice_correction';$label=BillingGuide::text('correction_in_progress');$action='invoice_correction';}
   $effectivePaid=$invoiceCorrection?$invoiceCorrection['paid']:$invoice?->paid_amount;$effectiveTotal=$invoiceCorrection?$invoiceCorrection['total']:$invoice?->total_amount;
   $overpayment=$invoice&&((int)$effectivePaid>(int)$effectiveTotal)?(int)$effectivePaid-(int)$effectiveTotal:null;
   if($overpayment&&$state==='complete')$label=\App\Services\Billing\BillingGuide::text('php_aef04714d5');
   $token=$this->workflow->hash([$id,$month,$actual['hash'],$case?->getRawOriginal(),$detail?->only(['id','total_amount','copayment_amount','copayment_cap_applied','insurance_amount','cap_result_amount','cap_management_result_code']),$invoice?->only(['id','total_amount','paid_amount','payment_status']),array_map(fn($t)=>[$t['key'],$t['token'],$t['done'],$t['event_revision']??0],$childTasks),$deliveries->get($id)['done']??false,$proxies->get($id)['done']??false]);
   $holdReason=BillingBoardPresentation::holdReason((bool)$case?->on_hold,(bool)$finalized,$invoice);
   $reductionDecision = null;
   if (!$finalized && $detail && !BillingBoardPresentation::hasPayment($invoice)) {
    $type = $detail->service_type;
    $reductionReviews[$type] ??= $reduction->forMonth($facility, $month, $type);
    $reductionDecision = $reduction->decision($detail, $reductionReviews[$type]);
   }
   $allocationReview=$state==='cap_wait'&&($pending['allocation_issue']??null)==='cap_priority_tie';
   $checks=$guardianRows->get($id,collect());
   $guardianDispute=$finalized?null:$checks->firstWhere('blocks',true);
   $guardianUnconfirmed=$finalized?0:$checks->where('status','unconfirmed')->where('billing_target',true)->count();
   if($guardianDispute&&$action==='prepare'){
    $state='guardian_review';$label='保護者の再確認が必要';$action='detail';
    $reason=IssueCatalog::message('guardian_performance_disputed',['date'=>$guardianDispute['date']]);
   }
   $reductionIssue = null;
   if ($action === 'prepare' && ($reductionDecision['blocking'] ?? null)) {
    $code = $reductionDecision['blocking'];
    $date = array_key_first($reductionDecision['missing']) ?? $month;
    $needsCalculation = $code === 'reduction_claim_unmatched' && collect($reductionDecision['missing'])->every(fn($day) => $day['state'] === 'recalculate');
    $state = $needsCalculation ? 'uncalculated' : 'output_error';
    $action = $needsCalculation ? 'calculate' : 'detail';
    $label = BillingGuide::text($needsCalculation ? 'reduction_recalculate' : 'reduction_review_label');
    $reason = IssueCatalog::message($code, ['date' => $date]);
    $reductionIssue = ['code' => $code, 'values' => ['date' => $date]];
   }
   $row=['can_hold'=>$holdReason===null,'hold_reason'=>$holdReason,'overpayment'=>$overpayment,'name_kana'=>$actual['name_kana']??null,'certificate_suffix'=>$role['certificate_suffix']??null,'child_id'=>$id,'name'=>$actual['name'],'state'=>$state,'label'=>$allocationReview?'要確認':$label,'action'=>$action,'reason'=>$reason,'token'=>$token,
    'progress'=>$progress,'output_issues'=>[],
    'differences'=>$actual['changed']?BillingReview::differences($case?->closed_snapshot,$actual['snapshot']):[],
    'cap_allocation_review'=>$allocationReview,
    'reduction_status'=>$reductionDecision['status']??null,
    'reduction_unready'=>(bool)($reductionDecision['blocking']??false),
    ...($reductionIssue ? ['issue'=>$reductionIssue] : []),
    'resolved_returns'=>$resolved->get($id,collect())->pluck('id')->all(),
    'guardian_days'=>$checks->filter(fn($check)=>$check['billing_target']||$check['blocks'])->pluck('status','date')->all(),
    'confirmed_days'=>$checks->where('status','confirmed')->pluck('date')->all(),
    'guardian_dispute_date'=>$guardianDispute['date']??null,'guardian_unconfirmed'=>$guardianUnconfirmed,
    'transport_alerts'=>$finalized?0:$transportAlerts->get($id,0),
    'professional_alerts'=>count($professionIssues),
    'extension_alerts'=>$finalized||BillingBoardPresentation::hasPayment($invoice)?0:$extensionAlerts->get($id,0),
    'interoffice_alerts'=>$interoffice->get($id)['count']??0,
    'reservation_alerts'=>$reservationAlerts->get($id,0),
    'reservation_billing_alerts'=>$finalized?0:$reservationBilling->get($id,0),
    'reservation_unchecked'=>$reservationUnchecked->get($id,0),
    'returned'=>$returned,'correction'=>$correction,'calculated'=>$calculated,'calculation_hash'=>$calculationHash,'on_hold'=>(bool)$case?->on_hold,'finalized'=>$finalized,'submitted'=>$submitted,'actual'=>$actual,'role'=>$role,'tasks'=>$childTasks,
    'service_type'=>$detail?->service_type,'invoice_id'=>$invoice?->id,'detail_id'=>$detail?->id,'total_amount'=>$detail?->total_amount,'before_cap'=>$detail?->copayment_amount,
    'copayment'=>$detail?->copayment_cap_applied,'insurance'=>$detail?->insurance_amount,'guardian_paid'=>$effectivePaid,'guardian_total'=>$effectiveTotal,
    'invoice_delivered'=>(bool)($deliveries->get($id)['done']??false),
    'proxy_delivered'=>(bool)($proxies->get($id)['done']??false),
    'guardian_received'=>(bool)($invoice&&($invoice->isPaid()||(int)$invoice->total_amount===0||($invoiceCorrection&&$invoiceCorrection['closed']&&$invoiceCorrection['balance']===0))),
    'invoice_correction'=>$invoiceCorrection?array_intersect_key($invoiceCorrection,array_flip(['open','closed','cancelled','balance'])):null,'proxy_ready'=>(bool)($proxies->get($id)['can_record']??false)&&!($proxies->get($id)['done']??false),'grant_ready'=>$this->grantReady($case,$detail,$overview),'grant_amount'=>$case?->grant_amount,'grant_date'=>$case?->grant_date,'acceptance'=>$acceptance,
    'list_deadline'=>$tomorrow->copy()->day(config('billing_workflow.list_day'))->toDateString(),
    'result_deadline'=>$tomorrow->copy()->day(config('billing_workflow.result_day'))->toDateString()];
   $row['work']=BillingReview::work($row,$month,$tomorrow->toDateString(),$closeAvailable,[
    'returns'=>$childReturns,'claims'=>$childClaims,'guardian'=>$checks,
    'transport'=>$transportRows->get($id,[]),'extension'=>$extensionRows->get($id,[]),
    'professional'=>$professionIssues,'reservation'=>$reservationRows->where('child_id',$id),
   ]);
   $rows[]=$row;
  }
  $officeIssues=[];$officeNotices=[];$readyIds=array_column(array_values(array_filter($rows,fn($row)=>$row['action']==='prepare')),'child_id');
  if($period&&$readyIds){
   $validation=app(BillingExportBundleService::class)->validate(BillingClaimScope::select($period,$readyIds));
   $officeNotices=app(BillingNoticeReview::class)->project($facility,$month,$validation);
   foreach($validation as $warning){
    if(in_array($warning['code'],BillingNoticeReview::CODES,true))continue;

    if(isset($warning['child_id'])){
     foreach($rows as &$row){
      if($row['child_id']!==$warning['child_id'])continue;
      $row['output_issues'][]=$warning['issue'];
      if($warning['level']==='error'&&$row['state']!=='output_error'){
       $row['state']='output_error';
       $row['label']=BillingGuide::text('php_c0301639fb');
       $row['action']='detail';
       $row['reason']=$warning['message'];
       $row['issue']=$warning['issue'];
      }
     }
     unset($row);
    }elseif($warning['level']==='error')$officeIssues[]=$warning;
   }
  }
  foreach($rows as &$row)foreach($row['tasks'] as &$task){
   $task['issue']=!empty($task['reason'])?IssueCatalog::fromReason($task['reason'],['child_id'=>$row['child_id'],'invoice_id'=>$row['invoice_id'],'month'=>$month]):null;
  }unset($task,$row);
  $remedies=app(BillingBoardRemedies::class);$certificateGroups=$remedies->certificates($facility,array_column($rows,'child_id'));
  $names=collect($rows)->groupBy('name');$filterCounts=['attention'=>0,'waiting'=>0,'held'=>0,'all'=>count($rows)];
  foreach($rows as &$row){
   $row['output_checked']=$period!==null&&in_array($row['child_id'],$readyIds,true);
   $row['issue']=IssueCatalog::forRow($row,$month);
   $row=$remedies->enrich($row,$month,$certificateGroups->get($row['child_id'],collect()));
   $row=BillingReview::present($row,$month,$closeAvailable,$remedies,$certificateGroups->get($row['child_id'],collect()));
   if($row['state']==='calculation_error')$row['reason']=$row['issue']['what']??null;
   $row['filter_group']=$row['cap_allocation_review']?'attention':BillingBoardPresentation::filter($row);
   if($row['kind']==='fix'&&!$row['on_hold'])$row['filter_group']='attention';
   if($row['state']==='actual'&&!$closeAvailable&&!array_diff(array_column($row['work'],'kind'),['date','external']))$row['filter_group']='waiting';
   $row['flow_stage']=BillingFlow::rowStage($row);
   $row['progress_stage']=BillingFlow::rowStage(['state'=>$row['progress'],'on_hold'=>$row['on_hold']]);
   if(isset($filterCounts[$row['filter_group']]))$filterCounts[$row['filter_group']]++;
   $row['disambiguation']=null;
   if($names[$row['name']]->count()>1){
    $sameKana=$names[$row['name']]->filter(fn($other)=>(string)$other['name_kana']===(string)$row['name_kana'])->count()>1;
    $row['disambiguation']=$sameKana?($row['certificate_suffix']?\App\Services\Billing\BillingGuide::text('php_98505aec33').$row['certificate_suffix']:\App\Services\Billing\BillingGuide::text('php_5eeb696ba0')):$row['name_kana'];
   }
   $row['display_name']=$row['name'].($row['disambiguation']?'（'.$row['disambiguation'].'）':'');
   unset($row['name_kana'],$row['certificate_suffix'],$row['role']['certificate_suffix']);
  }unset($row);
  $noticeBlocks=(bool)array_filter($officeNotices,fn($n)=>$n['blocks_submission']);
  foreach($rows as &$row)if($row['action']==='prepare'&&($officeIssues||$noticeBlocks)){
   $row['label']=BillingGuide::text($officeIssues?'office_wait_label':'notice_wait_label');
   $row['kind']='check';
  }
  unset($row);
  $primary=['action'=>null,'label'=>\App\Services\Billing\BillingGuide::text('php_7ac2f509bc'),'ids'=>[]];
  foreach(['close'=>\App\Services\Billing\BillingGuide::text('php_0e066a6038'),'calculate'=>\App\Services\Billing\BillingGuide::text('php_36621d7431'),'prepare'=>\App\Services\Billing\BillingGuide::text('php_e540762a27'),'send'=>\App\Services\Billing\BillingGuide::text('php_2980656b4d'),'invoice'=>\App\Services\Billing\BillingGuide::text('php_3b52a58d91'),'deliver'=>\App\Services\Billing\BillingGuide::text('php_bf338987d4'),'proxy'=>\App\Services\Billing\BillingGuide::text('php_3338004dc9')] as $action=>$label){
   $available=array_values(array_filter($rows,fn($row)=>$row['action']===$action&&($action!=='calculate'||$row['state']!=='calculation_error')&&($action!=='close'||now('Asia/Tokyo')->toDateString()>$month.'-'.Carbon::parse($month.'-01')->endOfMonth()->format('d'))));
   if($available){$primary=['action'=>$action,'label'=>$label,'ids'=>array_column($available,'child_id')];break;}
  }
  if(!$primary['action']&&!$closeAvailable){$waitingToClose=array_values(array_filter($rows,fn($row)=>$row['action']==='close'));if($waitingToClose)$primary=['action'=>'close','label'=>BillingGuide::text('php_0e066a6038'),'ids'=>array_column($waitingToClose,'child_id'),'disabled'=>true];}
  if($primary['action']==='prepare'&&$officeIssues){$issue=$officeIssues[0];$primary=['action'=>'navigate','label'=>isset($issue['date'])?\App\Services\Billing\BillingGuide::text('php_cd2b9e0d39'):\App\Services\Billing\BillingGuide::text('php_60c58f111d'),'ids'=>[],
   'href'=>isset($issue['date'])?route('shifts.index',['year'=>(int)substr($issue['date'],0,4)]).'#shift-month-'.(int)substr($issue['date'],5,2):route('facility.edit')];}
  if($primary['action']==='prepare'&&$noticeBlocks)$primary=['action'=>'navigate','label'=>BillingGuide::text('notice_open'),'ids'=>[],'href'=>route('billing.workflow.index',['month'=>$month]).'#billing-notices'];
  if(!$rows)$primary['label']=\App\Services\Billing\BillingGuide::text('php_d24193904d');
  elseif(!array_filter($rows,fn($r)=>$r['overpayment']||!in_array($r['state'],['complete','no_claim'],true)))$primary['label']=\App\Services\Billing\BillingGuide::text('php_14d2e08a86');
  elseif(!array_filter($rows,fn($r)=>!$r['on_hold']))$primary['label']=\App\Services\Billing\BillingGuide::text('php_980083f5f6');
  $exports=$period?BillingExport::where('facility_id',$facility)->where('billing_period_id',$period->id)->where('kind','bundle')->latest('id')->get()->map(fn($e)=>$e->only(['id','file_name','child_ids','is_submitted','submitted_at'])):collect();
  $late=Schema::hasTable('billing_child_cases')?BillingChildCase::where('facility_id',$facility)->where('year_month','<',$month)->whereNull('finalized_at')->with('child:id,name')->get()->map(fn($c)=>['child_id'=>$c->child_id,'name'=>$c->child?->name,'month'=>$c->year_month,'held'=>$c->on_hold])->values():collect();

  $flow=BillingFlow::stages($rows,$primary['action']==='navigate'?'prepare':$primary['action']);
  return ['input_issue'=>IssueCatalog::describe('validation_input',[],['month'=>$month]),'guide'=>BillingGuide::all(),'filter_counts'=>$filterCounts,'month'=>$month,'month_label'=>BillingMonth::label($month),'required'=>(bool)config('billing_workflow.required',true),'available'=>Schema::hasTable('billing_child_cases'),
   'office_notices'=>$officeNotices,'office_issues'=>$officeIssues,'interoffice_alerts'=>$interoffice->sum('count'),
   'reservation_review'=>['setup_incomplete'=>!$reservation['configured']&&($office->yoyaku_business_id||filled($office->yoyaku_api_token)),
    'offline'=>count($reservation['offline']??[]),'failed'=>count(array_filter($reservation['coverage']??[],fn($v)=>$v==='failed')),'configured'=>$reservation['configured'],'alerts'=>$reservationAlerts->sum(),'unchecked'=>$reservationUnchecked->sum(),'checked_at'=>$reservation['checked_at']],
   'revision'=>$overview['revision'],'rows'=>$rows,'primary'=>$primary,'exports'=>$exports,'period_id'=>$period?->id,
   'deadline'=>$tomorrow->copy()->day(config('billing_workflow.submission_day'))->toDateString(),'days_left'=>(int)now('Asia/Tokyo')->startOfDay()->diffInDays($tomorrow->copy()->day(config('billing_workflow.submission_day')),false),
   'close_available'=>$closeAvailable,'close_notice'=>$closeAvailable?null:$closeNotice,'practice_close_hint'=>!$closeAvailable&&str_starts_with((string)Facility::findOrFail($facility)->name,BillingPractice::FACILITY)?BillingGuide::text('close_practice_hint'):null,
   'close_from'=>$tomorrow->toDateString(),'close_target'=>$tomorrow->copy()->day(config('billing_workflow.close_target_day'))->toDateString(),
   'flow'=>$flow,'calendar'=>BillingFlow::calendar($month),'last_action'=>$this->lastAction($primary),'late'=>$late,'returns'=>$returns,'corrections'=>$corrections,'external_facilities'=>$overview['external_facilities'],'legacy'=>$overview];
 }
 /** 直前の操作の結果（L2）。セッションの一時値を読み、地図と次の作業を添える。 */
 private function lastAction(array $primary):?array {
  $done=session('billing_done');
  if(!is_array($done)||!isset($done['action'],$done['count']))return null;
  return BillingGuide::afterAction((string)$done['action'],(int)$done['count'],$primary['action']?$primary['label']:null);
 }
 private function calculationHash(int $facility,string $month,int $child,string $actual):string {
  $certs=\App\Models\RecipientCertificate::where('child_id',$child)->whereHas('child',fn($q)=>$q->where('facility_id',$facility))->get()->filter(fn($c)=>\App\Services\RecipientCertificateSelection::eligible($c)&&(!$c->valid_from||$c->valid_from->format('Y-m')<=$month)&&(!$c->valid_to||$c->valid_to->format('Y-m')>=$month))->map(fn($c)=>$c->only(['id','valid_from','valid_to','service_type','certificate_number','municipality_code','copayment_rate','copayment_cap_monthly','is_free_of_charge','monthly_limit']));
  $plans=\App\Models\SupportPlan::where('child_id',$child)->where('plan_date','<=',Carbon::parse($month.'-01')->endOfMonth()->toDateString())->get()->filter(fn($p)=>(!$p->valid_from||$p->valid_from->format('Y-m')<=$month)&&(!$p->valid_to||$p->valid_to->format('Y-m')>=$month))->map(fn($p)=>$p->only(['id','plan_date','valid_from','valid_to','planned_start_time','planned_end_time','planned_duration_minutes','extension_plan','guardian_agreement','guardian_agreement_date']));
  $cacheKey=$facility.'|'.$month;
  $settings=$this->catalog[$cacheKey]['settings']??=Facility::findOrFail($facility)->only(['area_unit_price','capacity_per_day']);
  $types=$certs->pluck('service_type')->unique()->sort()->values()->all();$typeKey=implode('|',$types);
  $codes=$this->catalog[$cacheKey]['codes'][$typeKey]??=\App\Models\ServiceCodeMaster::whereIn('service_type',$types)->where('valid_from','<=',Carbon::parse($month.'-01')->endOfMonth()->toDateString())->where(fn($q)=>$q->whereNull('valid_to')->orWhere('valid_to','>=',$month.'-01'))->orderBy('id')->get()->map(fn($c)=>$c->only(['id','service_type','service_code','unit_count','category','valid_from','valid_to','conditions']));
  $ruleVersions=$this->catalog[$cacheKey]['rules']??=\App\Models\BillingRuleVersion::where('facility_id',$facility)->where('effective_from','<=',Carbon::parse($month.'-01')->endOfMonth()->toDateString())->orderBy('id')->get()->map(fn($v)=>$v->only(['id','effective_from','rules']));
  $additions=$this->catalog[$cacheKey]['additions']??=DB::table('facility_service_setting_versions')->join('facility_service_settings','facility_service_settings.id','=','facility_service_setting_versions.facility_service_setting_id')->where('facility_service_settings.facility_id',$facility)->where('facility_service_setting_versions.effective_from','<=',Carbon::parse($month.'-01')->endOfMonth()->toDateString())->orderBy('facility_service_setting_versions.id')->select('facility_service_setting_versions.facility_service_setting_id','facility_service_setting_versions.effective_from','facility_service_setting_versions.effective_to','facility_service_setting_versions.is_enabled','facility_service_setting_versions.calculation_rule')->get();
  return $this->workflow->hash([$actual,$certs->values()->all(),$plans->values()->all(),$settings,$codes->all(),$ruleVersions->all(),$additions->all()]);
 }
 private function grantReady(?BillingChildCase $case,?BillingDetail $detail,array $overview):bool {
  if($case?->grant_date!==null)return $detail&&(int)$case->grant_amount===(int)$detail->insurance_amount;
  return (bool)$overview['later']['grant']['done'];
 }
 private function getCase(int $facility,string $month,int $child):BillingChildCase {
  return BillingChildCase::firstOrNew(['facility_id'=>$facility,'year_month'=>$month,'child_id'=>$child]);
 }
 private function validateRows(array $state,array $input):array {
  $rows=collect($state['rows'])->keyBy('child_id');$selected=[];
  foreach(array_unique($input['child_ids']) as $id){
   $row=$rows->get((int)$id);if(!$row)$this->fail('selection_outside_month');
   if(!isset($input['tokens'][$id])||!hash_equals($row['token'],$input['tokens'][$id]))$this->fail('row_changed', ['value1'=>$row['name']]);
   $selected[]=$row;
  }
  if(!$selected)$this->fail('selection_required');return $selected;
 }
 public function action(int $facility,string $month,array $input,int $actor):array {
  if(!Schema::hasTable('billing_child_cases'))$this->fail('board_upgrade_required');
  return DB::transaction(function()use($facility,$month,$input,$actor){
   Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
   $state=$this->state($facility,$month);$rows=$this->validateRows($state,$input);$action=$input['action'];$data=$input['data']??[];
   // Upgrade valid legacy signatures before any source mutation. Other children's confirmations remain current.
   $this->workflow->upgradeValidEvidence($facility,$month);
   foreach($rows as $row){
    $case=$this->getCase($facility,$month,$row['child_id']);
    if($action==='hold'){
     if($row['finalized'])$this->fail('hold_finalized', ['value1'=>$row['name']]);
     $invoice=$row['invoice_id']?GuardianInvoice::find($row['invoice_id']):null;
     if(BillingBoardPresentation::hasPayment($invoice))$this->fail('hold_paid');
     if(trim($data['reason']??'')==='')$this->fail('hold_reason_required');
     $case->fill(['on_hold'=>true,'hold_reason'=>$data['reason'],'held_at'=>now()]);
    }elseif($action==='release'){
     if(!$case->on_hold)$this->fail('not_held');
     $case->on_hold=false; // Retain the reason and held date in audit/history.
    }elseif($action==='close'){
     if($row['on_hold']||$row['finalized']||$row['actual']['issues'])$this->fail('actual_needs_fix', ['value1'=>$row['name']]);
     if(now('Asia/Tokyo')->toDateString()<$state['close_from'])$this->fail('close_too_early', ['value1'=>$state['close_from']]);
     $case->fill(['closed_hash'=>$row['actual']['hash'],'closed_snapshot'=>$row['actual']['snapshot'],'closed_at'=>now(),'last_error'=>null,'error_hash'=>null]);
    }elseif($action==='calculate'){
     if($row['on_hold']||$row['finalized']||!$row['actual']['done'])$this->fail('actual_not_closed', ['value1'=>$row['name']]);
     try{
      app(BillingCalculationService::class)->calculateMonthlyBilling($facility,$month,[$row['child_id']]);
      $this->catalog=[];
      $case->fill(['calculated_hash'=>$this->calculationHash($facility,$month,$row['child_id'],$row['actual']['hash']),'last_error'=>null,'error_hash'=>null]);
     }catch(ValidationException $e){$this->catalog=[];$case->fill(['last_error'=>IssueCatalog::pack($e,app(BillingCalculationEvidence::class)->compare($case->calculation_checks,app(BillingCalculationEvidence::class)->capture($facility,$month,$row['child_id'],$row['actual']['hash']))),'error_hash'=>$this->calculationHash($facility,$month,$row['child_id'],$row['actual']['hash'])]);}
    }elseif($action==='receipt'){
     if(!$row['submitted'])$this->fail('receipt_before_send');
     $case->fill(['receipt_status'=>$data['receipt_status'],'receipt_date'=>$data['date']]);
     $this->recordCapReceipt($facility,$month,$row['child_id'],$data['receipt_status'],$data['date']);
    }elseif($action==='payment'){
     if(!$row['invoice_id']||!$row['finalized']||$row['on_hold'])$this->fail('invoice_not_finalized');
     if(count($rows)!==1)$this->fail('payment_single_child');
     $invoice=GuardianInvoice::where('facility_id',$facility)->where('child_id',$row['child_id'])->lockForUpdate()->findOrFail($row['invoice_id']);
     $amount=(int)$data['amount'];if($amount<(int)$invoice->paid_amount)$this->fail('payment_decrease');if($amount>(int)$invoice->total_amount)$this->fail('payment_exceeds_invoice');
     $invoice->update(['paid_amount'=>$amount,'paid_at'=>$amount>0?$data['date']:null,'payment_status'=>$amount===0?'unpaid':($amount===(int)$invoice->total_amount?'paid':'partial')]);
    }elseif($action==='grant'){
     if(!$row['submitted'])$this->fail('grant_before_submit');
     if(count($rows)!==1)$this->fail('grant_single_child');
     if((int)$data['amount']!==(int)$row['insurance']&&trim($data['reason']??'')==='')$this->fail('grant_difference_reason');
     $case->fill(['grant_amount'=>$data['amount'],'grant_date'=>$data['date']]);
     AuditLog::record('billing.grant_received',$case,null,['amount'=>$data['amount'],'date'=>$data['date'],'difference_reason'=>$data['reason']??null]);
    }elseif(!in_array($action,['prepare','send','invoice','deliver','proxy','payment'],true))$this->fail('action_unavailable');
    if(in_array($action,['hold','release','close','calculate','receipt','grant'],true)){$case->revision=(int)$case->revision+1;$case->save();}
   }
   if($action==='calculate'){
    $this->reconcileSelf($facility,$month,$actor);
    if(Schema::hasColumn('billing_child_cases','calculation_checks'))foreach($rows as $row){
     $saved=$this->getCase($facility,$month,$row['child_id']);
     if($saved->calculated_hash!==null&&$saved->last_error===null)$saved->update(['calculation_checks'=>app(BillingCalculationEvidence::class)->capture($facility,$month,$row['child_id'],$row['actual']['hash'])]);
    }
   }
   if($action==='prepare')return $this->prepare($facility,$month,$rows,$actor,$data);
   if($action==='send')$this->send($facility,$month,$rows,(int)($data['export_id']??0),$data['date']);
   if($action==='invoice'){
    foreach($rows as $row)if(!$row['finalized']||$row['on_hold'])$this->fail('invoice_before_finalize', ['value1'=>$row['name']]);
    $period=BillingPeriod::where('facility_id',$facility)->where('year_month',$month)->sole();
    $invoices=app(GuardianInvoicePdfService::class)->createInvoicesFromBillingPeriod(BillingClaimScope::select($period,array_column($rows,'child_id')));
    if(count($invoices)!==count($rows))$this->fail('guardian_missing');
   }
   if(in_array($action,['deliver','proxy'],true))$this->recordDelivery($facility,$month,$rows,$action,$data,$actor);
   return ['message'=>\App\Services\Billing\BillingGuide::text('php_4f1ac1f905').count($rows).\App\Services\Billing\BillingGuide::text('php_d16221bb00')];
  });
 }
 // A transport plan is never proof of attendance. Only register the exact gap
 // still reported under lock. Never replace the daily roster or revive a deleted row.
 public function registerActual(int $facility,array $input):void {
  if(!Schema::hasTable('billing_child_cases'))$this->fail('board_upgrade_required');
  DB::transaction(function()use($facility,$input){
   Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
   $month=$input['month'];
   $date=$input['date'];
   $child=(int)$input['child_id'];
   [$row]=$this->validateRows($this->state($facility,$month),['child_ids'=>[$child],'tokens'=>[$child=>$input['token']]]);
   if($row['finalized'] || BillingClaimScope::locked($facility,$month,$child))$this->fail('actual_locked');
   $missing=collect($row['actual']['issues'])->contains(fn($issue)=>$issue['code']==='attendance_missing' && $issue['date']===$date);
   $key=['facility_id'=>$facility,'child_id'=>$child];
   if(!$missing || substr($date,0,7)!==$month || \App\Models\UsageRecord::withTrashed()->where($key)->whereDate('date',$date)->lockForUpdate()->first()){
    $this->fail('row_changed',['value1'=>$row['name']]);
   }
   $this->workflow->upgradeValidEvidence($facility,$month);
   $service=\App\Services\ChildServiceType::forDate($facility,$child,$date);
   \App\Models\UsageRecord::create($key+[
    'date'=>$date,'staff_id'=>auth()->user()->staff->id,'status'=>$input['status'],
    'check_in_time'=>$input['check_in_time']??null,'check_out_time'=>$input['check_out_time']??null,
    'billing_target'=>true,'service_type'=>$service['type'],
    'is_school_day'=>\App\Services\SchoolDayCalendar::value($facility,$child,$date)??true,
   ]+\App\Services\TransportEvidence::edited(null,[]));
  });
 }
 public function updateActual(int $facility,string $month,\App\Models\UsageRecord $record,array $input):void {
  if(!Schema::hasTable('billing_child_cases'))$this->fail('board_upgrade_required');
  DB::transaction(function()use($facility,$month,$record,$input){
   Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
   $record=\App\Models\UsageRecord::where('facility_id',$facility)->whereKey($record->id)->lockForUpdate()->firstOrFail();
   abort_unless($record->facility_id===$facility&&$record->child_id===(int)$input['child_id']&&$record->date->format('Y-m')===$month,404);
   $this->validateRows($this->state($facility,$month),['child_ids'=>[$record->child_id],'tokens'=>[$record->child_id=>$input['token']]]);
   if(BillingClaimScope::locked($facility,$month,$record->child_id))$this->fail('actual_locked');
   $this->workflow->upgradeValidEvidence($facility,$month);
   // A one-field repair cannot rewrite the other timestamp (including seconds),
   // attendance, transport evidence, billing flags or the school calendar.
   if (isset($input['repair_time'])) {
    $field=$input['repair_time'];
    $times=$record->only(['check_in_time','check_out_time']);
    if ($record->status!=='attended' || !empty($times[$field]) || array_keys(BillingWorkflow::timeProblems($times))!==[$field]) {
     $this->fail('validation_input');
    }
    $times[$field]=$input[$field]??null;
    if (BillingWorkflow::timeProblems($times)) $this->fail('validation_input');
    $record->update([$field=>$times[$field]]);
    return;
   }
   $context=$record->billing_context??[];if(array_key_exists('shortening_reason',$context)||$input['shortening_reason']!=='none')$context['shortening_reason']=$input['shortening_reason'];
   $school=[];
   if(array_key_exists('school_day',$input)){
    if($input['school_day']!==null&&\App\Services\ChildServiceType::forDate($facility,$record->child_id,$record->date->format('Y-m-d'))['type']!=='houday')$this->fail('school_day_wrong_service');
    $key=['facility_id'=>$facility,'child_id'=>$record->child_id,'date'=>$record->date->format('Y-m-d')];
    $previous=DB::table('child_school_days')->where($key)->first();
    if($input['school_day']===null)DB::table('child_school_days')->where($key)->delete();
    else{DB::table('child_school_days')->updateOrInsert($key,['is_school_day'=>$input['school_day'],'updated_by'=>auth()->user()?->staff?->id,'created_at'=>$previous?->created_at??now(),'updated_at'=>now()]);$school=['is_school_day'=>(bool)$input['school_day']];}
    DB::table('school_calendar_months')->insertOrIgnore(['facility_id'=>$facility,'month'=>$month,'revision'=>0,'created_at'=>now(),'updated_at'=>now()]);
    $revision=DB::table('school_calendar_months')->where('facility_id',$facility)->where('month',$month)->lockForUpdate()->first();
    DB::table('school_calendar_months')->where('id',$revision->id)->update(['revision'=>(int)$revision->revision+1,'updated_at'=>now()]);
    AuditLog::record('billing.child_school_day_changed',$record,['is_school_day'=>$previous?->is_school_day],['is_school_day'=>$input['school_day']]);
   }
   $transport=\App\Services\TransportEvidence::edited($record,$input);
   \App\Services\TransportEvidence::assertEditableWhenChanged($record,$transport);
   $record->update(collect($input)->only(['check_in_time','check_out_time','status','billing_target'])->all()+['billing_context'=>$context]+$school+$transport);
  });
 }
 /** 送付した上限額管理結果票の受付結果。送付後に結果がまだ記録されていない場合だけ、児童の受付結果と同じ結果を記録する */
 private function recordCapReceipt(int $facility,string $month,int $child,string $status,string $date):void {
  $management=\App\Models\CopaymentCapManagement::where('managing_facility_id',$facility)->where('year_month',$month)->where('child_id',$child)->first();
  if(!$management)return;
  $events=app(Nhif\CapResultRevision::class)->events($management);$sent=$events->where('kind','sent')->last();
  if(!$sent||!$sent->billing_export_id||$events->contains(fn($e)=>$e->id>$sent->id&&in_array($e->kind,['accepted','rejected','decided','returned'],true)))return;
  app(Nhif\CapResultRevision::class)->record($management,$status==='accepted'?'accepted':'rejected',$date,null,auth()->id());
 }
 private function prepare(int $facility,string $month,array $rows,int $actor,array $data):array {
  foreach($rows as $row)if($row['action']!=='prepare')$this->fail('submission_not_ready', ['value1'=>$row['name']]);
  $all=$this->state($facility,$month)['rows'];$selectedIds=array_column($rows,'child_id');
  foreach($all as $other){
   if($other['finalized']||$other['state']==='no_claim')continue;
   $case=$this->getCase($facility,$month,$other['child_id']);
   if(!$case->exists){
    if($other['actual']['done'])$case->fill(['closed_hash'=>$other['actual']['hash'],'closed_snapshot'=>$other['actual']['snapshot'],'closed_at'=>now()]);
    if($other['calculated'])$case->calculated_hash=$other['calculation_hash'];
    $case->save();
   }
   if(!in_array($other['child_id'],$selectedIds,true)&&!$other['on_hold']&&!$other['cap_allocation_review']&&!$other['guardian_dispute_date']&&!$other['reduction_unready']&&$other['action']!=='prepare'){
    if(trim($data['reason']??'')===''||!isset($data['defer_tokens'][$other['child_id']])||!hash_equals($other['token'],$data['defer_tokens'][$other['child_id']]))$this->fail('omitted_child_reason', ['value1'=>$other['name']]);
    if(!$other['can_hold']){
     if(!($other['invoice_correction']['open']??false)&&!($other['invoice_correction']['closed']??false))$this->fail('hold_paid');
     // Paid originals stay untouched and are not put on hold. The explicitly selected batch excludes this correction case only.
     AuditLog::record('billing.correction_excluded_from_batch',$case,null,['reason'=>$data['reason'],'child_id'=>$other['child_id'],'selected_child_ids'=>$selectedIds]);
    }else $case->fill(['on_hold'=>true,'hold_reason'=>$data['reason'],'held_at'=>now(),'revision'=>(int)$case->revision+1])->save();
   }
  }
  $period=BillingPeriod::where('facility_id',$facility)->where('year_month',$month)->lockForUpdate()->sole();
  $scoped=BillingClaimScope::select($period,array_column($rows,'child_id'));
  $scoped->processingMonth=max(str_replace('-','',Carbon::parse($month.'-01')->addMonth()->format('Y-m')),now('Asia/Tokyo')->format('Ym'));
  app(BillingCompletenessGuard::class)->assertPeriod($scoped);
  $bundle=app(BillingExportBundleService::class);
  $warnings=$bundle->validate($scoped);
  $bundle->assertExportData($warnings,'board');
  $notices=app(BillingNoticeReview::class)->project($facility,$month,$warnings);
  if(array_filter($notices,fn($n)=>$n['blocks_submission']))IssueCatalog::raise('notice_judgement_required');
  $review=app(BillingPreflight::class);
  $assessed=$review->recordFinalization($scoped,$actor);
  foreach($assessed as $check){
   if(!$check['past'] && BillingPreflight::level($check['checks'])==='blocked'){
    $this->fail('submission_not_ready',['value1'=>$check['name']]);
   }
  }
  $expected=BillingAcknowledgement::summary($assessed);
  BillingAcknowledgement::verify($expected,$data);
  if($expected)AuditLog::record('billing.prepare.unverified_acknowledged',null,null,
   ['year_month'=>$month,'child_ids'=>$selectedIds,'unverified'=>$expected['acknowledged'],'ack_basis'=>$expected['ack_basis']],$facility);
  foreach($rows as $row){$case=$this->getCase($facility,$month,$row['child_id']);$case->fill(['finalized_at'=>now(),'revision'=>(int)$case->revision+1])->save();
   $detail=$period->billingDetails()->where('child_id',$row['child_id'])->sole();app(Nhif\NhifClaimBasis::class)->freeze($detail->setRelation('billingPeriod',$period),$actor);$detail->update(['status'=>'confirmed']);}
  if(!$period->isLocked())$period->update(['status'=>'confirmed','confirmed_by'=>auth()->user()?->staff?->id]);
  $export=$bundle->generateBundle($scoped,$actor);
  AuditLog::record('billing.batch_prepared',$export,null,['child_ids'=>array_column($rows,'child_id'),'sha256'=>$export->content_sha256]);
  return ['message'=>count($rows).\App\Services\Billing\BillingGuide::text('php_b26b391761'),'export_id'=>$export->id];
 }
 private function send(int $facility,string $month,array $rows,int $exportId,string $date):void {
  $export=BillingExport::where('facility_id',$facility)->whereHas('billingPeriod',fn($q)=>$q->where('year_month',$month))->where('kind','bundle')->lockForUpdate()->findOrFail($exportId);
  $ids=array_column($rows,'child_id');sort($ids);$expected=$export->child_ids??[];sort($expected);
  if($ids!==$expected)$this->fail('batch_selection_mismatch');
  if(!$export->hasMatchingContents())$this->fail('batch_file_missing');
  foreach($rows as $row){if(!$row['finalized']||$row['on_hold'])$this->fail('send_before_finalize');
   $case=$this->getCase($facility,$month,$row['child_id']);$case->fill(['finalized_at'=>$case->finalized_at??now(),'submitted_at'=>$date.' 00:00:00','revision'=>(int)$case->revision+1])->save();
   BillingDetail::whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facility)->where('year_month',$month))->where('child_id',$row['child_id'])->get()->each(fn($d)=>$d->update(['status'=>'submitted']));}
  if(!$export->is_submitted)$export->update(['is_submitted'=>true,'submitted_at'=>$date.' 00:00:00']);
  // このZIPに入れた上限額管理結果票を、記録した送付日に送付したものとする
  foreach(\App\Models\NhifCapResultEvent::where('billing_export_id',$export->id)->where('kind','generated')->with('management')->get() as $generated)
   if(!\App\Models\NhifCapResultEvent::where('copayment_cap_management_id',$generated->copayment_cap_management_id)->where('kind','sent')->where('billing_export_id',$export->id)->exists())
    app(Nhif\CapResultRevision::class)->record($generated->management,'sent',$date,null,auth()->id(),$export->id);
  $export->billingPeriod->update(['status'=>'submitted','submitted_at'=>$date.' 00:00:00']);
  AuditLog::record('billing.batch_sent',$export,null,['child_ids'=>$ids,'date'=>$date]);
 }
 private function recordDelivery(int $facility,string $month,array $rows,string $action,array $data,int $actor):void {
  foreach($rows as $row){
   $state=$this->workflow->overview($facility,$month,false);
   $task=$action==='deliver'?collect($state['steps'][4]['tasks'])->firstWhere('child_id',$row['child_id']):collect($state['later']['proxy'])->firstWhere('child_id',$row['child_id']);
   if(!$task)$this->fail('delivery_document_missing');
   $this->workflow->record($facility,$month,['key'=>$task['key'],'token'=>$task['token'],'event_revision'=>$task['event_revision'],'revision'=>$state['revision'],'confirmed'=>true,'data'=>['date'=>$data['date'],'reference'=>$data['reference']??null]],$actor);
  }
 }
 /** Explicit upgrade on a staged DB: carry existing approvals/cash evidence forward, never infer a new delivery. */
 public function upgradeLegacyEvidence(int $facility,string $month):void {
  DB::transaction(function()use($facility,$month){
   Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
   $overview=$this->workflow->overview($facility,$month,false);
   $period=$overview['period_id']?BillingPeriod::findOrFail($overview['period_id']):null;
   $details=$period?->billingDetails()->get()->keyBy('child_id')??collect();
   $grant=$overview['later']['grant'];$fullGrant=$grant['done']&&isset($grant['record']['date'])&&(int)($grant['record']['amount']??-1)===(int)$details->sum('insurance_amount');
   foreach($overview['actual_children'] as $actual){
    $detail=$details->get($actual['child_id']);$case=$this->getCase($facility,$month,$actual['child_id']);
    $legacyFinalized=!$case->exists&&$detail&&$period?->isLocked();
    if(!$legacyFinalized&&!$actual['done'])continue;
    if($case->closed_hash===null)$case->fill(['closed_hash'=>$actual['hash'],'closed_snapshot'=>$actual['snapshot'],'closed_at'=>$period?->updated_at??now()]);
    if($legacyFinalized){
     $case->fill(['finalized_at'=>$period->updated_at,'calculated_hash'=>$this->calculationHash($facility,$month,$actual['child_id'],$actual['hash'])]);
     if(in_array($period->status,['submitted','completed'],true))$case->submitted_at=$period->submitted_at??$period->updated_at;
     if($overview['steps'][3]['tasks'][0]['done']??false)$case->fill(['receipt_status'=>'accepted','receipt_date'=>$period->submitted_at?->toDateString()??$period->updated_at->toDateString()]);
    }
    if($fullGrant&&$detail&&$case->grant_date===null)$case->fill(['grant_amount'=>(int)$detail->insurance_amount,'grant_date'=>$grant['record']['date']]);
    if(!$case->exists||$case->isDirty()){$case->revision=(int)$case->revision+1;$case->save();AuditLog::record('billing.legacy_evidence_carried',$case,null,['period_id'=>$period?->id,'existing_grant_allocated'=>$fullGrant]);}
   }
   $this->workflow->upgradeValidEvidence($facility,$month);
  });
 }
 public function reconcileSelf(int $facility,string $month,int $actor):void {
  $state=$this->workflow->overview($facility,$month,false);
  foreach($state['roles'] as $role){
   $id=$role['child_id'];if($role['role']!=='self'||BillingClaimScope::locked($facility,$month,$id)||BillingClaimScope::cases($facility,$month)->get($id)?->on_hold)continue;
   $lists=collect($state['steps'][1]['tasks'])->where('child_id',$id);if($lists->contains(fn($t)=>!$t['done']))continue;
   $detail=BillingDetail::where('child_id',$id)->whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facility)->where('year_month',$month))->first();if(!$detail)continue;
   try{
    app(CopaymentCapService::class)->calculateCap(Child::where('facility_id',$facility)->findOrFail($id),$month,$facility,$facility);
    $current=$this->workflow->overview($facility,$month,false);$task=collect($current['steps'][2]['tasks'])->firstWhere('key','result:'.$id);
    if($task&&$task['can_record']&&!$task['done'])$this->workflow->record($facility,$month,['key'=>$task['key'],'token'=>$task['token'],'event_revision'=>$task['event_revision'],'revision'=>$current['revision'],'confirmed'=>true,'data'=>[]],$actor);
   }catch(ValidationException $e){/* Leave the precise source mismatch visible on the child's row. */}
  }
 }
}
