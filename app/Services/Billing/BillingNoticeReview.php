<?php
namespace App\Services\Billing;

use App\Models\{AuditLog,BillingPeriod,BillingWorkflowEvent,Facility,FacilityServiceSetting,ShiftEntry,ShiftLabel,Staff,UsageRecord};
use Illuminate\Support\Facades\{Crypt,DB,Schema};

/** Acknowledges a human decision; never applies or removes a deduction. */
final class BillingNoticeReview
{
 public const CODES=['staffing_insufficient','staffing_leader_missing','staffing_shift_missing'];
 public const DECISIONS=['reduction','checked','awaiting','other'];
 public function project(int $facility,string $month,array $warnings):array {
  $selected=array_values(array_filter($warnings,fn($w)=>in_array($w['code'],self::CODES,true)));
  if(!$selected)return [];
  $events=Schema::hasTable('billing_workflow_events')?BillingWorkflowEvent::where('facility_id',$facility)->where('year_month',$month)->where('event_key','like','notice:%')->orderBy('id')->get()->keyBy('event_key'):collect();
  $entries=ShiftEntry::whereHas('monthlyShift',fn($q)=>$q->where('facility_id',$facility)->where('year',(int)substr($month,0,4))->where('month',(int)substr($month,5,2)))->orderBy('id')->get(['id','staff_id','date','start_time','work_type']);
  $staff=Staff::where('facility_id',$facility)->whereIn('id',$entries->pluck('staff_id'))->orderBy('id')->get(['id','role','is_active'])->toArray();
  $records=UsageRecord::where('facility_id',$facility)->where('date','like',$month.'%')->orderBy('id')->get(['id','child_id','date','status','billing_target','check_in_time','check_out_time','pickup_done','dropoff_done']);
  $settings=[Facility::whereKey($facility)->firstOrFail()->only(['capacity_per_day']),ShiftLabel::where('facility_id',$facility)->orderBy('id')->get(['id','name','is_off'])->toArray(),
   FacilityServiceSetting::where('facility_id',$facility)->orderBy('id')->get()->map(fn($s)=>$s->only(['id','service_code_master_id','is_enabled','effective_from','effective_to','calculation_rule']))->all(),
   DB::table('facility_service_setting_versions')->join('facility_service_settings','facility_service_settings.id','=','facility_service_setting_versions.facility_service_setting_id')->where('facility_service_settings.facility_id',$facility)->where('facility_service_setting_versions.effective_from','<=',\Carbon\Carbon::parse($month.'-01')->endOfMonth()->toDateString())->orderBy('facility_service_setting_versions.id')->select('facility_service_setting_versions.*')->get()->all(),$staff];
  $out=[];
  foreach($selected as $warning){
   $date=$warning['date'];$key='notice:'.$warning['code'].':'.$date;
   $source=['staffing-review-v1',$facility,$month,$warning['code'],$warning['values'],$settings,
    $entries->filter(fn($e)=>$e->date->format('Y-m-d')===$date)->map(fn($e)=>$e->only(['id','staff_id','date','start_time','work_type']))->values()->all(),
    $records->filter(fn($r)=>$r->date->format('Y-m-d')===$date)->map(fn($r)=>$r->only(['id','child_id','date','status','billing_target','check_in_time','check_out_time','pickup_done','dropoff_done']))->values()->all()];
   $token=app(BillingWorkflow::class)->hash($source);$event=$events->get($key);$marked=(bool)($event?->payload['done']??false);
   $current=$marked&&hash_equals($event->source_hash,$token);$details=[];
   if($event&&isset($event->payload['sealed']))$details=json_decode(Crypt::decryptString($event->payload['sealed']),true,512,JSON_THROW_ON_ERROR);
   $decision=$event?->payload['decision'];$waiting=$current&&$decision==='awaiting';$done=$current&&!$waiting;
   $out[]=$warning+['key'=>$key,'token'=>$token,'event_revision'=>$event?->id??0,'review'=>[
    'done'=>$done,'stale'=>$marked&&!$current,'waiting'=>$waiting,'can_undo'=>$marked,'decision'=>$decision,
    'decision_label'=>$decision?BillingGuide::text('notice_decision_'.$decision):null,'reason'=>$details['reason']??null,'actor'=>$details['actor']??null,
    'recorded_at'=>$event?->created_at?->timezone('Asia/Tokyo')->format('Y/m/d H:i')],
    // Preserve original non-blocking warnings. A formerly blocking staffing issue needs an explicit, current decision.
    'blocks_submission'=>$warning['level']==='error'&&!$done];
  }
  return $out;
 }
 public function record(int $facility,string $month,array $input,int $actor):void {
  if(!Schema::hasTable('billing_workflow_events'))IssueCatalog::raise('board_upgrade_required');
  DB::transaction(function()use($facility,$month,$input,$actor){
   Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
   $period=BillingPeriod::where('facility_id',$facility)->where('year_month',$month)->firstOrFail();
   $notices=$this->project($facility,$month,app(BillingExportBundleService::class)->validate($period));
   $notice=collect($notices)->firstWhere('key',$input['key']);
   if(!$notice||!hash_equals($notice['token'],$input['token'])||(int)$notice['event_revision']!==(int)$input['event_revision'])IssueCatalog::raise('task_changed');
   $reason=trim($input['reason']);if($reason==='')IssueCatalog::raise('notice_reason_required');
   $undo=(bool)($input['undo']??false);if($undo&&!$notice['review']['can_undo'])IssueCatalog::raise('notice_not_recorded');
   if(!$undo&&!in_array($input['decision']??null,self::DECISIONS,true))IssueCatalog::raise('notice_decision_required');
   $staff=Staff::where('facility_id',$facility)->where('user_id',$actor)->firstOrFail();
   $event=BillingWorkflowEvent::create(['facility_id'=>$facility,'year_month'=>$month,'event_key'=>$notice['key'],'child_id'=>null,'actor_id'=>$actor,'source_hash'=>$notice['token'],
    'payload'=>['done'=>!$undo,'decision'=>$undo?null:$input['decision'],'sealed'=>Crypt::encryptString(json_encode(['reason'=>$reason,'actor'=>$staff->name],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))]]);
   AuditLog::record($undo?'billing.notice_review_cancelled':'billing.notice_reviewed',$event,null,['code'=>$notice['code'],'decision'=>$undo?null:$input['decision'],'source_hash'=>$notice['token']]);
  });
 }
}
