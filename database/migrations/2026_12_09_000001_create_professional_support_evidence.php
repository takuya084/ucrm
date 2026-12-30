<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('professional_support_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_plan_id')->constrained();
            $table->foreignId('staff_id')->nullable()->constrained()->nullOnDelete();
            $table->date('valid_from');
            $table->date('valid_to');
            $table->date('explained_on');
            $table->date('consented_on');
            $table->text('evidence');
            $table->timestamps();
        });

        Schema::create('professional_support_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('usage_record_id')->unique()->constrained();
            $table->foreignId('professional_support_plan_id')->constrained(indexName: 'pss_plan_fk');
            $table->foreignId('support_record_id')->constrained();
            $table->foreignId('staff_id')->nullable()->constrained()->nullOnDelete();
            $table->string('claim_choice', 8)->default('auto');
            $table->text('evidence');
            $table->timestamps();
        });

        Schema::create('professional_support_months', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->foreignId('child_id')->constrained();
            $table->string('month', 7);
            $table->unsignedTinyInteger('planned_days');
            $table->timestamps();
            $table->unique(['facility_id', 'child_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('professional_support_months');
        Schema::dropIfExists('professional_support_sessions');
        Schema::dropIfExists('professional_support_plans');
    }
};
