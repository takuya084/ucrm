<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 上限額管理結果票（K411）の国保連とのやりとり。追記専用。
 * 作成区分（新規・修正・取消）を、作成・送付・受付・審査の結果から決めるために使う。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nhif_cap_result_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained()->restrictOnDelete();
            $table->foreignId('copayment_cap_management_id')->constrained()->restrictOnDelete();
            // generated / sent / accepted / rejected / decided / returned / revision_requested / cancel_requested
            $table->string('kind', 24);
            $table->date('occurred_on');
            $table->text('reason')->nullable();          // 暗号化（修正・取消の理由、返戻の理由）
            $table->text('payload')->nullable();         // 暗号化（作成した内容の写し・作成区分）
            $table->char('content_sha256', 64)->nullable();
            $table->foreignId('billing_export_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['copayment_cap_management_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nhif_cap_result_events');
    }
};
