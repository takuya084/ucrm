<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 public function up(): void {
  foreach(['usage_records'=>'billing_context','support_plans'=>'extension_plan','daily_service_records'=>'calculation_snapshot'] as $table=>$field) {
   Schema::table($table,function(Blueprint $t)use($field){$t->longText($field)->nullable();$t->char('pii_i_'.$field,64)->nullable();});
  }
  Schema::table('facility_service_settings',fn(Blueprint $t)=>$t->json('calculation_rule')->nullable());
  Schema::create('facility_service_setting_versions',function(Blueprint $t){
   $t->id();$t->unsignedBigInteger('facility_service_setting_id');$t->foreign('facility_service_setting_id','fssv_setting_fk')->references('id')->on('facility_service_settings')->cascadeOnDelete();$t->date('effective_from');$t->date('effective_to')->nullable();$t->boolean('is_enabled');$t->json('calculation_rule')->nullable();$t->timestamp('created_at');
   $t->index(['facility_service_setting_id','effective_from'],'fssv_setting_date_idx');
  });
  foreach(DB::table('facility_service_settings')->get() as $s)DB::table('facility_service_setting_versions')->insert(['facility_service_setting_id'=>$s->id,'effective_from'=>$s->effective_from,'effective_to'=>$s->effective_to,'is_enabled'=>$s->is_enabled,'calculation_rule'=>null,'created_at'=>now()]);
  Schema::create('billing_rule_versions',function(Blueprint $t){
   $t->id();$t->foreignId('facility_id')->nullable()->constrained()->restrictOnDelete();$t->date('effective_from');
   $t->unsignedInteger('schema_version');$t->json('rules');$t->unsignedBigInteger('created_by')->nullable();$t->timestamps();
   $t->unique(['facility_id','effective_from']);
  });
  DB::table('billing_rule_versions')->insert(['facility_id'=>null,'effective_from'=>'2024-04-01','schema_version'=>1,
   'rules'=>json_encode(config('billing_rules.defaults'),JSON_THROW_ON_ERROR),'created_at'=>now(),'updated_at'=>now()]);
 }
 public function down(): void {
  Schema::dropIfExists('billing_rule_versions');
  Schema::dropIfExists('facility_service_setting_versions');
  Schema::table('facility_service_settings',fn(Blueprint $t)=>$t->dropColumn('calculation_rule'));
  foreach(['usage_records'=>'billing_context','support_plans'=>'extension_plan','daily_service_records'=>'calculation_snapshot'] as $table=>$field)Schema::table($table,fn(Blueprint $t)=>$t->dropColumn([$field,'pii_i_'.$field]));
 }
};
