<?php
namespace App\Http\Controllers\Billing;
use App\Http\Controllers\Controller;
use App\Models\Child;
use App\Services\Billing\{BillingMonth,BillingWorkflow,BillingWorkflowGuide,CopaymentCapService};
use Illuminate\Http\Request;
use Inertia\Inertia;
class BillingWorkflowController extends Controller
{
 public function index(Request $request,BillingWorkflow $workflow,BillingWorkflowGuide $guide){
  $month=BillingMonth::resolve($request,true);
  $overview=$workflow->overview($this->facilityId(),$month);
  return Inertia::render('Billing/Workflow/Index',['workflow'=>$overview,'guide'=>$guide->summarize($overview)]);
 }
 public function record(Request $request,BillingWorkflow $workflow){
  $input=$request->validate([
   'month'=>['required','date_format:Y-m'],'key'=>['required','string','max:100'],
   'token'=>['required','string','size:64'],'revision'=>['required','integer','min:0'],
   'event_revision'=>['sometimes','integer','min:0'],
   'confirmed'=>['required','accepted'],'undo'=>['sometimes','boolean'],'data'=>['sometimes','array:role,manager_id,persist,total_amount,copayment_amount,amount,result_code,reference,reason,receipt_status,date,waived'],
   'data.waived'=>['sometimes','boolean'],
   'data.persist'=>['sometimes','boolean'],
   'data.role'=>['sometimes','in:self,other'],'data.manager_id'=>['sometimes','nullable','integer','min:1'],
   'data.total_amount'=>['sometimes','integer','min:0','max:1000000000'],'data.copayment_amount'=>['sometimes','integer','min:0','max:1000000000'],
   'data.amount'=>['sometimes','integer','min:0','max:1000000000'],'data.result_code'=>['sometimes','in:1,2,3'],
   'data.reference'=>['sometimes','nullable','string','max:300'],'data.reason'=>['sometimes','nullable','string','max:1000'],
   'data.receipt_status'=>['sometimes','in:accepted,rejected'],'data.date'=>['sometimes','date_format:Y-m-d','before_or_equal:today'],
  ]);
  $workflow->record($this->facilityId(),$input['month'],$input,(int)$request->user()->id);
  app(\App\Services\Billing\BillingBoard::class)->reconcileSelf($this->facilityId(),$input['month'],(int)$request->user()->id);
  BillingMonth::remember($request,$input['month']);
  return to_route('billing.workflow.index',['month'=>$input['month']])->with(['message'=>'業務の確認記録を保存しました。','status'=>'success']);
 }
 public function calculateCap(Request $request,BillingWorkflow $workflow,CopaymentCapService $cap){
  $data=$request->validate(['month'=>['required','date_format:Y-m'],'child_id'=>['required','integer','min:1']]);
  $state=$workflow->overview($this->facilityId(),$data['month'],false);
  $role=collect($state['roles'])->firstWhere('child_id',(int)$data['child_id']);
  abort_if(!$role||$role['role']!=='self',403);
  foreach($state['steps'][0]['tasks'] as $task)abort_unless($task['done'],422,'実績を確認して締めてください。');
  foreach($state['steps'][1]['tasks'] as $task)if($task['child_id']===(int)$data['child_id'])abort_unless($task['done'],422,'一覧表のやり取りを完了してください。');
  $child=Child::where('facility_id',$this->facilityId())->findOrFail($data['child_id']);
  $cap->calculateCap($child,$data['month'],$this->facilityId(),$this->facilityId());
  return to_route('billing.workflow.index',['month'=>$data['month']]);
 }
}
