<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('nhif_daily_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('support_record_id')->constrained()->restrictOnDelete();
            $t->foreignId('service_code_master_id')->constrained()->restrictOnDelete();
            $t->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $t->text('evidence');
            $t->timestamps();
            $t->unique(['support_record_id','service_code_master_id'],'nhif_daily_review_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('nhif_daily_reviews')->exists()) throw new LogicException('保存済みの確認記録があります。');
        Schema::dropIfExists('nhif_daily_reviews');
    }
};
