<?php
namespace App\Services\Billing;

use App\Models\{AuditLog,BillingChildCase,BillingDetail,BillingExport,BillingPeriod,BillingWorkflowEvent,Child,ClaimReturn,ErrorClaim,Facility,GuardianInvoice};
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB,Schema,Storage};
use Illuminate\Validation\ValidationException;

/** One child / one service month. Progress is projected from evidence, documents and cash records. */
final class BillingBoard
{
 private array $catalog=[];
 public function __construct(private BillingWorkflow $workflow){}
 private function fail(string $message):never {throw ValidationException::withMessages(['board'=>$message]);}
 public function state(int $facility,string $month):array {
  $this->catalog=[];
  $overview=$this->workflow->overview($facility,$month,false);$cases=BillingClaimScope::cases($facility,$month);
  $period=$overview['period_id']?BillingPeriod::findOrFail($overview['period_id']):null;
  $details=$period?->billingDetails()->with(['child.guardians','recipientCertificate'])->get()->keyBy('child_id')??collect();
  $invoices=GuardianInvoice::where('facility_id',$facility)->where('year_month',$month)->get()->keyBy('child_id');
  $tasks=collect($overview['steps'])->slice(1,2)->flatMap(fn($s)=>$s['tasks']);
  $deliveries=collect($overview['steps'][4]['tasks'])->keyBy('child_id');$proxies=collect($overview['later']['proxy'])->keyBy('child_id');
  $events=Schema::hasTable('billing_workflow_events')?BillingWorkflowEvent::where('facility_id',$facility)->where('year_month',$month)->orderBy('id')->get()->keyBy('event_key'):collect();
  $returns=ClaimReturn::where('facility_id',$facility)->whereNotIn('status',['resolved'])->with('child:id,name')->get();
  $corrections=ErrorClaim::where('facility_id',$facility)->whereNotIn('status',['rejected'])->with('child:id,name')->get();
  $rows=[];$tomorrow=Carbon::createFromFormat('!Y-m',$month,'Asia/Tokyo')->addMonth();
  foreach($overview['actual_children'] as $actual){
   $id=$actual['child_id'];$case=$cases->get($id);$detail=$details->get($id);$invoice=$invoices->get($id);
   $role=collect($overview['roles'])->firstWhere('child_id',$id);$childTasks=$tasks->where('child_id',$id)->values()->all();
   $finalized=$detail&&$period?->isLocked()&&(!$case||$case->finalized_at!==null||in_array($detail->status,['confirmed','submitted','corrected'],true));
   $submitted=$case?->submitted_at!==null||($period&&in_array($period->status,['submitted','completed'],true)&&$case===null&&$detail!==null);
   if($finalized&&$case===null)$actual['done']=true; // Existing confirmed documents are already approved, not a new manual acknowledgement.
   $calculationHash=$this->calculationHash($facility,$month,$id,$actual['hash']);
   $calculated=$detail!==null&&($finalized||($case===null?true:($case->calculated_hash!==null&&hash_equals($case->calculated_hash,$calculationHash))));
   $error=$case?->error_hash===$calculationHash?$case?->last_error:null;
   $state='ready';$label='提出可';$action='prepare';$reason=null;$pending=null;
   if($case?->on_hold){$state='held';$label='月遅れ・保留中';$action='release';$reason=$case->hold_reason;}
   elseif($role['no_claim']??false){$state='no_claim';$label='請求対象なし';$action=null;}
   elseif($actual['issues']){$state='actual_error';$label='実績の修正が必要';$action='review';$reason=$actual['issues'][0]['message'];}
   elseif(!$actual['done']){$state='actual';$label=$actual['changed']?'実績の再確認':'実績の確認';$action='close';$reason=$actual['reason'];}
   elseif($error){$state='calculation_error';$label='計算条件を確認';$action='calculate';$reason=$error;}
   elseif(!$calculated){$state='uncalculated';$label='計算待ち';$action='calculate';}
   else {
    $pending=collect($childTasks)->first(fn($t)=>!$t['done']);
    if($pending&&!$finalized){$state='cap_wait';$label=($pending['waiting']??false)?'上限管理待ち':'上限管理の対応';$action='detail';$reason=$pending['label'].(!empty($pending['party_name'])?'（'.$pending['party_name'].'）':'');}
    elseif($role['role']==='unknown'&&!$finalized){$state='certificate';$label='受給者証を確認';$action='detail';$reason='この月の受給者証と上限管理事業所を確認してください。';}
    elseif(!$finalized){
     try{if($case===null)app(BillingCompletenessGuard::class)->assertDetail($detail);}catch(ValidationException $e){$state='calculation_error';$label='再計算が必要';$action='calculate';$reason=collect($e->errors())->flatten()->first();}
    }elseif(!$submitted){$state='prepared';$label='提出データ作成済';$action='send';}
    elseif(($case?->receipt_status??null)==='rejected'){$state='rejected';$label='受付エラー・訂正待ち';$action='correction';$reason='受付結果のエラー内容を確認してください。';}
    elseif(!$invoice){$state='submitted';$label='提出済・請求書作成待ち';$action='invoice';}
    elseif(!($deliveries->get($id)['done']??false)){$state='invoice';$label='保護者へ配布待ち';$action='deliver';}
    elseif(!$invoice->isPaid()&&(int)$invoice->total_amount>0){$state='unpaid';$label='保護者の入金待ち';$action='payment';}
    elseif(!$this->grantReady($case,$detail,$overview)){$state='grant_wait';$label='国保連の入金待ち';$action='grant';}
    elseif(!($proxies->get($id)['done']??false)){$state='proxy';$label='代理受領通知の配布待ち';$action='proxy';}
    else{$state='complete';$label='入金・通知完了';$action=null;}
   }
   if($submitted&&$state!=='rejected'&&$case?->receipt_status!=='accepted'&&!($overview['steps'][3]['tasks'][0]['done']??false)){
    $acceptance=['status'=>$case?->receipt_status,'needed'=>true];
   }else $acceptance=['status'=>'accepted','needed'=>false];
   $returned=$returns->first(fn($r)=>(int)$r->child_id===$id&&$r->year_month===$month);
   $correction=$corrections->first(fn($r)=>(int)$r->child_id===$id&&$r->original_year_month===$month);
   if($returned&&!$case?->on_hold){$state=$returned->status==='resubmitted'?'resubmission_wait':'resubmission';$label=$returned->status==='resubmitted'?'再請求済・受付結果待ち':'返戻・再請求の対応';$action='correction';$reason=$returned->return_reason;}
   elseif($correction&&!$case?->on_hold&&($actual['done']||$finalized)){$state=$correction->status==='draft'?'correction':'correction_wait';$label=$correction->status==='accepted'?'過誤承認済・訂正内容を確認':($correction->status==='submitted'?'過誤申立・結果待ち':'過誤申立の準備');$action='correction';$reason=$correction->reason;}
   $overpayment=$invoice&&((int)$invoice->paid_amount>(int)$invoice->total_amount)?(int)$invoice->paid_amount-(int)$invoice->total_amount:null;
   if($overpayment&&$state==='complete')$label='入金記録を確認';
   $token=$this->workflow->hash([$id,$month,$actual['hash'],$case?->getRawOriginal(),$detail?->only(['id','total_amount','copayment_amount','copayment_cap_applied','insurance_amount','cap_result_amount','cap_management_result_code']),$invoice?->only(['id','total_amount','paid_amount','payment_status']),array_map(fn($t)=>[$t['key'],$t['token'],$t['done'],$t['event_revision']??0],$childTasks),$deliveries->get($id)['done']??false,$proxies->get($id)['done']??false]);
   $holdReason=BillingBoardPresentation::holdReason((bool)$case?->on_hold,(bool)$finalized,$invoice);
   $rows[]=['can_hold'=>$holdReason===null,'hold_reason'=>$holdReason,'overpayment'=>$overpayment,'name_kana'=>$actual['name_kana']??null,'certificate_suffix'=>$role['certificate_suffix']??null,'child_id'=>$id,'name'=>$actual['name'],'state'=>$state,'label'=>$label,'action'=>$action,'reason'=>$reason,'token'=>$token,
    'returned'=>$returned,'correction'=>$correction,'calculated'=>$calculated,'calculation_hash'=>$calculationHash,'on_hold'=>(bool)$case?->on_hold,'finalized'=>$finalized,'submitted'=>$submitted,'actual'=>$actual,'role'=>$role,'tasks'=>$childTasks,
    'service_type'=>$detail?->service_type,'invoice_id'=>$invoice?->id,'detail_id'=>$detail?->id,'total_amount'=>$detail?->total_amount,'before_cap'=>$detail?->copayment_amount,
    'copayment'=>$detail?->copayment_cap_applied,'insurance'=>$detail?->insurance_amount,'guardian_paid'=>$invoice?->paid_amount,'guardian_total'=>$invoice?->total_amount,
    'proxy_ready'=>(bool)($proxies->get($id)['can_record']??false)&&!($proxies->get($id)['done']??false),'grant_ready'=>$this->grantReady($case,$detail,$overview),'grant_amount'=>$case?->grant_amount,'grant_date'=>$case?->grant_date,'acceptance'=>$acceptance,
    'list_deadline'=>$tomorrow->copy()->day(config('billing_workflow.list_day'))->toDateString(),
    'result_deadline'=>$tomorrow->copy()->day(config('billing_workflow.result_day'))->toDateString()];
  }
  $officeIssues=[];$readyIds=array_column(array_values(array_filter($rows,fn($row)=>$row['action']==='prepare')),'child_id');
  if($period&&$readyIds){
   foreach(app(BillingExportBundleService::class)->validate(BillingClaimScope::select($period,$readyIds)) as $warning){
    if($warning['level']!=='error')continue;
    if(isset($warning['child_id'])){
     foreach($rows as &$row)if($row['child_id']===$warning['child_id']){$row['state']='output_error';$row['label']='提出前の確認';$row['action']='detail';$row['reason']=$warning['message'];}unset($row);
    }else $officeIssues[]=$warning;
   }
  }
  $names=collect($rows)->groupBy('name');$filterCounts=['attention'=>0,'waiting'=>0,'held'=>0,'all'=>count($rows)];
  foreach($rows as &$row){
   $row['filter_group']=BillingBoardPresentation::filter($row);
   if(isset($filterCounts[$row['filter_group']]))$filterCounts[$row['filter_group']]++;
   $row['disambiguation']=null;
   if($names[$row['name']]->count()>1){
    $sameKana=$names[$row['name']]->filter(fn($other)=>(string)$other['name_kana']===(string)$row['name_kana'])->count()>1;
    $row['disambiguation']=$sameKana?($row['certificate_suffix']?'受給者証 …'.$row['certificate_suffix']:'受給者証の登録を確認'):$row['name_kana'];
   }
   $row['display_name']=$row['name'].($row['disambiguation']?'（'.$row['disambiguation'].'）':'');
   unset($row['name_kana'],$row['certificate_suffix'],$row['role']['certificate_suffix']);
  }unset($row);
  $primary=['action'=>null,'label'=>'要対応の児童を確認してください','ids'=>[]];
  foreach(['close'=>'実績を締める','calculate'=>'請求を計算する','prepare'=>'確定して提出データを作る','send'=>'送信したことを記録する','invoice'=>'請求書を作る','deliver'=>'請求書の配布を記録する','proxy'=>'代理受領通知の配布を記録する'] as $action=>$label){
   $available=array_values(array_filter($rows,fn($row)=>$row['action']===$action&&($action!=='calculate'||$row['state']!=='calculation_error')&&($action!=='close'||now('Asia/Tokyo')->toDateString()>$month.'-'.Carbon::parse($month.'-01')->endOfMonth()->format('d'))));
   if($available){$primary=['action'=>$action,'label'=>$label,'ids'=>array_column($available,'child_id')];break;}
  }
  if($primary['action']==='prepare'&&$officeIssues){$issue=$officeIssues[0];$primary=['action'=>'navigate','label'=>isset($issue['date'])?'シフト表を確認する':'事業所の請求設定を確認する','ids'=>[],
   'href'=>isset($issue['date'])?route('shifts.index',['year'=>(int)substr($issue['date'],0,4)]).'#shift-month-'.(int)substr($issue['date'],5,2):route('facility.edit')];}
  if(!$rows)$primary['label']='この月の請求対象はありません';
  elseif(!array_filter($rows,fn($r)=>$r['overpayment']||!in_array($r['state'],['complete','no_claim'],true)))$primary['label']='この月の請求・入金は完了しました';
  elseif(!array_filter($rows,fn($r)=>!$r['on_hold']))$primary['label']='今月は全員を保留しています';
  $exports=$period?BillingExport::where('facility_id',$facility)->where('billing_period_id',$period->id)->where('kind','bundle')->latest('id')->get()->map(fn($e)=>$e->only(['id','file_name','child_ids','is_submitted','submitted_at'])):collect();
  $late=Schema::hasTable('billing_child_cases')?BillingChildCase::where('facility_id',$facility)->where('year_month','<',$month)->whereNull('finalized_at')->with('child:id,name')->get()->map(fn($c)=>['child_id'=>$c->child_id,'name'=>$c->child?->name,'month'=>$c->year_month,'held'=>$c->on_hold])->values():collect();

  return ['filter_counts'=>$filterCounts,'month'=>$month,'month_label'=>BillingMonth::label($month),'required'=>(bool)config('billing_workflow.required',true),'available'=>Schema::hasTable('billing_child_cases'),
   'office_issues'=>$officeIssues,'revision'=>$overview['revision'],'rows'=>$rows,'primary'=>$primary,'exports'=>$exports,'period_id'=>$period?->id,
   'deadline'=>$tomorrow->copy()->day(config('billing_workflow.submission_day'))->toDateString(),'days_left'=>(int)now('Asia/Tokyo')->startOfDay()->diffInDays($tomorrow->copy()->day(config('billing_workflow.submission_day')),false),
   'close_from'=>$tomorrow->toDateString(),'close_target'=>$tomorrow->copy()->day(config('billing_workflow.close_target_day'))->toDateString(),
   'late'=>$late,'returns'=>$returns,'corrections'=>$corrections,'external_facilities'=>$overview['external_facilities'],'legacy'=>$overview];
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
   $row=$rows->get((int)$id);if(!$row)$this->fail('選択した児童がこの事業所・利用月に存在しません。');
   if(!isset($input['tokens'][$id])||!hash_equals($row['token'],$input['tokens'][$id]))$this->fail($row['name'].'の内容が変更されました。最新の内容を確認してください。');
   $selected[]=$row;
  }
  if(!$selected)$this->fail('対象の児童を選択してください。');return $selected;
 }
 public function action(int $facility,string $month,array $input,int $actor):array {
  if(!Schema::hasTable('billing_child_cases'))$this->fail('更新の準備が完了していません。更新ファイルの適用結果を確認してください。');
  return DB::transaction(function()use($facility,$month,$input,$actor){
   Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
   $state=$this->state($facility,$month);$rows=$this->validateRows($state,$input);$action=$input['action'];$data=$input['data']??[];
   // Upgrade valid legacy signatures before any source mutation. Other children's confirmations remain current.
   $this->workflow->upgradeValidEvidence($facility,$month);
   foreach($rows as $row){
    $case=$this->getCase($facility,$month,$row['child_id']);
    if($action==='hold'){
     if($row['finalized'])$this->fail($row['name'].'は確定済みです。保留にせず訂正手続を使ってください。');
     $invoice=$row['invoice_id']?GuardianInvoice::find($row['invoice_id']):null;
     if(BillingBoardPresentation::hasPayment($invoice))$this->fail('入金記録があるため保留できません。入金・訂正内容を確認してください。');
     if(trim($data['reason']??'')==='')$this->fail('月遅れにする理由を入力してください。');
     $case->fill(['on_hold'=>true,'hold_reason'=>$data['reason'],'held_at'=>now()]);
    }elseif($action==='release'){
     if(!$case->on_hold)$this->fail('この児童は保留中ではありません。');
     $case->on_hold=false; // Retain the reason and held date in audit/history.
    }elseif($action==='close'){
     if($row['on_hold']||$row['finalized']||$row['actual']['issues'])$this->fail($row['name'].'の実績を先に修正してください。');
     if(now('Asia/Tokyo')->toDateString()<$state['close_from'])$this->fail('実績は'.$state['close_from'].'から締められます。');
     $case->fill(['closed_hash'=>$row['actual']['hash'],'closed_snapshot'=>$row['actual']['snapshot'],'closed_at'=>now(),'last_error'=>null,'error_hash'=>null]);
    }elseif($action==='calculate'){
     if($row['on_hold']||$row['finalized']||!$row['actual']['done'])$this->fail($row['name'].'の実績を確認して締めてください。');
     try{
      app(BillingCalculationService::class)->calculateMonthlyBilling($facility,$month,[$row['child_id']]);
      $this->catalog=[];
      $case->fill(['calculated_hash'=>$this->calculationHash($facility,$month,$row['child_id'],$row['actual']['hash']),'last_error'=>null,'error_hash'=>null]);
     }catch(ValidationException $e){$this->catalog=[];$case->fill(['last_error'=>collect($e->errors())->flatten()->first(),'error_hash'=>$this->calculationHash($facility,$month,$row['child_id'],$row['actual']['hash'])]);}
    }elseif($action==='receipt'){
     if(!$row['submitted'])$this->fail('実際の送信を記録してから受付結果を記録してください。');
     $case->fill(['receipt_status'=>$data['receipt_status'],'receipt_date'=>$data['date']]);
    }elseif($action==='payment'){
     if(!$row['invoice_id']||!$row['finalized']||$row['on_hold'])$this->fail('確定した請求書を確認してください。');
     if(count($rows)!==1)$this->fail('保護者の入金は児童ごとに確認してください。');
     $invoice=GuardianInvoice::where('facility_id',$facility)->where('child_id',$row['child_id'])->lockForUpdate()->findOrFail($row['invoice_id']);
     $amount=(int)$data['amount'];if($amount<(int)$invoice->paid_amount)$this->fail('累計入金額を減らす場合は訂正内容の確認が必要です。請求書の入金履歴を確認してください。');if($amount>(int)$invoice->total_amount)$this->fail('請求額を超える入金です。過入金の内容を確認してください。');
     $invoice->update(['paid_amount'=>$amount,'paid_at'=>$amount>0?$data['date']:null,'payment_status'=>$amount===0?'unpaid':($amount===(int)$invoice->total_amount?'paid':'partial')]);
    }elseif($action==='grant'){
     if(!$row['submitted'])$this->fail('提出済みの請求に対して入金を記録してください。');
     if(count($rows)!==1)$this->fail('国保連の入金は児童ごとの金額を確認して記録してください。');
     if((int)$data['amount']!==(int)$row['insurance']&&trim($data['reason']??'')==='')$this->fail('請求額と入金額の差の理由を記録してください。');
     $case->fill(['grant_amount'=>$data['amount'],'grant_date'=>$data['date']]);
     AuditLog::record('billing.grant_received',$case,null,['amount'=>$data['amount'],'date'=>$data['date'],'difference_reason'=>$data['reason']??null]);
    }elseif(!in_array($action,['prepare','send','invoice','deliver','proxy','payment'],true))$this->fail('この操作は利用できません。');
    if(in_array($action,['hold','release','close','calculate','receipt','grant'],true)){$case->revision=(int)$case->revision+1;$case->save();}
   }
   if($action==='calculate')$this->reconcileSelf($facility,$month,$actor);
   if($action==='prepare')return $this->prepare($facility,$month,$rows,$actor,$data);
   if($action==='send')$this->send($facility,$month,$rows,(int)($data['export_id']??0),$data['date']);
   if($action==='invoice'){
    foreach($rows as $row)if(!$row['finalized']||$row['on_hold'])$this->fail($row['name'].'の金額を先に確定してください。');
    $period=BillingPeriod::where('facility_id',$facility)->where('year_month',$month)->sole();
    $invoices=app(GuardianInvoicePdfService::class)->createInvoicesFromBillingPeriod(BillingClaimScope::select($period,array_column($rows,'child_id')));
    if(count($invoices)!==count($rows))$this->fail('保護者が未登録の児童がいます。児童の記録で請求先を登録してください。');
   }
   if(in_array($action,['deliver','proxy'],true))$this->recordDelivery($facility,$month,$rows,$action,$data,$actor);
   return ['message'=>'選択した'.count($rows).'名の処理を記録しました。'];
  });
 }
 public function updateActual(int $facility,string $month,\App\Models\UsageRecord $record,array $input):void {
  if(!Schema::hasTable('billing_child_cases'))$this->fail('更新の準備が完了していません。更新ファイルの適用結果を確認してください。');
  DB::transaction(function()use($facility,$month,$record,$input){
   Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
   abort_unless($record->facility_id===$facility&&$record->child_id===(int)$input['child_id']&&$record->date->format('Y-m')===$month,404);
   $this->validateRows($this->state($facility,$month),['child_ids'=>[$record->child_id],'tokens'=>[$record->child_id=>$input['token']]]);
   if(BillingClaimScope::locked($facility,$month,$record->child_id))$this->fail('この児童の請求は確定済みです。訂正手続を利用してください。');
   $this->workflow->upgradeValidEvidence($facility,$month);
   $context=$record->billing_context??[];if(array_key_exists('shortening_reason',$context)||$input['shortening_reason']!=='none')$context['shortening_reason']=$input['shortening_reason'];
   $school=[];
   if(array_key_exists('school_day',$input)){
    if($input['school_day']!==null&&\App\Services\ChildServiceType::forDate($facility,$record->child_id,$record->date->format('Y-m-d'))['type']!=='houday')$this->fail('学校日・休業日の設定は放課後等デイサービスの実績で行ってください。');
    $key=['facility_id'=>$facility,'child_id'=>$record->child_id,'date'=>$record->date->format('Y-m-d')];
    $previous=DB::table('child_school_days')->where($key)->first();
    if($input['school_day']===null)DB::table('child_school_days')->where($key)->delete();
    else{DB::table('child_school_days')->updateOrInsert($key,['is_school_day'=>$input['school_day'],'updated_by'=>auth()->user()?->staff?->id,'created_at'=>$previous?->created_at??now(),'updated_at'=>now()]);$school=['is_school_day'=>(bool)$input['school_day']];}
    DB::table('school_calendar_months')->insertOrIgnore(['facility_id'=>$facility,'month'=>$month,'revision'=>0,'created_at'=>now(),'updated_at'=>now()]);
    $revision=DB::table('school_calendar_months')->where('facility_id',$facility)->where('month',$month)->lockForUpdate()->first();
    DB::table('school_calendar_months')->where('id',$revision->id)->update(['revision'=>(int)$revision->revision+1,'updated_at'=>now()]);
    AuditLog::record('billing.child_school_day_changed',$record,['is_school_day'=>$previous?->is_school_day],['is_school_day'=>$input['school_day']]);
   }
   $record->update(collect($input)->only(['check_in_time','check_out_time','status','billing_target','pickup_done','dropoff_done'])->all()+['billing_context'=>$context]+$school);
  });
 }
 private function prepare(int $facility,string $month,array $rows,int $actor,array $data):array {
  foreach($rows as $row)if($row['action']!=='prepare')$this->fail($row['name'].'は提出準備が完了していません。');
  $all=$this->state($facility,$month)['rows'];$selectedIds=array_column($rows,'child_id');
  foreach($all as $other){
   if($other['finalized']||$other['state']==='no_claim')continue;
   $case=$this->getCase($facility,$month,$other['child_id']);
   if(!$case->exists){
    if($other['actual']['done'])$case->fill(['closed_hash'=>$other['actual']['hash'],'closed_snapshot'=>$other['actual']['snapshot'],'closed_at'=>now()]);
    if($other['calculated'])$case->calculated_hash=$other['calculation_hash'];
    $case->save();
   }
   if(!in_array($other['child_id'],$selectedIds,true)&&!$other['on_hold']&&$other['action']!=='prepare'){
    if(trim($data['reason']??'')===''||!isset($data['defer_tokens'][$other['child_id']])||!hash_equals($other['token'],$data['defer_tokens'][$other['child_id']]))$this->fail($other['name'].'を今回は含めません。保留の理由を入力するか、その児童の確認を先に完了してください。');
    $case->fill(['on_hold'=>true,'hold_reason'=>$data['reason'],'held_at'=>now(),'revision'=>(int)$case->revision+1])->save();
   }
  }
  $period=BillingPeriod::where('facility_id',$facility)->where('year_month',$month)->lockForUpdate()->sole();
  $scoped=BillingClaimScope::select($period,array_column($rows,'child_id'));
  $scoped->processingMonth=max(str_replace('-','',Carbon::parse($month.'-01')->addMonth()->format('Y-m')),now('Asia/Tokyo')->format('Ym'));
  app(BillingCompletenessGuard::class)->assertPeriod($scoped);
  $warnings=app(BillingExportBundleService::class)->validate($scoped);
  $errors=array_column(array_values(array_filter($warnings,fn($w)=>$w['level']==='error')),'message');
  if($errors)$this->fail(implode("\n",$errors));
  foreach($rows as $row){$case=$this->getCase($facility,$month,$row['child_id']);$case->fill(['finalized_at'=>now(),'revision'=>(int)$case->revision+1])->save();
   $detail=$period->billingDetails()->where('child_id',$row['child_id'])->sole();$detail->update(['status'=>'confirmed']);}
  if(!$period->isLocked())$period->update(['status'=>'confirmed','confirmed_by'=>auth()->user()?->staff?->id]);
  $export=app(BillingExportBundleService::class)->generateBundle($scoped,$actor);
  AuditLog::record('billing.batch_prepared',$export,null,['child_ids'=>array_column($rows,'child_id'),'sha256'=>$export->content_sha256]);
  return ['message'=>count($rows).'名の請求金額を確定し、提出用ZIPを作成しました。外部の受付システムで送信してください。','export_id'=>$export->id];
 }
 private function send(int $facility,string $month,array $rows,int $exportId,string $date):void {
  $export=BillingExport::where('facility_id',$facility)->whereHas('billingPeriod',fn($q)=>$q->where('year_month',$month))->where('kind','bundle')->lockForUpdate()->findOrFail($exportId);
  $ids=array_column($rows,'child_id');sort($ids);$expected=$export->child_ids??[];sort($expected);
  if($ids!==$expected)$this->fail('送信したZIPに含まれる児童と選択した児童が一致しません。ZIP単位で記録してください。');
  if(!Storage::disk('local')->exists($export->file_path)||!hash_equals((string)$export->content_sha256,hash_file('sha256',Storage::disk('local')->path($export->file_path))))$this->fail('作成した提出ファイルを確認できません。送信済みにせず、出力履歴を確認してください。');
  foreach($rows as $row){if(!$row['finalized']||$row['on_hold'])$this->fail('確定済みの請求だけ送信記録を付けられます。');
   $case=$this->getCase($facility,$month,$row['child_id']);$case->fill(['finalized_at'=>$case->finalized_at??now(),'submitted_at'=>$date.' 00:00:00','revision'=>(int)$case->revision+1])->save();
   BillingDetail::whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facility)->where('year_month',$month))->where('child_id',$row['child_id'])->get()->each(fn($d)=>$d->update(['status'=>'submitted']));}
  if(!$export->is_submitted)$export->update(['is_submitted'=>true,'submitted_at'=>$date.' 00:00:00']);
  $export->billingPeriod->update(['status'=>'submitted','submitted_at'=>$date.' 00:00:00']);
  AuditLog::record('billing.batch_sent',$export,null,['child_ids'=>$ids,'date'=>$date]);
 }
 private function recordDelivery(int $facility,string $month,array $rows,string $action,array $data,int $actor):void {
  foreach($rows as $row){
   $state=$this->workflow->overview($facility,$month,false);
   $task=$action==='deliver'?collect($state['steps'][4]['tasks'])->firstWhere('child_id',$row['child_id']):collect($state['later']['proxy'])->firstWhere('child_id',$row['child_id']);
   if(!$task)$this->fail('対象の書類がありません。');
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
