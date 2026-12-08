<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('usage_records', fn (Blueprint $table) => $table->text('transport_evidence')->nullable());
    }

    public function down(): void
    {
        Schema::table('usage_records', fn (Blueprint $table) => $table->dropColumn('transport_evidence'));
    }
};
