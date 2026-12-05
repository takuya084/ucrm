<?php
use Illuminate\Support\Facades\{DB,Schema};
require '/demo/bootstrap.php';
if (!in_array(getenv('WORKFLOW_EXISTING_RULES'), ['64m','256m'], true)) throw new RuntimeException('CI fixture only');
foreach (['2026_12_05_000002_add_billing_guide_detail_to_users','2026_12_05_000001_create_guardian_invoice_correction_events'] as $name) {
    $migration = require '/app/database/migrations/'.$name.'.php';
    $migration->down();
    DB::table('migrations')->where('migration',$name)->delete();
}
echo "SYNTHETIC_PRE_UX_SCHEMA_READY\n";
