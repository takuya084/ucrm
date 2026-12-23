<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    public function up(): void
    {
        Schema::create('nhif_household_reviews',function (Blueprint $t){
            $t->id();
            $t->foreignId('facility_id')->constrained()->restrictOnDelete();
            $t->foreignId('child_id')->constrained()->restrictOnDelete();
            $t->char('month',7);
            $t->unsignedInteger('revision');
            $t->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $t->text('payload');
            $t->timestamp('created_at');
            $t->unique(['facility_id','child_id','month','revision'],'nhif_household_revision');
        });
    }
    public function down(): void
    {
        if (DB::table('nhif_household_reviews')->exists()) throw new LogicException('保存済みの世帯確認があります。');
        Schema::dropIfExists('nhif_household_reviews');
    }
};
