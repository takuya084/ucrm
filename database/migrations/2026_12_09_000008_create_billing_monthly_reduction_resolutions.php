<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_monthly_reduction_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->foreignId('child_id')->constrained();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->char('year_month', 7);
            $table->string('service_type', 10);
            $table->char('basis_hash', 64);
            $table->longText('evidence');
            $table->timestamps();
            $table->index(['facility_id', 'year_month', 'service_type', 'child_id', 'id'], 'billing_monthly_reduction_history');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_monthly_reduction_resolutions');
    }
};
