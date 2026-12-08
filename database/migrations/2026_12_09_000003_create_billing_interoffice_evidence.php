<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_interoffice_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->foreignId('child_id')->constrained();
            // Keep historical contact and usage evidence if the address book entry is deleted.
            $table->unsignedBigInteger('external_facility_id');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('year_month', 7);
            $table->string('kind', 12);
            $table->unsignedBigInteger('case_id')->default(0); // Usage evidence is month-based.
            $table->text('evidence');
            $table->timestamps();
            $table->index(['facility_id', 'year_month', 'child_id', 'kind', 'case_id', 'external_facility_id'], 'billing_interoffice_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_interoffice_evidence');
    }
};
