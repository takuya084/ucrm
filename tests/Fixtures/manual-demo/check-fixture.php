<?php
use Illuminate\Support\Facades\{Artisan, DB, Storage};

$app=require '/demo/bootstrap.php';
if(($argv[1]??'')==='board-legacy'){
    $migration=require '/app/database/migrations/2026_12_02_000001_create_billing_child_cases.php';$migration->down();DB::table('migrations')->where('migration','2026_12_02_000001_create_billing_child_cases')->delete();
    echo "LEGACY_BOARD_SCHEMA_READY\n";exit(0);
}
if(($argv[1]??'')==='board-active'){
    if(!\Illuminate\Support\Facades\Schema::hasTable('billing_child_cases'))throw new RuntimeException('Board schema missing.');
    $audit=DB::table('audit_logs')->count();$board=app(\App\Services\Billing\BillingBoard::class)->state(1,'2026-11');
    if($board['month']!=='2026-11'||count($board['rows'])<11||DB::table('audit_logs')->count()!==$audit)throw new RuntimeException('Board read changed records.');
    echo json_encode(['native_board'=>true,'rows'=>count($board['rows']),'peak_memory'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR)."\n";exit(0);
}
if(($argv[1]??'')==='board-restored'){
    DB::purge();$saved=json_decode(file_get_contents('/data/billing-board-v1.json'),true,512,JSON_THROW_ON_ERROR);
    if(hash_file('sha256','/data/database.sqlite')!==$saved['before_sha256'])throw new RuntimeException('Board upgrade did not restore original bytes.');
    echo "BOARD_DATABASE_RESTORED\n";exit(0);
}
if(($argv[1]??'')==='workflow-legacy'){
    if(getenv('WORKFLOW_EXISTING_RULES')==='256m'){
        if(Artisan::call('migrate',['--force'=>true,'--path'=>'database/migrations/2026_11_29_000001_add_billing_time_evidence.php'])!==0)throw new RuntimeException('Cannot prepare existing billing rules fixture.');
    }
    $migration=require '/app/database/migrations/2026_11_29_000002_create_billing_workflow_events.php';
    $migration->down();DB::table('migrations')->where('migration','2026_11_29_000002_create_billing_workflow_events')->delete();
    echo "LEGACY_WORKFLOW_SCHEMA_READY\n";exit(0);
}
if(($argv[1]??'')==='workflow-restored'){
    DB::purge();$saved=json_decode(file_get_contents('/data/billing-workflow-v1.json'),true,512,JSON_THROW_ON_ERROR);
    if(hash_file('sha256','/data/database.sqlite')!==$saved['before_sha256'])throw new RuntimeException('Workflow upgrade did not restore original bytes.');
    echo "WORKFLOW_DATABASE_RESTORED\n";exit(0);
}
if(($argv[1]??'')==='billing-legacy'){
    $migration=require '/app/database/migrations/2026_11_29_000001_add_billing_time_evidence.php';
    $migration->down();DB::table('migrations')->where('migration','2026_11_29_000001_add_billing_time_evidence')->delete();
    echo "LEGACY_BILLING_SCHEMA_READY\n";exit(0);
}
if(($argv[1]??'')==='billing-restored'){
    DB::purge();$saved=json_decode(file_get_contents('/data/billing-time-rules-v1.json'),true,512,JSON_THROW_ON_ERROR);
    if(hash_file('sha256','/data/database.sqlite')!==$saved['before_sha256'])throw new RuntimeException('Billing upgrade did not restore original bytes.');
    echo "BILLING_SCHEMA_DATABASE_RESTORED\n";exit(0);
}

$record=json_decode(file_get_contents('/data/print-pdf-fix-v4.json'),true,512,JSON_THROW_ON_ERROR);
if(($argv[1]??'')==='restored'){
    DB::disconnect();
    if(hash_file('sha256','/data/database.sqlite')!==$record['before_sha256'])throw new RuntimeException('Original database was not restored.');
    echo "NATIVE_DATABASE_RESTORED\n";exit(0);
}
if($record['billing']['details']!==11||$record['billing']['invoices']!==11||count($record['pdf_http'])!==2||in_array(false,$record['pdf_http'],true))throw new RuntimeException('Fixture billing/PDF results differ.');
$period=\App\Models\BillingPeriod::where('facility_id',1)->where('year_month','2026-11')->sole();
app(\App\Services\Billing\BillingCompletenessGuard::class)->assertPeriod($period);
if(Artisan::call('privacy:verify')!==0)throw new RuntimeException('Fixture encryption check failed.');
$exports=0;foreach(Storage::disk('local')->allFiles('cap-management') as $path)$exports+=Storage::disk('local')->size($path);
if($exports>=8*1024*1024)throw new RuntimeException('PDF exports use too much temporary storage.');
$text=preg_replace('/\s+/u','',file_get_contents('/tmp/payment-list.txt'));
if(!str_contains($text,'利用者負担額一覧表')||!str_contains($text,'青空'))throw new RuntimeException('Subset font lost Japanese text.');
echo json_encode(['native_pdf_routes'=>true,'billing_details'=>11,'export_bytes'=>$exports,'storage_free_bytes'=>disk_free_space('/app/storage'),'japanese_text'=>true,'encrypted'=>true],JSON_THROW_ON_ERROR)."\n";
