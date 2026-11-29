<?php
use App\Models\{BillingPeriod, GuardianInvoice};
use App\Services\Billing\GuardianPrintService;
use Illuminate\Support\Facades\{Artisan, File, Storage};
$app=require '/demo/bootstrap.php';
$period=BillingPeriod::where('facility_id',1)->where('year_month','2026-11')->sole();
// Only this isolated CI database is modified; the updater never runs fixtures.
$period->update(['status'=>'confirmed']);
foreach (GuardianInvoice::where('facility_id',1)->where('year_month','2026-11')->get() as $invoice) {
    if((int)$invoice->total_amount>0)$invoice->update(['payment_status'=>'paid','paid_at'=>'2026-11-28','paid_amount'=>$invoice->total_amount]);
}
$service=app(GuardianPrintService::class);
$ids=array_column($service->children(1,'2026-11'),'id');
if(count($ids)<10)throw new RuntimeException('Full synthetic cohort required.');
$report=[];
foreach(['performance','child','document'] as $mode){
 $input=['year_month'=>'2026-11','child_ids'=>$ids,'types'=>$mode==='performance'?['performance']:array_keys(GuardianPrintService::TYPES),'grouping'=>$mode==='child'?'child':'document'];
 $preview=$service->describe(1,$input);
 if($preview['blocked'])throw new RuntimeException('Unexpected blocked native print: '.json_encode($preview['rows'],JSON_UNESCAPED_UNICODE));
 $file=$service->generate(1,$input+['token'=>$preview['token']]);
 if($file['documents']!==$preview['ready']||$file['pages']<$file['documents'])throw new RuntimeException('Missing PDF pages.');
 if(!copy($file['path'],'/tmp/guardian-'.$mode.'.pdf'))throw new RuntimeException('Cannot retain native text probe.');
 $report[$mode]=['children'=>count($ids),'documents'=>$file['documents'],'pages'=>$file['pages']];
 File::deleteDirectory($file['directory']);gc_collect_cycles();
}
if(File::directories(Storage::disk('local')->path('guardian-print')))throw new RuntimeException('Temporary print files retained.');
if(Artisan::call('privacy:verify')!==0)throw new RuntimeException('Native print privacy verification failed.');
echo json_encode(['guardian_print'=>$report,'memory_peak'=>memory_get_peak_usage(true),'encrypted'=>true],JSON_THROW_ON_ERROR)."\n";
