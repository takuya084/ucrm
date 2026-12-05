<?php
namespace App\Services\Billing;

use App\Models\{AuditLog,Facility,GuardianInvoice,GuardianInvoiceCorrectionEvent,Staff};
use Illuminate\Support\Facades\{DB,Schema};

/** Guardian-facing correction ledger. Does not recalculate, alter or transmit a government claim. */
final class GuardianInvoiceCorrection
{
 public const MONEY_FIELDS=['billing_detail_id','guardian_id','child_id','facility_id','year_month','copayment_amount','other_charges','total_amount','paid_amount','paid_at','payment_status','payment_method','due_date','notes'];
 public function original(GuardianInvoice $invoice):array {return $invoice->only(self::MONEY_FIELDS);}
 private function source(GuardianInvoice $invoice):string {return app(BillingWorkflow::class)->hash($this->original($invoice));}
 public function state(int $facility,GuardianInvoice $invoice,?\Illuminate\Support\Collection $loadedEvents=null):array {
  abort_unless($invoice->facility_id===$facility,403);
  $available=Schema::hasTable('guardian_invoice_correction_events');
  $events=$loadedEvents??($available?GuardianInvoiceCorrectionEvent::where('facility_id',$facility)->where('guardian_invoice_id',$invoice->id)->orderBy('id')->get():collect());
  $reversed=$events->where('kind','reversed')->pluck('payload.target_id');
  $effective=$events->reject(fn($e)=>$reversed->contains($e->id));
  $proposal=$events->where('kind','opened')->last();$related=$proposal?$events->where('parent_id',$proposal->id):collect();
  $paid=(int)$invoice->paid_amount+(int)$effective->where('kind','payment')->sum(fn($e)=>(int)$e->payload['amount'])-(int)$effective->where('kind','refund')->sum(fn($e)=>(int)$e->payload['amount']);
  $closed=(int)($related->where('kind','closed')->last()?->id??0)>(int)($related->where('kind','reversed')->last()?->id??0);$cancelled=$related->contains('kind','cancelled');
  $before=(int)$invoice->copayment_amount;
  foreach($events->where('kind','opened') as $version)if($events->contains(fn($e)=>$e->parent_id===$version->id&&$e->kind==='closed'))$before=(int)$version->payload['after'];
  $after=$proposal&&!$cancelled?(int)$proposal->payload['after']:$before;$total=$after+(int)$invoice->other_charges;
  $originalChanged=$events->first()&&!hash_equals((string)$events->first()->payload['source_hash'],$this->source($invoice));
  $history=$events->map(fn($e)=>['event_id'=>$e->id,'superseded'=>$reversed->contains($e->id),'can_reverse'=>$proposal!==null&&!$cancelled&&in_array($e->kind,['payment','refund','notified'],true)&&!$reversed->contains($e->id),'kind'=>$e->kind,'label'=>BillingGuide::text('correction_event_'.$e->kind),'recorded_at'=>$e->created_at->timezone('Asia/Tokyo')->format('Y/m/d H:i'),
   'actor'=>$e->payload['actor'],'reason'=>$e->payload['reason']??null,'date'=>$e->payload['date']??null,'amount'=>$e->payload['amount']??null,
   'before'=>$e->payload['before']??null,'after'=>$e->payload['after']??null])->values()->all();
  $token=app(BillingWorkflow::class)->hash([$this->source($invoice),$events->modelKeys()]);
  $nextKind=(!$proposal||$closed||$cancelled)?'opened':(!$effective->where('parent_id',$proposal?->id)->contains('kind','notified')?'notified':($total>$paid?'payment':($total<$paid?'refund':'closed')));
  $nextKey=['opened'=>'correction_open','notified'=>'correction_notified','payment'=>'correction_payment','refund'=>'correction_refund','closed'=>'correction_close'][$nextKind];
  return ['next_kind'=>$nextKind,'next_label'=>BillingGuide::text($nextKey),'next_guide'=>$nextKind==='opened'?'correction_open':'correction_'.$nextKind,'available'=>$available,'token'=>$token,'proposal_id'=>$proposal?->id,'open'=>$proposal!==null&&!$closed&&!$cancelled,'closed'=>$closed,'cancelled'=>$cancelled,'original_changed'=>(bool)$originalChanged,
   'before'=>$before,'after'=>$after,'total'=>$total,'paid'=>$paid,'balance'=>$total-$paid,'notified'=>$effective->where('parent_id',$proposal?->id)->contains('kind','notified'),
   'cash_recorded'=>$effective->where('parent_id',$proposal?->id)->contains(fn($e)=>in_array($e->kind,['payment','refund'],true)),'history'=>$history];
 }
 public function proposal(int $facility,GuardianInvoice $invoice):array {
  abort_unless($invoice->facility_id===$facility,403);
  $row=collect(app(BillingBoard::class)->state($facility,$invoice->year_month)['rows'])->firstWhere('child_id',$invoice->child_id);
  $issue=$row['issue']??null;
  $after=($issue['code']??null)==='paid_copayment_change'&&is_numeric($issue['values']['after']??null)?(int)$issue['values']['after']:(int)$invoice->copayment_amount;
  return ['after'=>$after,'issue'=>$issue,'row_token'=>$row['token']??null];
 }
 public function record(int $facility,GuardianInvoice $invoice,array $input,int $actor):void {
  abort_unless($invoice->facility_id===$facility,403);
  if(!Schema::hasTable('guardian_invoice_correction_events'))IssueCatalog::raise('board_upgrade_required');
  DB::transaction(function()use($facility,$invoice,$input,$actor){
   Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
   $invoice=GuardianInvoice::where('facility_id',$facility)->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
   $state=$this->state($facility,$invoice);if(!hash_equals($state['token'],$input['token']))IssueCatalog::raise('task_changed');
   if($state['original_changed'])IssueCatalog::raise('correction_original_changed');
   $staff=Staff::where('facility_id',$facility)->where('user_id',$actor)->firstOrFail();
   $kind=$input['kind'];$payload=['actor'=>$staff->name,'source_hash'=>$this->source($invoice),'reason'=>trim($input['reason']??'')];$parent=$state['proposal_id'];
   if($kind==='opened'){
    if($state['open'])IssueCatalog::raise('correction_already_open');
    if($payload['reason']==='')IssueCatalog::raise('correction_reason_required');
    if(!isset($input['after'])||(int)$input['after']<0||(int)$input['after']>1000000000)IssueCatalog::raise('correction_amount_invalid');
    $proposal=$this->proposal($facility,$invoice);
    if(!isset($input['row_token'])||!hash_equals((string)$proposal['row_token'],(string)$input['row_token'])||(int)$input['after']!==$proposal['after'])IssueCatalog::raise('task_changed');
    $parent=null;$payload+=['before'=>$state['before'],'after'=>(int)$input['after'],'original'=>$this->original($invoice)];
   }elseif($kind==='reversed'){
    if(!$state['proposal_id']||$state['cancelled']||$payload['reason']==='')IssueCatalog::raise('correction_reason_required');
    $target=GuardianInvoiceCorrectionEvent::where('facility_id',$facility)->where('guardian_invoice_id',$invoice->id)->whereKey($input['target_id']??0)->first();
    $entry=$target?collect($state['history'])->firstWhere('event_id',$target->id):null;
    if(!$entry||!$entry['can_reverse'])IssueCatalog::raise('correction_not_open');
    $payload['target_id']=$target->id;
   }else{
    if(!$state['open']||(int)($input['proposal_id']??0)!==(int)$state['proposal_id'])IssueCatalog::raise('correction_not_open');
    if(in_array($kind,['notified','payment','refund'],true)){
     $date=$input['date']??null;
     if(!is_string($date)||!\Carbon\Carbon::hasFormat($date,'Y-m-d')||$date>now('Asia/Tokyo')->toDateString())IssueCatalog::raise('actual_date_invalid');
     $payload['date']=$date;
    }
    if(in_array($kind,['payment','refund'],true)){
     if(!$state['notified'])IssueCatalog::raise('correction_notify_first');
     $amount=(int)($input['amount']??0);$maximum=$kind==='payment'?$state['balance']:min(-$state['balance'],max(0,$state['paid']));
     if($amount<=0||$amount>$maximum)IssueCatalog::raise('correction_cash_invalid',['maximum'=>max(0,$maximum)]);
     $payload['amount']=$amount;
    }elseif($kind==='closed'){
     if(!$state['notified']||$state['balance']!==0)IssueCatalog::raise('correction_not_settled');
    }elseif($kind==='cancelled'){
     if($state['cash_recorded'])IssueCatalog::raise('correction_cash_cannot_cancel');
     if($payload['reason']==='')IssueCatalog::raise('correction_reason_required');
    }elseif($kind!=='notified')IssueCatalog::raise('action_unavailable');
   }
   $event=GuardianInvoiceCorrectionEvent::create(['facility_id'=>$facility,'guardian_invoice_id'=>$invoice->id,'parent_id'=>$parent,'actor_id'=>$actor,'kind'=>$kind,'payload'=>$payload]);
   AuditLog::record('billing.invoice_correction_'.$kind,$event,null,['guardian_invoice_id'=>$invoice->id,'parent_id'=>$parent,'kind'=>$kind]);
  });
 }
}
