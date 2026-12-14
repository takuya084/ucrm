<?php
namespace App\Services\Billing;

use App\Models\RecipientCertificate;
use Illuminate\Support\Collection;

/** Read-only repair destinations. Never selects a different certificate or changes a bill. */
final class BillingBoardRemedies
{
 public function certificates(int $facility,array $childIds):Collection {
  return RecipientCertificate::whereIn('child_id',$childIds)->whereHas('child',fn($q)=>$q->where('facility_id',$facility))
   ->orderBy('id')->get(['id','child_id','valid_from','valid_to','status','service_type','monthly_limit'])->groupBy('child_id');
 }
 public function enrich(array $row,string $month,Collection $certificates):array {
  if(empty($row['issue']))return $row;
  $code=$row['issue']['code'];$id=$row['child_id'];
  $date=$row['issue']['values']['date']??collect($row['actual']['snapshot'][0]??[])->filter(fn($r)=>($r['billing_target']??false)&&in_array($r['status'],['attended','absent_notice'],true))->pluck('date')->sort()->first()??$month.'-01';
  if(in_array($code,['certificate_unavailable','certificate_missing_date','certificate_overlap','certificate_service_type'],true)){
   $row['issue']['target_date']=$date;
   $nearest=$certificates->sortBy(fn($certificate)=>[
    $this->distance($certificate,$date),$certificate->valid_from?->format('Y-m-d')??'0001-01-01',$certificate->id,
   ])->take(5);
   $row['issue']['certificates']=$nearest->map(fn($c)=>[
    'valid_from'=>$c->valid_from?->format('Y-m-d'),'valid_to'=>$c->valid_to?->format('Y-m-d'),
    'status'=>BillingGuide::text(in_array($c->status,['active','expired','pending'],true)?'certificate_status_'.$c->status:'check_record'),
    'href'=>route('children.certificates.edit',['child'=>$id,'certificate'=>$c->id,'billing_month'=>$month]),
   ])->values()->all();
   $row['issue']['fixes']=[['label'=>BillingGuide::text('certificate_add'),'when'=>BillingGuide::text('certificate_when_add'),
    'href'=>route('children.certificates.create',['child'=>$id,'billing_month'=>$month])]];
   if($nearest->isNotEmpty())$row['issue']['fixes'][]=['label'=>BillingGuide::text('certificate_fix_dates'),'when'=>BillingGuide::text('certificate_when_dates'),
    'href'=>route('children.certificates.edit',['child'=>$id,'certificate'=>$nearest->first()->id,'billing_month'=>$month])];
  }
  $field=match($code){
   'certificate_number_missing'=>'certificate_number','municipality_code_invalid'=>'municipality_code',
   'certificate_starts_later'=>'valid_from','certificate_expired_for_month'=>'valid_to',
   'quantity_at_limit'=>'monthly_limit',default=>null,
  };
  $selected=$certificates->firstWhere('id',$row['role']['certificate_id']??null);
  if($field&&$selected){
   $row['issue']['fixes'][0]['href']=route('children.certificates.edit',['child'=>$id,'certificate'=>$selected->id,'billing_month'=>$month]).'#certificate-'.$field;
  }
  if($code==='child_kana_missing'){
   $row['issue']['fixes']=[['label'=>'児童のふりがなを確認','when'=>'原簿の読みと照合してください。','href'=>route('children.edit',$id).'#child-kana']];
  }
  if(in_array($code,['planned_support_missing','planned_time_missing'],true)){
   $row['issue']['fixes']=[['label'=>'該当日の支援計画を確認','when'=>'利用日に有効な計画と時間帯を照合してください。','href'=>route('children.show',['child'=>$id,'tab'=>'plan'])]];
  }
  if($code==='paid_copayment_change'&&$row['invoice_id']){
   $row['issue']['source_comparison']=['available'=>$row['issue']['source_comparison_available']??false,'labels'=>$row['issue']['changed_sources']??[]];
   $fixes=[['label'=>BillingGuide::text('correction_actual_link'),'when'=>BillingGuide::text('correction_when_inputs'),'href'=>route('usage-records.index',['date'=>$date,'billing_month'=>$month,'child_id'=>$id]).'#usage-'.$id]];
   if($selected)$fixes[]=['label'=>BillingGuide::text('correction_certificate_link'),'when'=>BillingGuide::text('correction_when_inputs'),'href'=>route('children.certificates.edit',['child'=>$id,'certificate'=>$selected->id,'billing_month'=>$month])];
   $fixes[]=['label'=>BillingGuide::text('correction_cap_link'),'when'=>BillingGuide::text('correction_when_inputs'),'href'=>route('billing.cap-management.index',['month'=>$month,'child_id'=>$id]).'#cap-'.$id];
   $fixes[]=['label'=>BillingGuide::text('correction_start_link'),'when'=>BillingGuide::text('correction_when_right'),'href'=>route('billing.board.invoice-correction',$row['invoice_id'])];
   $row['issue']['fixes']=$fixes;
  }
  if($row['state']==='invoice_correction'&&$row['invoice_id'])$row['issue']['fixes']=[['label'=>BillingGuide::text('correction_title'),'when'=>BillingGuide::text('correction_when_right'),'href'=>route('billing.board.invoice-correction',$row['invoice_id'])]];
  if($code==='quantity_exceeded'){
   $row['issue']['fixes'][0]['href']=route('usage-records.index',['date'=>$date,'billing_month'=>$month,'child_id'=>$id]).'#usage-'.$id;
   if($selected)$row['issue']['fixes'][1]['href']=route('children.certificates.edit',['child'=>$id,'certificate'=>$selected->id,'billing_month'=>$month]).'#certificate-monthly_limit';
  }
  return $row;
 }
 private function distance(RecipientCertificate $certificate,string $date):int {
  $from=$certificate->valid_from?->format('Y-m-d');$to=$certificate->valid_to?->format('Y-m-d');
  if($from&&$from>$date)return (int)\Carbon\Carbon::parse($date)->diffInDays($from);
  if($to&&$to<$date)return (int)\Carbon\Carbon::parse($to)->diffInDays($date);
  return 0;
 }
}
