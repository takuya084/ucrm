<?php
namespace App\Services\Billing;
use App\Models\{BillingDetail,Facility,RecipientCertificate,SupportPlan};
/** Fingerprints identify a changed source only when an earlier comparison really exists. */
final class BillingCalculationEvidence {
 public function capture(int $facility,string $month,int $child,string $actual):array {
  $certificates=RecipientCertificate::where('child_id',$child)->whereHas('child',fn($q)=>$q->where('facility_id',$facility))->orderBy('id')->get()->filter(fn($c)=>\App\Services\RecipientCertificateSelection::eligible($c)&&(!$c->valid_from||$c->valid_from->format('Y-m')<=$month)&&(!$c->valid_to||$c->valid_to->format('Y-m')>=$month))->map(fn($c)=>$c->only(['id','status','valid_from','valid_to','certificate_number','service_type','copayment_rate','copayment_cap_monthly','monthly_limit','is_free_of_charge','is_cap_management_target','cap_managing_facility_id','cap_managing_external_facility_id']))->values()->all();
  $detail=BillingDetail::where('child_id',$child)->whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facility)->where('year_month',$month))->first();
  $cap=$detail?->only(['cap_management_result_code','cap_managing_facility_code','cap_result_amount','copayment_cap_applied']);
  $plans=SupportPlan::where('child_id',$child)->whereHas('child',fn($q)=>$q->where('facility_id',$facility))->where('plan_date','<=',\Carbon\Carbon::parse($month.'-01')->endOfMonth()->toDateString())->orderBy('id')->get()->map(fn($p)=>$p->only(['id','valid_from','valid_to','planned_start_time','planned_end_time','planned_duration_minutes','extension_plan','guardian_agreement','guardian_agreement_date']))->all();
  $hash=fn($data)=>app(BillingWorkflow::class)->hash($data);
  return ['actual'=>$actual,'certificate'=>$hash($certificates),'cap'=>$hash($cap),'plan'=>$hash($plans)];
 }
 public function compare(?array $before,array $current):array {
  return ['source_comparison_available'=>$before!==null,'changed_sources'=>$before===null?[]:array_values(array_filter(array_keys($current),fn($key)=>isset($before[$key])&&!hash_equals($before[$key],$current[$key])))];
 }
}
