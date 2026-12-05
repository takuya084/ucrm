<?php
use Illuminate\Support\Facades\{Artisan,DB,Schema};
require '/demo/bootstrap.php';
if (!in_array(getenv('WORKFLOW_EXISTING_RULES'), ['64m','256m'], true)) throw new RuntimeException('CI fixture only');
if (($argv[1]??'')==='reset-check') {
    if(Artisan::call('migrate',['--force'=>true])!==0) throw new RuntimeException('Cannot prepare checklist schema');
    $normal=\App\Models\GuardianInvoice::where('facility_id',1)->get()->map->getRawOriginal()->all();
    $first=app(\App\Support\BillingPracticeData::class)->create('2026-11',bin2hex(random_bytes(18)));
    $original=\App\Models\GuardianInvoice::where('facility_id',$first['facility_id'])->get()->map->getRawOriginal()->all();
    if(Artisan::call('demo:billing-practice',['--reset'=>true,'--month'=>'2026-12'])!==0) throw new RuntimeException('December practice reset failed');
    $fresh=json_decode(Artisan::output(),true,512,JSON_THROW_ON_ERROR);
    if($fresh['month']!=='2026-12'||count($fresh['children'])!==9||$fresh['retired_facility_id']!==$first['facility_id']) throw new RuntimeException('Practice reset result differs');
    if(\App\Models\Facility::findOrFail($first['facility_id'])->is_active) throw new RuntimeException('Previous practice is still active');
    if($normal!==\App\Models\GuardianInvoice::where('facility_id',1)->get()->map->getRawOriginal()->all()
        ||$original!==\App\Models\GuardianInvoice::where('facility_id',$first['facility_id'])->get()->map->getRawOriginal()->all()) throw new RuntimeException('Existing invoices changed');
    if(Artisan::call('privacy:verify')!==0) throw new RuntimeException('Practice encryption verification failed');
    echo "DECEMBER_PRACTICE_RESET_PRESERVED_ORIGINAL_INVOICES\n";
    exit(0);
}
if (($argv[1]??'')==='restored') {
    DB::purge();
    $report=json_decode(file_get_contents('/data/billing-tutorial-v1.json'),true,512,JSON_THROW_ON_ERROR);
    if(hash_file('sha256','/data/database.sqlite')!==$report['before_sha256']) throw new RuntimeException('Tutorial restore changed original bytes');
    echo "TUTORIAL_ORIGINAL_BYTES_RESTORED\n";
    exit(0);
}
// Restore the board schema after the earlier legacy-board test, before removing only the new checklist column.
if(Artisan::call('migrate',['--force'=>true])!==0) throw new RuntimeException('Cannot prepare synthetic phase-6 schema');
// The earlier legacy-board test drops the whole case table, while retaining the later migration record.
if(!Schema::hasColumn('billing_child_cases','calculation_checks')) Schema::table('billing_child_cases',fn($table)=>$table->longText('calculation_checks')->nullable());
$name='2026_12_06_000001_add_billing_practice_checks_to_users';
$migration=require '/app/database/migrations/'.$name.'.php';
$migration->down();
DB::table('migrations')->where('migration',$name)->delete();
echo "SYNTHETIC_PHASE6_SCHEMA_READY\n";
