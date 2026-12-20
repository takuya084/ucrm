<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 明細書の契約情報・日数情報（K122-02/05）の根拠。
 * 既存行は補完しない（決定サービスコード・最初の提供日は受給者証・原簿を見て職員が入力する）。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 支給決定の区分（重症心身障害児・医療的ケア児など）は要配慮個人情報のため、他の受給者証項目と同じく暗号化して保存する
        // （config/privacy.php に登録。既存行は null のため平文は残らない）
        Schema::table('recipient_certificates', function (Blueprint $table) {
            $table->longText('decision_service_code')->nullable()
                ->comment('決定サービスコード（受給者証の支給決定。インタフェース仕様書 事業所編 契約情報レコード）');
            $table->char('pii_i_decision_service_code', 64)->nullable();
        });

        Schema::table('contracts', function (Blueprint $table) {
            $table->longText('first_service_date')->nullable()
                ->comment('一連の利用契約の下で最初にサービスを提供した日（利用記録から決められない場合のみ入力）');
            $table->char('pii_i_first_service_date', 64)->nullable();
        });

        // 確定時点の明細書根拠。追記専用（更新・削除しない）
        Schema::create('nhif_claim_bases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('facility_id')->constrained()->cascadeOnDelete();
            $table->foreignId('billing_detail_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('revision');
            $table->text('payload');
            $table->char('payload_sha256', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['billing_detail_id', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nhif_claim_bases');
        Schema::table('contracts', fn (Blueprint $table) => $table->dropColumn(['first_service_date', 'pii_i_first_service_date']));
        Schema::table('recipient_certificates', fn (Blueprint $table) => $table->dropColumn(['decision_service_code', 'pii_i_decision_service_code']));
    }
};
