<?php
namespace App\Http\Controllers\Billing;
use App\Http\Controllers\Controller;
use App\Models\{BillingRuleVersion,Facility,BillingPeriod};
use App\Services\Billing\BillingRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
class BillingRuleController extends Controller {
 public function index(Request $request,BillingRules $rules){
  $facility=$this->facilityId();$current=$rules->forDate($facility,now()->toDateString());
  return Inertia::render('Billing/Settings/Rules',['current'=>$current,'versions'=>BillingRuleVersion::where(fn($q)=>$q->whereNull('facility_id')->orWhere('facility_id',$facility))->orderByDesc('effective_from')->get(),
   'labels'=>config('billing_rules.labels'),'canEdit'=>$request->user()->staff?->role==='admin','today'=>now()->toDateString()]);
 }
 public function store(Request $request,BillingRules $service){
  abort_unless($request->user()->staff?->role==='admin',403);
  $input=$request->validate(['effective_from'=>['required','date_format:Y-m-d','after_or_equal:today'],'rules'=>['required','array']]);
  $service->validate($input['rules']);$facility=$this->facilityId();
  DB::transaction(function()use($input,$facility,$request){
   Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
   if(BillingRuleVersion::where('facility_id',$facility)->where('effective_from','>=',$input['effective_from'])->exists())throw ValidationException::withMessages(['effective_from'=>'登録済みのルールより後の適用開始日で追加してください。']);
   if(BillingPeriod::where('facility_id',$facility)->where('year_month','>=',substr($input['effective_from'],0,7))->whereIn('status',['confirmed','submitted','completed'])->exists())throw ValidationException::withMessages(['effective_from'=>'確定済み請求に影響する日付では追加できません。']);
   BillingRuleVersion::create(['facility_id'=>$facility,'effective_from'=>$input['effective_from'],'schema_version'=>1,'rules'=>$input['rules'],'created_by'=>$request->user()->id]);
  });
  return back()->with(['message'=>'適用開始日付きの算定ルールを追加しました。','status'=>'success']);
 }
}
