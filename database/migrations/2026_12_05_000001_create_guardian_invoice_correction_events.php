<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('guardian_invoice_correction_events',function(Blueprint $table){
   $table->id();$table->foreignId('facility_id')->constrained()->restrictOnDelete();
   $table->foreignId('guardian_invoice_id')->constrained()->restrictOnDelete();
   $table->foreignId('parent_id')->nullable()->constrained('guardian_invoice_correction_events')->restrictOnDelete();
   $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
   $table->string('kind',30);$table->longText('payload');$table->timestamp('created_at')->useCurrent();
   $table->index(['facility_id','guardian_invoice_id','id'],'invoice_correction_history');
  });
  Schema::table('billing_child_cases',fn(Blueprint $table)=>$table->longText('calculation_checks')->nullable());
 }
 public function down():void {Schema::table('billing_child_cases',fn(Blueprint $table)=>$table->dropColumn('calculation_checks'));Schema::dropIfExists('guardian_invoice_correction_events');}
};
