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
 public function plan(UsageRecord $record): ?SupportPlan {
  $date=$record->date->format('Y-m-d');
  return $record->child->supportPlans()->where('plan_date','<=',$date)
   ->where(fn($q)=>$q->whereNull('valid_from')->orWhere('valid_from','<=',$date))
   ->where(fn($q)=>$q->whereNull('valid_to')->orWhere('valid_to','>=',$date))->orderByDesc('plan_date')->orderByDesc('id')->first();
 }
 private function fail(UsageRecord $r,string $message): never {
  throw new \App\Exceptions\BaseCodeResolutionException(str_contains($message,'支援時間がありません')?'planned_time_missing':'billing_time_unconfirmed',$message);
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
  if($serviceType==='houday'&&$school===null)$this->fail($record,'学校日・休業日を確認してください。');
  $schedule=$this->schedule($plan,(bool)$school);$planned=(int)($schedule['planned_duration_minutes']??0);
  if($planned<=0)$this->fail($record,'有効な個別支援計画の支援時間がありません。');
  $maximum=$school?$rules['school_max_minutes']:$rules['holiday_max_minutes'];$base=min($planned,$maximum);
  $context=$record->billing_context??[];$in=self::minute($record->check_in_time);$out=self::minute($record->check_out_time);
  if(($in===null)!==($out===null)||($in!==null&&$out<=$in))$this->fail($record,'来所・退所は両方を入力し、退所を来所より後にしてください。');
  $reason=$context['shortening_reason']??'none';
  if(!in_array($reason,['none','user','school','traffic','facility'],true))$this->fail($record,'支援時間の短縮理由が不正です。');
  $actual=$in!==null?$out-$in:null;
  $planIn=self::minute($schedule['planned_start_time']??null);$planOut=self::minute($schedule['planned_end_time']??null);
  if(($context['extension_requested']??false)&&$in!==null&&$planIn!==null&&$planOut!==null)$actual=max(0,min($out,$planOut)-max($in,$planIn));
  if($actual!==null&&$actual<$base&&$reason==='none')$this->fail($record,'計画より利用時間が短いため、短縮理由を確認してください。');
  if(isset($context['actual_support_minutes'])){
   if($actual===null||(int)$context['actual_support_minutes']<0||(int)$context['actual_support_minutes']>$actual)$this->fail($record,'基本支援の実施時間が来所・退所の範囲に収まりません。');
   $actual=(int)$context['actual_support_minutes'];
  }
  if($actual!==null&&$actual<$base&&$reason==='none')$this->fail($record,'実施した支援時間が計画より短いため、短縮理由を確認してください。');
  if($reason==='facility') {
   if($actual===null)$this->fail($record,'事業所都合の短縮には来所・退所が必要です。');
   $base=min($base,$actual);
  }
  if($base<$rules['minimum_base_minutes']&&!($actual!==null&&$planned>=$rules['minimum_base_minutes']&&in_array($reason,['user','school','traffic'],true)))$this->fail($record,'基本報酬の最低支援時間を満たしません。');
  $result=['version_id'=>$version->id,'evidence_hash'=>hash('sha256',json_encode($this->canonical([$record->date->format('Y-m-d'),$record->status,$record->check_in_time,$record->check_out_time,$record->pickup_done,$record->dropoff_done,$record->billing_target,$context,$plan?->getAttributes(),$version->rules]),JSON_THROW_ON_ERROR)),'base_minutes'=>$base,'extension_minutes'=>0,'extension_tier'=>null,'band'=>null];
  if(!($context['extension_requested']??false))return $result;
  $ep=$schedule['extension_plan']??[];
  if(!($ep['enabled']??false)||trim($ep['reason']??'')===''||!$plan->guardian_agreement||!$plan->guardian_agreement_date||$plan->guardian_agreement_date->format('Y-m-d')>$date)$this->fail($record,'延長支援の計画・必要理由・保護者同意日を確認してください。');
  if(($ep['model']??'standard')!=='standard')$this->fail($record,'この事業所種別の延長は個別確認が必要です。自動算定しません。');
  if($planned!==$maximum||$planIn===null||$planOut===null||$planOut-$planIn!==$planned)$this->fail($record,'延長には学校日・休業日の基準時間に一致する基本支援の計画が必要です。');
  if($in===null||$actual<=0||$base<$maximum)$this->fail($record,'基本支援の実施と実績時刻を確認してください。');
  if(!($context['extension_confirmed']??false)||!($context['transport_excluded']??false)||!($context['requirements_confirmed']??false))$this->fail($record,'延長支援の実施・送迎時間の除外・届出等の条件を確認してください。');
  if((int)($context['opening_minutes']??0)<$rules['opening_minimum_minutes'])$this->fail($record,'運営規程の営業時間が延長算定の条件を満たしません。');
  $band=$ep['band']??'ordinary';if(!in_array($band,['ordinary','medical'],true))$this->fail($record,'延長の障害区分を確認してください。');
  $total=0;
  foreach(['before','after'] as $side) {
   $scheduled=(int)($ep[$side.'_minutes']??0);$provided=(int)($context[$side.'_minutes']??0);
   if($scheduled<0||$provided<0||($scheduled>0&&$scheduled<$rules['extension_plan_minimum']))$this->fail($record,'延長計画は前後それぞれ最低時間以上で設定してください。');
   if(!$provided)continue;
   if(!$scheduled)$this->fail($record,'計画にない側の延長です。計画と実績を確認してください。');
   $available=$side==='before'?max(0,min($out,$planIn)-$in):max(0,$out-max($in,$planOut));
   if($provided>$available)$this->fail($record,'延長時間が来所・退所と基本支援の時間帯に収まりません。');
   if($provided<$rules['extension_plan_minimum']&&($context['extension_shortening_reason']??'none')!=='user')$this->fail($record,'最低時間未満の延長は利用者都合の短縮理由が必要です。');
   $children=(int)($context[$side.'_children']??0);$staff=(int)($context[$side.'_staff']??0);$qualified=(int)($context[$side.'_qualified']??0);
   $required=$rules['staff_base']+max(0,(int)ceil(($children-$rules['staff_child_step'])/$rules['staff_child_step']));
   if($children<1||$staff<$required||$qualified<$rules['qualified_staff_minimum']||$qualified>$staff)$this->fail($record,'延長時間帯の児童数・配置人数・基準職員数を確認してください。');
   if((int)($context[$side.'_nurses']??0)>$staff)$this->fail($record,'看護職員等の人数が配置職員数を超えています。');
   if($band==='medical'&&(int)($context[$side.'_nurses']??0)<1)$this->fail($record,'医療的ケア等の延長に必要な看護職員等を確認してください。');
   $total+=min($provided,$scheduled);
  }
  if($total<$rules['extension_short_minimum'])$this->fail($record,'延長の実施時間が算定下限に達していません。');
  $result['extension_minutes']=$total;$result['band']=$band;
  $result['extension_tier']=$total>=$rules['extension_long_minimum']?'long':($total>=$rules['extension_plan_minimum']?'standard':'short');
  return $result;
 }
}
