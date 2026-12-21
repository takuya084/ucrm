<?php

namespace Tests\Feature\Billing;

use App\Models\BillingDetail;
use App\Models\BillingDetailLine;
use App\Models\BillingPeriod;
use App\Models\Child;
use App\Models\Contract;
use App\Models\DailyServiceRecord;
use App\Models\Facility;
use App\Models\FacilityServiceSetting;
use App\Models\Guardian;
use App\Models\ServiceCodeMaster;
use App\Models\UsageRecord;
use App\Services\Billing\BillingCalculationService;
use App\Services\Billing\BillingExportBundleService;
use App\Services\Billing\Nhif\PerformanceRecordMap;
use App\Services\Billing\NhifCsvExportService;
use App\Exceptions\BillingIssueException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 基本報酬・加算・減算と、サービス提供実績記録票（K611）の記載項目・集計方法。
 *
 * 期待値はインタフェース仕様書 事業所編 2.1.3.6 の項目定義と、(5)(6) 入力必須項目と様式の対応表
 * 【サービス提供年月：令和6年4月以降】の 0301・0501 列から組み立てる（項番は1始まり。データ部の index は項番-1）。
 * 加算の名称は厚生労働省 障害児支援サービスコード表（令和8年6月施行）の略称。
 */
class NhifPerformanceRecordTest extends TestCase
{
    use RefreshDatabase, \Tests\ConfirmsAbsenceFixture;

    private const MONTH = '2026-05';

    private Facility $facility;
    private Child $child;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->facility = Facility::create([
            'name' => 'テスト事業所', 'facility_code' => '1310000001', 'service_type' => 'houday',
            'area_unit_price' => 10.00, 'area_category_code' => '20', 'capacity_per_day' => 10,
        ]);
        $this->child = Child::create([
            'facility_id' => $this->facility->id, 'name' => 'テスト児童', 'name_kana' => 'テストジドウ', 'contract_status' => 'active',
        ]);
        $guardian = Guardian::create(['name' => 'テスト保護者', 'name_kana' => 'テストホゴシャ']);
        $this->child->guardians()->attach($guardian->id, ['is_primary' => true, 'priority_order' => 1]);
        $this->child->supportPlans()->create(['plan_date' => '2026-03-01', 'planned_duration_minutes' => 120]);
        $certificate = $this->child->recipientCertificates()->create([
            'certificate_number' => '1234567890', 'status' => 'active', 'valid_from' => '2026-04-01',
            'monthly_limit' => 23, 'copayment_rate' => 10, 'copayment_cap_monthly' => 4600,
            'service_type' => 'houday', 'municipality_code' => '131059', 'decision_service_code' => '631000',
        ]);
        Contract::create([
            'child_id' => $this->child->id, 'facility_id' => $this->facility->id, 'recipient_certificate_id' => $certificate->id,
            'contracted_amount' => 23, 'contract_start_date' => '2026-04-01', 'first_service_date' => '2026-04-03', 'record_number' => '1',
        ]);
        $this->code('631000', 'テスト基本', 604, 'base', ['day_type' => 'school_day', 'max_capacity' => 10]);
    }

    private function code(string $code, string $name, int $units, string $category, array $conditions = [], bool $enable = false): ServiceCodeMaster
    {
        $master = ServiceCodeMaster::create([
            'revision_date' => '2024-04-01', 'service_type' => 'houday', 'service_code' => $code, 'service_name' => $name,
            'unit_count' => $units, 'unit_type' => 'per_day', 'category' => $category, 'conditions' => $conditions, 'valid_from' => '2024-04-01',
        ]);
        if ($enable) {
            FacilityServiceSetting::create(['facility_id' => $this->facility->id, 'service_code_master_id' => $master->id, 'is_enabled' => true, 'effective_from' => '2024-04-01']);
        }
        return $master;
    }

    private function usage(string $date, string $status = 'attended', bool $pickup = false, bool $dropoff = false): UsageRecord
    {
        DB::table('child_school_days')->insert(['facility_id' => $this->facility->id, 'child_id' => $this->child->id, 'date' => $date, 'is_school_day' => true, 'created_at' => now(), 'updated_at' => now()]);
        $record = UsageRecord::create([
            'child_id' => $this->child->id, 'facility_id' => $this->facility->id, 'date' => $date, 'status' => $status, 'is_school_day' => true,
            'check_in_time' => $status === 'attended' ? '15:30' : null, 'check_out_time' => $status === 'attended' ? '17:30' : null,
            'pickup_done' => $pickup, 'dropoff_done' => $dropoff, 'billing_target' => true,
        ]);
        if ($status === 'absent_notice') {
            $this->confirmAbsence($record);
        }
        return $record;
    }

    private function calculate(): BillingPeriod
    {
        return app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id, self::MONTH);
    }

    /** 算定エンジンが日ごとの実施記録から付けた加算と同じ形で、日別サービス実績と明細書の明細行を加える */
    private function claim(BillingDetail $detail, ServiceCodeMaster $code, array $usages, array $attributes = []): void
    {
        foreach ($usages as $usage) {
            DailyServiceRecord::create($attributes + [
                'usage_record_id' => $usage->id, 'billing_detail_id' => $detail->id, 'service_code_master_id' => $code->id,
                'service_code' => $code->service_code, 'units' => $code->unit_count,
            ]);
        }
        BillingDetailLine::create([
            'billing_detail_id' => $detail->id, 'service_code_master_id' => $code->id, 'service_code' => $code->service_code,
            'service_name' => $code->service_name, 'count' => count($usages), 'units_per_count' => $code->unit_count,
            'total_units' => $code->unit_count * count($usages),
        ]);
    }

    /** @return array{0: array<int,string>, 1: array<int, array<int,string>>} 基本情報のデータ部と、日付をキーにした明細のデータ部 */
    private function k611(BillingPeriod $period): array
    {
        $utf8 = mb_convert_encoding(Storage::disk('local')->get(app(NhifCsvExportService::class)->generatePerformanceRecordCsv($period->fresh())), 'UTF-8', 'SJIS-win');
        $rows = array_map(fn ($line) => array_slice(str_getcsv($line), 2), array_values(array_filter(explode("\r\n", $utf8), fn ($l) => $l !== '')));
        $base = array_values(array_filter($rows, fn ($r) => ($r[0] ?? null) === 'K611' && $r[1] === '01'))[0];
        $days = [];
        foreach (array_filter($rows, fn ($r) => ($r[0] ?? null) === 'K611' && $r[1] === '02') as $r) {
            $days[(int) $r[8]] = $r;
        }
        return [$base, $days];
    }

    public function test_専門的支援実施加算を算定した日は明細101に1・基本情報161に回数を設定する(): void
    {
        // 修正前は実績記録票に専門的支援実施加算の欄（明細101・基本161）を出力していなかった（外部調査③）
        $code = $this->code('635702', '放デイ専門的支援実施加算', 150, 'addition', [], true);
        $user = \App\Models\User::factory()->create();
        $staff = \App\Models\Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空PT', 'role' => 'admin', 'is_active' => true]);
        $staff->qualifications()->create(['qualification' => 'pt']);
        $this->actingAs($user);
        $context = ['month' => self::MONTH, 'child_id' => $this->child->id];
        $qualification = ['staff_id' => $staff->id, 'qualification' => 'pt', 'qualification_reference' => '架空資格台帳', 'five_years_verified' => false];
        $this->postJson('/billing/professional-support/plans', $context + $qualification + [
            'support_plan_id' => $this->child->supportPlans()->sole()->id, 'valid_from' => '2026-05-01', 'valid_to' => '2026-05-31',
            'authored_on' => '2026-04-20', 'explained_on' => '2026-04-21', 'consented_on' => '2026-04-22',
            'domains' => ['motor'], 'content' => '架空の評価・目標・支援',
        ])->assertRedirect();
        $plan = \App\Models\ProfessionalSupportPlan::sole();
        $this->postJson('/billing/professional-support/month', $context + ['planned_days' => 3])->assertRedirect();
        foreach (['2026-05-07' => 'exclude', '2026-05-08' => 'include', '2026-05-11' => 'include'] as $date => $choice) {
            $usage = $this->usage($date);
            $usage->update(['check_in_time' => '14:00', 'check_out_time' => '17:00']);
            $support = \App\Models\SupportRecord::create(['child_id' => $this->child->id, 'usage_record_id' => $usage->id, 'staff_id' => $staff->id, 'date' => $date]);
            $this->postJson('/billing/professional-support/sessions', $context + $qualification + [
                'usage_record_id' => $usage->id, 'support_record_id' => $support->id, 'professional_support_plan_id' => $plan->id,
                'start' => '14:05', 'end' => '14:35', 'content' => '架空の実施内容', 'delivery' => 'individual', 'group_verified' => false,
                'claim_choice' => $choice,
            ])->assertRedirect();
        }
        $period = $this->calculate();
        $this->assertSame(2, $period->billingDetails()->sole()->dailyServiceRecords()->where('service_code_master_id', $code->id)->count());

        [$base, $days] = $this->k611($period);

        $this->assertSame('', $days[7][100], '算定しなかった日は空白');
        $this->assertSame('1', $days[8][100], '明細 項番101 専門的支援加算（支援実施時）');
        $this->assertSame('1', $days[11][100]);
        $this->assertSame('2', $base[160], '基本情報 項番161 専門的支援加算（支援実施時）（回）= 明細書の回数');

        // 明細書（K122-03）の同じサービスコードの回数と一致
        $utf8 = mb_convert_encoding(Storage::disk('local')->get(app(NhifCsvExportService::class)->generateBillingCsv($period->fresh())), 'UTF-8', 'SJIS-win');
        $line = collect(explode("\r\n", $utf8))->map(fn ($l) => str_getcsv($l))->first(fn ($r) => ($r[2] ?? null) === 'K122' && $r[3] === '03' && $r[8] === '635702');
        $this->assertSame('2', $line[10]);
    }

    public function test_送迎は往復を日ごとに設定し基本情報は片道回数_欠席は状況8(): void
    {
        $this->code('636240', '放デイ送迎加算１', 54, 'addition', ['requires_pickup' => true], true);
        $this->code('636241', '放デイ送迎加算１', 54, 'addition', ['requires_dropoff' => true], true);
        $this->code('635495', '放デイ欠席時対応加算Ⅰ', 94, 'addition', ['absent_with_notice' => true], true);
        $this->usage('2026-05-07', pickup: true, dropoff: true);
        $this->usage('2026-05-08', pickup: true);
        $this->usage('2026-05-12', status: 'absent_notice');

        [$base, $days] = $this->k611($this->calculate());

        $this->assertSame(['1', '1'], [$days[7][20], $days[7][21]], '項番21・22 送迎 往・復');
        $this->assertSame(['1', ''], [$days[8][20], $days[8][21]]);
        $this->assertSame('3', $base[33], '基本情報 項番34 送迎加算（回）は片道単位の回数');
        $this->assertSame('8', $days[12][35], '項番36 サービス提供の状況 8=欠席（欠席時対応加算）');
        $this->assertSame('', $days[12][13], '欠席日は開始時間を設定しない');
        $this->assertSame(['', ''], [$base[36], $base[110]], '算定日数(37)・施設種類(111)は0501で不要');
    }

    public function test_延長支援加算は区分を日ごとに設定し回数を明細書と照合する(): void
    {
        $code = new ServiceCodeMaster(['service_name' => '放デイ延長支援加算２１２', 'category' => 'addition', 'conditions' => ['extension_tier' => 'standard']]);
        $code->id = 901;
        $usage = fn (int $id, string $date) => tap(new UsageRecord(['date' => $date]), fn ($u) => $u->id = $id);
        $record = fn (int $usageId, string $date, string $tier) => tap(new DailyServiceRecord(['usage_record_id' => $usageId, 'service_code_master_id' => 901, 'calculation_snapshot' => ['extension_tier' => $tier]]))
            ->setRelation('usageRecord', $usage($usageId, $date))->setRelation('serviceCodeMaster', $code);
        $detail = (new BillingDetail())->setRelation('dailyServiceRecords', collect([$record(1, '2026-05-07', 'short'), $record(2, '2026-05-08', 'standard'), $record(3, '2026-05-09', 'long')]));

        $built = app(PerformanceRecordMap::class)->build($detail, self::MONTH, '0501');

        // 項番111: 1時間未満=1、1時間以上2時間未満=2、2時間以上=3。基本情報170は回数
        $this->assertSame([1 => [111 => '1'], 2 => [111 => '2'], 3 => [111 => '3']], $built['days']);
        $this->assertSame([170 => 3], $built['totals']);
        $this->assertSame([], $built['issues']);

        // 同じ日に延長支援加算が2つある場合は1日1つの欄に書けないため止める
        $detail->setRelation('dailyServiceRecords', collect([$record(1, '2026-05-07', 'short'), $record(1, '2026-05-07', 'long')]));
        $codes = array_column(app(PerformanceRecordMap::class)->build($detail, self::MONTH, '0501')['issues'], 'code');
        $this->assertContains('nhif_record_day_conflict', $codes);
        $this->assertContains('nhif_record_count_mismatch', $codes);
    }

    public function test_体制加算は実績記録票に記載欄がなく出力を止めない(): void
    {
        $master=$this->code('635010', '放デイ児童指導員等加配加算１', 75, 'addition', [], true);
        FacilityServiceSetting::where('service_code_master_id',$master->id)->firstOrFail()->update(['calculation_rule'=>['scope'=>'facility_daily','notification_reference'=>'架空の届出']]);
        $this->usage('2026-05-07');
        $period = $this->calculate();

        [$base, $days] = $this->k611($period);

        $this->assertSame('200', $base[18], '算定時間数計 2.00時間');
        $filled = array_keys(array_filter($days[7], fn ($v) => $v !== ''));
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 8, 13, 14, 15, 33], $filled, '体制加算の分だけ日ごとの欄が増えない');
    }

    public function test_実施記録のない加算が毎日付く設定は出力と提出準備を止めて設定へ案内する(): void
    {
        $master=$this->code('635603', '放デイ家族支援加算Ⅰ１', 300, 'addition', [], true);
        $visits=[$this->usage('2026-05-07'),$this->usage('2026-05-08')];
        $period = $this->calculate();
        $detail=$period->billingDetails()->sole();
        $this->assertFalse($detail->billingDetailLines()->where('service_code','635603')->exists());
        $this->assertFalse($detail->dailyServiceRecords()->where('service_code','635603')->exists());
        $this->assertContains('nhif_addition_without_evidence',array_column(app(PerformanceRecordMap::class)->issues($detail,self::MONTH),'code'));
        // Recreate the legacy, already-calculated two-day overclaim and keep the original export assertions.
        $this->claim($detail,$master,$visits);
        $this->assertSame(2, (int) $period->billingDetails()->sole()->billingDetailLines()->where('service_code', '635603')->value('count'));

        try {
            app(NhifCsvExportService::class)->generatePerformanceRecordCsv($period->fresh());
            $this->fail('実施記録のない加算は実績記録票に出力しない');
        } catch (BillingIssueException $e) {
            $this->assertSame('nhif_addition_without_evidence', $e->issueCode);
        }

        $warning = collect(app(BillingExportBundleService::class)->validate($period->fresh()))->firstWhere('code', 'nhif_addition_without_evidence');
        $this->assertNotNull($warning);
        $this->assertSame('error', $warning['level']);
        $this->assertStringContainsString('家族支援加算', $warning['message'] ?? json_encode($warning, JSON_UNESCAPED_UNICODE));
        $this->assertStringEndsWith('/billing/settings/service-codes', $warning['fixes'][0]['href'] ?? ($warning['issue']['fixes'][0]['href'] ?? ''));
    }

    public function test_種類を判定できない加算は出力しない(): void
    {
        $this->code('639999', '架空の加算', 10, 'addition', [], true);
        $this->usage('2026-05-07');
        $period = $this->calculate();

        $this->expectException(BillingIssueException::class);
        try {
            app(NhifCsvExportService::class)->generatePerformanceRecordCsv($period->fresh());
        } catch (BillingIssueException $e) {
            $this->assertSame('nhif_record_item_unknown', $e->issueCode);
            throw $e;
        }
    }

    public function test_サービスコード表の略称から記載項目と設定値を判定する(): void
    {
        $map = app(PerformanceRecordMap::class);
        $c = fn (string $name, string $form = '0501', string $category = 'addition') => $map->classify(new ServiceCodeMaster(['service_name' => $name, 'category' => $category]), $form);

        // 家族支援加算: 明細78 Ⅰイ=1 Ⅰロ=2 Ⅰハ=3 Ⅰニ=4 Ⅱイ=5 Ⅱロ=6、基本情報121（サービスコード表 Ⅰ１〜Ⅰ４＝（Ⅰ）イ〜ニ、Ⅱ１・Ⅱ２＝（Ⅱ）イ・ロ）
        foreach (['放デイ家族支援加算Ⅰ１' => '1', '放デイ家族支援加算Ⅰ２' => '2', '児発家族支援加算Ⅰ３' => '3', '児発家族支援加算Ⅰ４' => '4', '放デイ家族支援加算Ⅱ１' => '5', '放デイ家族支援加算Ⅱ２' => '6'] as $name => $value) {
            $this->assertSame(['family_support', $value, 78, 121], [$c($name)['kind'], $c($name)['value'], $c($name)['detail'], $c($name)['base']], $name);
        }
        // 医療連携体制加算: 明細74 Ⅰ=1…Ⅴ=5、Ⅶ=7。（Ⅵ）は令和3年4月以降の設定値がない
        foreach (['児発医療連携体制加算Ⅰ' => '1', '放デイ医療連携体制加算Ⅲ' => '3', '児発医療連携体制加算Ⅳ２' => '4', '放デイ医療連携体制加算Ⅴ３' => '5', '放デイ医療連携体制加算Ⅶ' => '7'] as $name => $value) {
            $this->assertSame(['medical_coordination', $value, null], [$c($name)['kind'], $c($name)['value'], $c($name)['issue']], $name);
        }
        $this->assertSame('nhif_record_item_unsupported', $c('放デイ医療連携体制加算Ⅵ')['issue']);
        // 様式による違い: 食事提供加算は0301のみ（明細32・基本45）、通所自立支援・自立サポートは0501のみ
        $this->assertSame([32, 45, null], [$c('児発食事提供加算Ⅰ', '0301')['detail'], $c('児発食事提供加算Ⅰ', '0301')['base'], $c('児発食事提供加算Ⅰ', '0301')['issue']]);
        $this->assertSame('nhif_record_item_unsupported', $c('放デイ通所自立支援加算', '0301')['issue']);
        $this->assertSame([102, 162, 'count'], [$c('放デイ通所自立支援加算')['detail'], $c('放デイ通所自立支援加算')['base'], $c('放デイ通所自立支援加算')['aggregate']]);
        $this->assertSame([113, 172], [$c('放デイ自立サポート加算')['detail'], $c('放デイ自立サポート加算')['base']]);
        $this->assertSame([99, 159], [$c('児発入浴支援加算')['detail'], $c('児発入浴支援加算')['base']]);
        $this->assertSame([103, 163], [$c('放デイ子育てサポート加算')['detail'], $c('放デイ子育てサポート加算')['base']]);
        // 集中的支援加算は基本情報156（支援開始日）、保育・教育等移行支援加算は140・141（日付）が必要で、記録欄がない
        $this->assertSame('nhif_record_item_unsupported', $c('放デイ集中的支援加算')['issue']);
        $this->assertSame('nhif_record_item_unsupported', $c('放デイ保育教育等移行支援加算（退所後）')['issue']);
        // 記載欄のないもの
        foreach (['放デイ児童指導員等加配加算１' => 'facility', '難児発専門的支援体制加算１' => 'facility', '放デイ処遇改善加算Ⅰイ' => 'rate',
            '放デイ個別サポート加算Ⅰ１（一定要件）' => 'child_specific', '児発関係機関連携加算Ⅰ' => 'coordination', '放デイ上限額管理加算' => 'cap_management'] as $name => $kind) {
            $this->assertSame([$kind, 'none'], [$c($name)['kind'], $c($name)['aggregate']], $name);
        }
        $this->assertSame('reduction', $c('放デイ情報公表未報告減算', '0501', 'subtraction')['kind']);
        // 児童ごと・実施日ごとの記録が必要なもの
        $this->assertFalse($c('放デイ個別サポート加算Ⅰ１（一定要件）')['evidence']);
        $this->assertFalse($c('放デイ家族支援加算Ⅰ１')['evidence']);
        $this->assertTrue($c('放デイ児童指導員等加配加算１')['evidence']);
        // 名称だけの送迎・欠席時対応加算は、方向・欠席の連絡の条件がないと出席日に毎日付く
        $this->assertFalse($c('放デイ送迎加算１')['evidence']);
        $this->assertFalse($c('放デイ欠席時対応加算Ⅰ')['evidence']);
    }

    public function test_令和8年6月のサービスコード表の加算の略称はすべて種類を判定できる(): void
    {
        $map = app(PerformanceRecordMap::class);
        $names = require base_path('tests/Fixtures/nhif-r8-addition-names.php');
        $this->assertGreaterThan(60, count($names));
        foreach ($names as $name => $category) {
            $result = $map->classify(new ServiceCodeMaster(['service_name' => $name, 'category' => $category]), str_starts_with($name, '児発') ? '0301' : '0501');
            $this->assertNotNull($result['kind'], $name);
        }
    }

    public function test_令和6年3月以前の提供月は対応表が違うため作成しない(): void
    {
        $result = app(PerformanceRecordMap::class)->build(new BillingDetail(), '2024-03', '0501');
        $this->assertSame('nhif_record_spec_unavailable', $result['issues'][0]['code']);
        $this->assertSame([], app(PerformanceRecordMap::class)->build(tap(new BillingDetail())->setRelation('dailyServiceRecords', collect()), '2024-04', '0501')['issues']);
    }
}
