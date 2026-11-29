<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::create('billing_workflow_events', function(Blueprint $table){
   $table->id();$table->foreignId('facility_id')->constrained()->restrictOnDelete();
   $table->string('year_month',7);$table->string('event_key',100);
   $table->foreignId('child_id')->nullable()->constrained()->restrictOnDelete();
   $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
   $table->char('source_hash',64);$table->longText('payload');$table->char('pii_i_payload',64)->nullable();
   $table->timestamps();$table->index(['facility_id','year_month','id'],'billing_flow_month_idx');
  });
 }
 public function down(): void {Schema::dropIfExists('billing_workflow_events');}
};
