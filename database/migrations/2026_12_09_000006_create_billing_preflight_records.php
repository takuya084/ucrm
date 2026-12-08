<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_preflight_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->foreignId('child_id')->constrained();
            $table->char('year_month', 7);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 12);
            $table->char('basis_hash', 64);
            $table->longText('result');
            $table->timestamps();
            $table->index(['facility_id', 'year_month', 'child_id', 'id'], 'billing_preflight_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_preflight_records');
    }
};
