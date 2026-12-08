<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_reduction_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->string('service_type', 12);
            $table->string('review_month', 7);
            $table->string('kind', 24);
            $table->unsignedBigInteger('scope_id')->default(0); // zero for the confirmed service unit
            $table->text('evidence');
            $table->timestamps();
            $table->unique(['facility_id', 'service_type', 'review_month', 'kind', 'scope_id'], 'billing_reduction_evidence_scope');
        });
        Schema::create('billing_reduction_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->foreignId('child_id')->constrained();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('service_type', 12);
            $table->string('review_month', 7);
            $table->string('basis_hash', 64);
            $table->text('evidence');
            $table->timestamps();
            $table->index(['facility_id', 'review_month', 'service_type', 'child_id'], 'billing_reduction_confirmation_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_reduction_confirmations');
        Schema::dropIfExists('billing_reduction_evidence');
    }
};
