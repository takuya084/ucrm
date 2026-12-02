<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('billing_child_cases',function(Blueprint $t){
   $t->id();$t->foreignId('facility_id')->constrained()->restrictOnDelete();$t->foreignId('child_id')->constrained()->restrictOnDelete();
   $t->char('year_month',7);$t->unsignedInteger('revision')->default(0);
   $t->boolean('on_hold')->default(false);$t->text('hold_reason')->nullable();$t->timestamp('held_at')->nullable();
   $t->char('closed_hash',64)->nullable();$t->text('closed_snapshot')->nullable();$t->timestamp('closed_at')->nullable();
   $t->char('calculated_hash',64)->nullable();$t->text('last_error')->nullable();$t->char('error_hash',64)->nullable();$t->timestamp('finalized_at')->nullable();$t->timestamp('submitted_at')->nullable();
   $t->string('receipt_status',20)->nullable();$t->text('receipt_date')->nullable();
   $t->text('grant_amount')->nullable();$t->text('grant_date')->nullable();
   $t->timestamps();$t->unique(['facility_id','child_id','year_month'],'billing_child_case_unique');$t->index(['facility_id','year_month','on_hold']);
  });
  Schema::table('recipient_certificates',fn(Blueprint $t)=>$t->foreignId('cap_managing_external_facility_id')->nullable()->constrained('external_facilities')->restrictOnDelete());
  Schema::table('billing_exports',function(Blueprint $t){$t->json('child_ids')->nullable();$t->char('content_sha256',64)->nullable();});
 }
 public function down():void {
  Schema::table('billing_exports',fn(Blueprint $t)=>$t->dropColumn(['child_ids','content_sha256']));
  Schema::table('recipient_certificates',fn(Blueprint $t)=>$t->dropConstrainedForeignId('cap_managing_external_facility_id'));
  Schema::dropIfExists('billing_child_cases');
 }
};
