<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_new_designation_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->string('service_type', 12);
            $table->char('review_month', 7);
            $table->unsignedBigInteger('scope_id'); // Zero for the office, otherwise the child ID.
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('evidence');
            $table->timestamps();
            $table->index(['facility_id', 'service_type', 'scope_id', 'review_month', 'id'], 'billing_new_designation_history');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_new_designation_records');
    }
};
