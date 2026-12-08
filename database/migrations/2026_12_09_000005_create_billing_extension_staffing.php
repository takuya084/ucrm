<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_extension_staffing', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->foreignId('usage_record_id')->constrained();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('basis_hash', 64);
            $table->longText('evidence');
            $table->timestamps();
            $table->index(['facility_id', 'usage_record_id'], 'billing_extension_staffing_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_extension_staffing');
    }
};
