<?php
namespace App\Services\Billing;
use App\Models\{UsageRecord,SupportPlan};
use App\Services\SchoolDayCalendar;
use Illuminate\Validation\ValidationException;

/** Shared by calculation, review and export. All time quantities are whole minutes. */
class BillingTimeAssessment {
 private function canonical(mixed $value):mixed {
  if(!is_array($value))return $value;
  if(!array_is_list($value))ksort($value);
  return array_map(fn($item)=>$this->canonical($item),$value);
 }
 public function plan(UsageRecord $record,?\Illuminate\Support\Collection $plans=null): ?SupportPlan {
  $date=$record->date->format('Y-m-d');
  if($plans!==null)return $plans
   ->filter(fn($p)=>$p->plan_date->toDateString()<=$date&&(!$p->valid_from||$p->valid_from->toDateString()<=$date)&&(!$p->valid_to||$p->valid_to->toDateString()>=$date))
   ->sortByDesc(fn($p)=>[$p->plan_date->toDateString(),$p->id])->first();
  return $record->child->supportPlans()->where('plan_date','<=',$date)
   ->where(fn($q)=>$q->whereNull('valid_from')->orWhere('valid_from','<=',$date))
   ->where(fn($q)=>$q->whereNull('valid_to')->orWhere('valid_to','>=',$date))->orderByDesc('plan_date')->orderByDesc('id')->first();
 }
 public static function maximum(array $rules,bool $school):int {
  return $school?$rules['school_max_minutes']:$rules['holiday_max_minutes'];
 }
 public static function requiredStaff(array $rules,int $children):int {
  return $rules['staff_base']+max(0,(int)ceil(($children-$rules['staff_child_step'])/$rules['staff_child_step']));
 }
 private function fail(UsageRecord $r,string $code): never {
  $values=['date'=>$r->date->format('Y-m-d')];
  $reason=$code==='planned_support_missing'?'planned_time_missing':'billing_time_unconfirmed';
  throw new \App\Exceptions\BaseCodeResolutionException($reason,IssueCatalog::message($code,$values),$code,$values);
 }
 public static function minute(?string $time): ?int {
  if(!$time||!preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::00)?$/D',$time,$m))return null;
  return (int)$m[1]*60+(int)$m[2];
 }
 public function schedule(?SupportPlan $plan,bool $school): ?array {
  if(!$plan)return null;
  $ep=$plan->extension_plan??[];$day=$ep[$school?'school_day':'holiday']??[];
  $specific=$day['enabled']??false;
  return ['planned_start_time'=>$specific?($day['start_time']??null):$plan->planned_start_time,
   'planned_end_time'=>$specific?($day['end_time']??null):$plan->planned_end_time,
   'planned_duration_minutes'=>$specific?($day['minutes']??null):$plan->planned_duration_minutes,
   'extension_plan'=>$specific?array_replace($ep,['before_minutes'=>$day['before_minutes']??0,'after_minutes'=>$day['after_minutes']??0]):$ep];
 }
 public function assess(UsageRecord $record,string $serviceType): array {
  $date=$record->date->format('Y-m-d');$version=app(BillingRules::class)->forDate($record->facility_id,$date);$rules=$version->rules;
  $plan=$this->plan($record);
  $school=$serviceType==='houday'?SchoolDayCalendar::value($record->facility_id,$record->child_id,$date):false;
  if($serviceType==='houday'&&$school===null)$this->fail($record,'school_day_time_unknown');
  $schedule=$this->schedule($plan,(bool)$school);$planned=(int)($schedule['planned_duration_minutes']??0);
  if($planned<=0)$this->fail($record,'planned_support_missing');
  $maximum=self::maximum($rules,(bool)$school);$base=min($planned,$maximum);
  $context=$record->billing_context??[];$in=self::minute($record->check_in_time);$out=self::minute($record->check_out_time);
  if(($in===null)!==($out===null)||($in!==null&&$out<=$in))$this->fail($record,'actual_time_invalid');
  $reason=$context['shortening_reason']??'none';
  if(!in_array($reason,['none','user','school','traffic','facility'],true))$this->fail($record,'shortening_reason_invalid');
  $actual=$in!==null?$out-$in:null;
  $planIn=self::minute($schedule['planned_start_time']??null);$planOut=self::minute($schedule['planned_end_time']??null);
  if(($context['extension_requested']??false)&&$in!==null&&$planIn!==null&&$planOut!==null)$actual=max(0,min($out,$planOut)-max($in,$planIn));
  if($actual!==null&&$actual<$base&&$reason==='none')$this->fail($record,'shortening_reason_missing');
  if(isset($context['actual_support_minutes'])){
   if($actual===null||(int)$context['actual_support_minutes']<0||(int)$context['actual_support_minutes']>$actual)$this->fail($record,'support_outside_attendance');
   $actual=(int)$context['actual_support_minutes'];
  }
  if($actual!==null&&$actual<$base&&$reason==='none')$this->fail($record,'support_shortening_missing');
  if($reason==='facility') {
   if($actual===null)$this->fail($record,'facility_shortening_time_missing');
   $base=min($base,$actual);
  }
  if($base<$rules['minimum_base_minutes']&&!($actual!==null&&$planned>=$rules['minimum_base_minutes']&&in_array($reason,['user','school','traffic'],true)))$this->fail($record,'support_minimum_unmet');
  $result=['version_id'=>$version->id,'evidence_hash'=>hash('sha256',json_encode($this->canonical([$record->date->format('Y-m-d'),$record->status,$record->check_in_time,$record->check_out_time,$record->pickup_done,$record->dropoff_done,$record->billing_target,$context,$plan?->getAttributes(),$version->rules]),JSON_THROW_ON_ERROR)),'base_minutes'=>$base,'extension_minutes'=>0,'extension_tier'=>null,'band'=>null];
  if(!($context['extension_requested']??false))return $result;
  $ep=$schedule['extension_plan']??[];
  if(!($ep['enabled']??false)||trim($ep['reason']??'')===''||!$plan->guardian_agreement||!$plan->guardian_agreement_date||$plan->guardian_agreement_date->format('Y-m-d')>$date)$this->fail($record,'extension_plan_missing');
  if(($ep['model']??'standard')!=='standard')$this->fail($record,'extension_model_unsupported');
  if($planned!==$maximum||$planIn===null||$planOut===null||$planOut-$planIn!==$planned)$this->fail($record,'extension_base_plan_invalid');
  if($in===null||$actual<=0||$base<$maximum)$this->fail($record,'extension_actual_missing');
  if(!($context['extension_confirmed']??false)||!($context['transport_excluded']??false)||!($context['requirements_confirmed']??false))$this->fail($record,'extension_requirements_missing');
  if((int)($context['opening_minutes']??0)<$rules['opening_minimum_minutes'])$this->fail($record,'extension_opening_unmet');
  $band=$ep['band']??'ordinary';if(!in_array($band,['ordinary','medical'],true))$this->fail($record,'extension_band_invalid');
  $total=0;
  foreach(['before','after'] as $side) {
   $scheduled=(int)($ep[$side.'_minutes']??0);$provided=(int)($context[$side.'_minutes']??0);
   if($scheduled<0||$provided<0||($scheduled>0&&$scheduled<$rules['extension_plan_minimum']))$this->fail($record,'extension_plan_too_short');
   if(!$provided)continue;
   if(!$scheduled)$this->fail($record,'extension_side_unplanned');
   $available=$side==='before'?max(0,min($out,$planIn)-$in):max(0,$out-max($in,$planOut));
   if($provided>$available)$this->fail($record,'extension_outside_attendance');
   if($provided<$rules['extension_plan_minimum']&&($context['extension_shortening_reason']??'none')!=='user')$this->fail($record,'extension_shortening_missing');
   $children=(int)($context[$side.'_children']??0);$staff=(int)($context[$side.'_staff']??0);$qualified=(int)($context[$side.'_qualified']??0);
   $required=self::requiredStaff($rules,$children);
   if($children<1||$staff<$required||$qualified<$rules['qualified_staff_minimum']||$qualified>$staff)$this->fail($record,'extension_staffing_unmet');
   if((int)($context[$side.'_nurses']??0)>$staff)$this->fail($record,'extension_nurses_exceed_staff');
   if($band==='medical'&&(int)($context[$side.'_nurses']??0)<1)$this->fail($record,'extension_nurse_missing');
   $total+=min($provided,$scheduled);
  }
  if($total<$rules['extension_short_minimum'])$this->fail($record,'extension_minimum_unmet');
  $result['extension_minutes']=$total;$result['band']=$band;
  $result['extension_tier']=$total>=$rules['extension_long_minimum']?'long':($total>=$rules['extension_plan_minimum']?'standard':'short');
  return $result;
 }
}
