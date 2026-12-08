<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_reservation_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->string('year_month', 7);
            $table->longText('evidence');
            $table->timestamps();
            $table->unique(['facility_id', 'year_month'], 'billing_reservation_snapshot_scope');
        });
        Schema::create('billing_reservation_reasons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained();
            $table->foreignId('child_id')->constrained();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('service_date');
            $table->string('basis_hash', 64);
            $table->text('evidence');
            $table->timestamps();
            $table->index(['facility_id', 'service_date', 'child_id'], 'billing_reservation_reason_scope');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_reservation_reasons');
        Schema::dropIfExists('billing_reservation_snapshots');
    }
};
