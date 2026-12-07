<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('error_claims', function (Blueprint $table) {
            $table->date('submission_date')->nullable();
            $table->text('submission_reference')->nullable();
            $table->foreignId('submission_recorded_by')->nullable()->constrained('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('error_claims', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submission_recorded_by');
            $table->dropColumn(['submission_date', 'submission_reference']);
        });
    }
};
