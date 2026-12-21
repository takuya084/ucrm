<?php
namespace App\Http\Controllers\Billing;
use App\Http\Controllers\Controller;
use App\Models\BillingExport;
use App\Services\Billing\{BillingBoard,BillingMonth};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
final class BillingBoardController extends Controller {
 public function household(Request $request,\App\Services\Billing\Nhif\HouseholdReview $review){
  $staff=$request->user()->staff;
  abort_unless($staff?->role==='admin' && $staff->is_active,403);
  $data=$request->validate([
   'month'=>'required|date_format:Y-m','status'=>'required|in:managed,excluded',
   'children'=>'required|array|min:1','children.*'=>'required|integer|min:1|distinct','tokens'=>'required|array','tokens.*'=>'string|size:64',
   'main'=>'nullable|integer','external'=>'required|boolean','reason'=>'nullable|in:correction,designation,change,renewal',
   'certificate_checked'=>'required|date_format:Y-m-d|before_or_equal:today',
   'guardian_checked'=>'required|date_format:Y-m-d|before_or_equal:today',
   'municipality_checked'=>'required|date_format:Y-m-d|before_or_equal:today',
  ]);
  $review->record($this->facilityId(),$data['month'],$data,(int)$request->user()->id);
  return back()->with('message','世帯の確認を記録しました。');
 }
 public function index(Request $request,BillingBoard $board){
  $month=BillingMonth::resolve($request,true);
  $focus = filter_var($request->query('child_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
  $facility=$this->facilityId();
  $data=\App\Services\Billing\BillingFocus::board($board->state($facility,$month),$facility);
  $data=app(\App\Services\Billing\BillingAgenda::class)->project($data,$facility,$focus?:null,$request->user()->staff?->role==='admin');
  $data['reviewHousehold']=$request->user()->staff?->role==='admin';
  $data['worklist']=\App\Services\Billing\BillingWorklist::project($data);
  return Inertia::render('Billing/Board/Index',[
   'board'=>$data,'guideDetail'=>self::guideDetail($request),'focusChildId'=>$focus ?: null,
  ]);
 }
 /** 説明の量は本人の設定だけを読み書きする。ほかの利用者の設定は扱わない。 */
 private static function guideDetail(Request $request):bool {
  return !\Illuminate\Support\Facades\Schema::hasColumn('users','billing_guide_detail')||(bool)($request->user()->billing_guide_detail??true);
 }
 public function guideMode(Request $request){
  $input=$request->validate(['detail'=>['required','boolean']]);
  abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('users','billing_guide_detail'),409);
  $request->user()->forceFill(['billing_guide_detail'=>(bool)$input['detail']])->save();
  return back();
 }
 /** Read-only review remains available when financial output validation correctly blocks a draft. */
 public function paymentReview(Request $request,\App\Models\GuardianInvoice $guardianInvoice){
  $facility=$this->facilityId();abort_unless($guardianInvoice->facility_id===$facility,403);
  BillingMonth::remember($request,$guardianInvoice->year_month);
  $guardianInvoice->load('child:id,name');
  $fields=['total_amount'=>\App\Services\Billing\BillingGuide::text('php_168f40f68c'),'paid_amount'=>\App\Services\Billing\BillingGuide::text('php_569651d9d0'),'paid_at'=>\App\Services\Billing\BillingGuide::text('php_60fd86964b'),'payment_status'=>\App\Services\Billing\BillingGuide::text('php_fe190fb3fe')];
  $format=function($key,$value){
   if($value===null)return \App\Services\Billing\BillingGuide::text('php_e5c0826623');
   if(in_array($key,['total_amount','paid_amount'],true))return is_numeric($value)?number_format((int)$value).\App\Services\Billing\BillingGuide::text('php_08002c6675'):\App\Services\Billing\BillingGuide::text('php_8e07af264e');
   if($key==='payment_status')return \App\Models\GuardianInvoice::PAYMENT_STATUS_LABELS[$value]??\App\Services\Billing\BillingGuide::text('php_8e07af264e');
   if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T].*)?$/D',$value))return \App\Services\Billing\BillingGuide::text('php_8e07af264e');
   try{return \Carbon\Carbon::parse($value)->format('Y/m/d');}catch(\Throwable){return \App\Services\Billing\BillingGuide::text('php_8e07af264e');}
  };
  $history=\App\Models\AuditLog::where('facility_id',$facility)->where('auditable_type',\App\Models\GuardianInvoice::class)->where('auditable_id',$guardianInvoice->id)->whereIn('action',['created','updated'])->orderByDesc('id')->paginate(30)->through(function($entry)use($fields,$format){
   $before=$entry->old_values??[];$after=$entry->new_values??[];$changes=[];
   foreach($fields as $key=>$label)if(array_key_exists($key,$after))$changes[]=['label'=>$label,'before'=>$format($key,$before[$key]??null),'after'=>$format($key,$after[$key])];
   return ['recorded_at'=>$entry->created_at->timezone('Asia/Tokyo')->format('Y/m/d H:i'),'changes'=>$changes];
  });
  \App\Models\AuditLog::record('billing.payment_reviewed',$guardianInvoice);
  return Inertia::render('Billing/Board/PaymentReview',['review'=>['name'=>$guardianInvoice->child?->name,'month'=>$guardianInvoice->year_month,'month_label'=>BillingMonth::label($guardianInvoice->year_month),'total'=>(int)$guardianInvoice->total_amount,'paid'=>(int)$guardianInvoice->paid_amount,'paid_at'=>$guardianInvoice->paid_at?->format('Y/m/d'),'overpayment'=>max(0,(int)$guardianInvoice->paid_amount-(int)$guardianInvoice->total_amount)],'history'=>$history,'guide'=>\App\Services\Billing\BillingGuide::all()]);
 }
 public function notice(Request $request,\App\Services\Billing\BillingNoticeReview $reviews){
  $input=$request->validate(['month'=>['required','date_format:Y-m'],'key'=>['required','string','max:150'],'token'=>['required','string','size:64'],
   'event_revision'=>['required','integer','min:0'],'decision'=>['nullable','in:reduction,checked,awaiting,other'],'reason'=>['required','string','max:2000'],'undo'=>['sometimes','boolean'],'confirmed'=>['required','accepted']]);
  $reviews->record($this->facilityId(),$input['month'],$input,(int)$request->user()->id);
  return to_route('billing.workflow.index',['month'=>$input['month']])->with(['message'=>\App\Services\Billing\BillingGuide::text(($input['undo']??false)?'notice_cancelled':'notice_saved'),'status'=>'success']);
 }
 public function action(Request $request,BillingBoard $board){
  $input=$request->validate([
   'month'=>['required','date_format:Y-m'],'action'=>['required','in:close,calculate,prepare,send,invoice,hold,release,receipt,grant,deliver,proxy,payment'],
   'child_ids'=>['required','array','min:1','max:500'],'child_ids.*'=>['required','integer','distinct','min:1'],
   'tokens'=>['required','array'],'tokens.*'=>['required','string','size:64'],'confirmed'=>['required','accepted'],
   'data'=>['sometimes','array:reason,date,amount,receipt_status,export_id,reference,defer_tokens,acknowledged'],
   'data.reason'=>['required_if:action,hold','nullable','string','max:1000'],
   'data.date'=>['required_if:action,send,receipt,grant,deliver,proxy,payment','date_format:Y-m-d','before_or_equal:today'],
   'data.amount'=>['required_if:action,grant,payment','integer','min:0','max:1000000000'],
   'data.receipt_status'=>['required_if:action,receipt','in:accepted,rejected'],
   'data.export_id'=>['required_if:action,send','integer','min:1'],
   'data.defer_tokens'=>['sometimes','array','max:500'],'data.defer_tokens.*'=>['string','size:64'],
   'data.reference'=>['nullable','string','max:300'],
   // 確定ダイアログで示した「提出は止めない未確認」の件数。確認したことを監査ログに残すだけで、止める条件には使わない
   'data.acknowledged'=>['sometimes','prohibited_unless:action,prepare','integer','min:1','max:100000'],
  ]);
  $result=$board->action($this->facilityId(),$input['month'],$input,(int)$request->user()->id);
  if(isset($input['data']['acknowledged'])){
   \App\Models\AuditLog::record('billing.prepare.unverified_acknowledged',null,null,
    ['year_month'=>$input['month'],'child_ids'=>array_values($input['child_ids']),'unverified'=>$input['data']['acknowledged']],$this->facilityId());
  }
  return to_route('billing.workflow.index',['month'=>$input['month']])->with(['message'=>$result['message'],'status'=>'success','export_id'=>$result['export_id']??null,'billing_done'=>['action'=>$input['action'],'count'=>count($input['child_ids'])]]);
 }
 private const ACTUAL_MESSAGES = [
  'check_in_time.required_if'=>'出席日は原簿で実際の来所時刻を確認して入力してください。',
  'check_out_time.required_if'=>'出席日は原簿で実際の退所時刻を確認して入力してください。',
  'check_in_time.date_format'=>'来所時刻を24時間表記で入力してください。',
  'check_out_time.date_format'=>'退所時刻を24時間表記で入力してください。',
  'check_out_time.after'=>'退所時刻が来所時刻より後になっていません。原簿で両方の時刻を確認し、誤っている方を修正してください。',
 ];

 public function registerActual(Request $request,BillingBoard $board){
  $data=$request->validate([
   'month'=>['required','date_format:Y-m'],'child_id'=>['required','integer','min:1'],
   'date'=>['required','date_format:Y-m-d'],'token'=>['required','string','size:64'],
   'status'=>['required','in:attended,absent,absent_notice,cancel'],
   'check_in_time'=>['required_if:status,attended','prohibited_unless:status,attended','nullable','date_format:H:i'],
   'check_out_time'=>['required_if:status,attended','prohibited_unless:status,attended','nullable','date_format:H:i','after:check_in_time'],
   'confirmed'=>['required','accepted'],
  ],self::ACTUAL_MESSAGES);
  $board->registerActual($this->facilityId(),$data);
  return to_route('billing.workflow.index',['month'=>$data['month']])->with(['message'=>\App\Services\Billing\BillingGuide::text('php_ec884c404b'),'status'=>'success']);
 }
 public function actual(Request $request,\App\Models\UsageRecord $usageRecord,BillingBoard $board){
  $data=$request->validate(['month'=>['required','date_format:Y-m'],'child_id'=>['required','integer'],
   'token'=>['required','string','size:64'],'status'=>['required','in:attended,absent,absent_notice,cancel'],
   'check_in_time'=>['nullable','date_format:H:i'],'check_out_time'=>['nullable','date_format:H:i','after:check_in_time'],
   'repair_time'=>['sometimes','in:check_in_time,check_out_time'],
   'school_day'=>['sometimes','nullable','boolean'],
   'shortening_reason'=>['required','in:none,user,school,traffic,facility'],
   'billing_target'=>['required','boolean'],'pickup_done'=>['required','boolean'],'dropoff_done'=>['required','boolean']],self::ACTUAL_MESSAGES);
  $board->updateActual($this->facilityId(),$data['month'],$usageRecord,$data);
  return to_route('billing.workflow.index',['month'=>$data['month']])->with(['message'=>\App\Services\Billing\BillingGuide::text('php_ec884c404b'),'status'=>'success']);
 }
 public function download(BillingExport $billingExport){
  abort_unless($billingExport->facility_id===$this->facilityId(),403);
  abort_unless(Storage::disk('local')->exists($billingExport->file_path),404);
  if($billingExport->content_sha256!==null||$billingExport->child_ids!==null)abort_unless($billingExport->hasMatchingContents(),409,\App\Services\Billing\BillingGuide::text('php_608fa2486e'));
  \App\Models\AuditLog::record('billing.batch_downloaded',$billingExport);
  return Storage::disk('local')->download($billingExport->file_path,$billingExport->file_name);
 }
}
