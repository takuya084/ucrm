<?php
namespace App\Http\Controllers\Billing;
use App\Http\Controllers\Controller;
use App\Models\{AuditLog,GuardianInvoice};
use App\Services\Billing\{BillingGuide,BillingMonth,GuardianInvoiceCorrection,RuntimePdf};
use Illuminate\Http\Request;
use Inertia\Inertia;
final class GuardianInvoiceCorrectionController extends Controller {
 private function authorizeInvoice(GuardianInvoice $invoice):int {$facility=$this->facilityId();abort_unless($invoice->facility_id===$facility,403);return $facility;}
 public function show(Request $request,GuardianInvoice $guardianInvoice,GuardianInvoiceCorrection $corrections){
  $facility=$this->authorizeInvoice($guardianInvoice);BillingMonth::remember($request,$guardianInvoice->year_month);
  $guardianInvoice->load('child:id,name');
  $state=$corrections->state($facility,$guardianInvoice);$proposal=$corrections->proposal($facility,$guardianInvoice);
  $state['can_open']=!$state['open']&&($proposal['after']!==$state['before']||$state['balance']!==0||!$state['proposal_id']);
  return Inertia::render('Billing/Board/InvoiceCorrection',['invoice'=>['id'=>$guardianInvoice->id,'child_id'=>$guardianInvoice->child_id,'name'=>$guardianInvoice->child?->name,'month'=>$guardianInvoice->year_month,'month_label'=>BillingMonth::label($guardianInvoice->year_month),'original_copayment'=>(int)$guardianInvoice->copayment_amount,'original_total'=>(int)$guardianInvoice->total_amount,'original_paid'=>(int)$guardianInvoice->paid_amount,'other_charges'=>(int)$guardianInvoice->other_charges],
   'correction'=>$state,'proposal'=>$proposal,'guide'=>BillingGuide::all()]);
 }
 public function record(Request $request,GuardianInvoice $guardianInvoice,GuardianInvoiceCorrection $corrections){
  $facility=$this->authorizeInvoice($guardianInvoice);
  $input=$request->validate(['kind'=>['required','in:opened,notified,payment,refund,closed,cancelled,reversed'],'token'=>['required','string','size:64'],'row_token'=>['nullable','string','size:64'],
   'proposal_id'=>['nullable','integer','min:1'],'target_id'=>['nullable','integer','min:1'],'after'=>['nullable','integer','min:0','max:1000000000'],'amount'=>['nullable','integer','min:1','max:1000000000'],
   'date'=>['nullable','date_format:Y-m-d','before_or_equal:today'],'reason'=>['nullable','string','max:2000'],'confirmed'=>['required','accepted']]);
  $corrections->record($facility,$guardianInvoice,$input,(int)$request->user()->id);
  return to_route('billing.board.invoice-correction',$guardianInvoice)->with(['message'=>BillingGuide::text('correction_saved'),'status'=>'success']);
 }
 public function pdf(GuardianInvoice $guardianInvoice,GuardianInvoiceCorrection $corrections){
  $facility=$this->authorizeInvoice($guardianInvoice);$state=$corrections->state($facility,$guardianInvoice);abort_unless($state['proposal_id'],404);
  $guardianInvoice->load(['child:id,name','guardian:id,name','facility:id,name']);
  $pdf=RuntimePdf::loadView('billing.invoice-correction-pdf',['invoice'=>$guardianInvoice,'correction'=>$state,'copy'=>BillingGuide::all()['ui'],'monthLabel'=>BillingMonth::label($guardianInvoice->year_month)])->setPaper('A4','portrait');
  AuditLog::record('billing.invoice_correction_exported',$guardianInvoice,null,['proposal_id'=>$state['proposal_id']]);
  return response($pdf->output(),200,['Content-Type'=>'application/pdf','Content-Disposition'=>'attachment; filename="invoice-correction-'.$guardianInvoice->year_month.'.pdf"']);
 }
}
