<?php

namespace Tests\Feature\Billing;

use App\Exceptions\BillingPeriodLockedException;
use App\Models\BillingPeriod;
use App\Models\Child;
use App\Models\Facility;
use App\Models\FacilityServiceSetting;
use App\Models\ServiceCodeMaster;
use App\Models\UsageRecord;
use App\Services\Billing\BillingCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingCalculationServiceTest extends TestCase
{
    use RefreshDatabase, \Tests\ConfirmsAbsenceFixture;

    private const YEAR_MONTH = '2026-05';

    private Facility $facility;
    private Child $child;

    protected function setUp(): void
    {
        parent::setUp();

        $this->facility = Facility::create([
            'name'             => 'テスト事業所',
            'facility_code'    => '1310000001',
            'service_type'     => 'houday',
            'area_unit_price'  => 10.00,
            'capacity_per_day' => 10,
        ]);

        $this->child = Child::create([
            'facility_id'     => $this->facility->id,
            'name'            => 'テスト児童',
            'name_kana'       => 'テストジドウ',
            'contract_status' => 'active',
        ]);

        $this->child->supportPlans()->create(['plan_date' => '2026-04-01', 'planned_duration_minutes' => 120]);

        $this->child->recipientCertificates()->create([
            'certificate_number'    => '1234567890',
            'status'                => 'active',
            'valid_from'            => '2026-04-01',
            'monthly_limit'         => 23,
            'copayment_rate'        => 10,
            'copayment_cap_monthly' => 4600,
            'service_type'          => 'houday',
        ]);

        // 基本報酬（授業日・定員10人以下）
        $this->createCode('631000', 604, 'base', ['day_type' => 'school_day', 'max_capacity' => 10]);
        // 送迎加算（迎え）
        $this->createCode('636100', 54, 'addition', ['requires_pickup' => true], enable: true);
        // 欠席時対応加算
        $this->createCode('636300', 94, 'addition', ['absent_with_notice' => true], enable: true);
    }

    private function createCode(string $code, int $units, string $category, array $conditions, bool $enable = false): ServiceCodeMaster
    {
        $master = ServiceCodeMaster::create([
            'revision_date' => '2024-04-01',
            'service_type'  => 'houday',
            'service_code'  => $code,
            'service_name'  => "テストコード{$code}",
            'unit_count'    => $units,
            'unit_type'     => 'per_day',
            'category'      => $category,
            'conditions'    => $conditions,
            'valid_from'    => '2024-04-01',
        ]);

        if ($enable) {
            FacilityServiceSetting::create([
                'facility_id'            => $this->facility->id,
                'service_code_master_id' => $master->id,
                'is_enabled'             => true,
                'effective_from'         => '2024-04-01',
            ]);
        }

        return $master;
    }

    private function createUsageRecord(string $date, string $status = 'attended', bool $pickup = false): UsageRecord
    {
        $record = UsageRecord::create([
            'child_id'       => $this->child->id,
            'facility_id'    => $this->facility->id,
            'date'           => $date,
            'status'         => $status,
            'is_school_day'  => true,
            'pickup_done'    => $pickup,
            'billing_target' => true,
        ]);
        \Illuminate\Support\Facades\DB::table('child_school_days')->insert(['facility_id'=>$this->facility->id,'child_id'=>$this->child->id,'date'=>$date,'is_school_day'=>true,'created_at'=>now(),'updated_at'=>now()]);
        if ($status === 'absent_notice') $this->confirmAbsence($record);
        return $record;
    }

    private function service(): BillingCalculationService
    {
        return app(BillingCalculationService::class);
    }

    public function test_出席日には基本報酬と送迎加算が算定される(): void
    {
        $this->createUsageRecord('2026-05-07', 'attended', pickup: true);
        $this->createUsageRecord('2026-05-08', 'attended');

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);

        $detail = $period->billingDetails->firstWhere('child_id', $this->child->id);
        $this->assertNotNull($detail);
        $this->assertSame(2, $detail->total_days);

        // 基本報酬 604×2日 + 送迎加算 54×1回 = 1262単位
        $this->assertSame(1262, (int) $detail->total_units);
        // 総費用 = 単位数 × 10.00円
        $this->assertSame(12620, (int) $detail->total_amount);
        // 利用者負担 = 1割（上限4600円未満なのでそのまま）
        $this->assertSame(1262, (int) $detail->copayment_amount);
        $this->assertSame(1262, (int) $detail->copayment_cap_applied);
        $this->assertSame(12620 - 1262, (int) $detail->insurance_amount);
    }

    public function test_transport_reconciliation_explains_both_legs_and_rejects_a_stale_guardian_transport_charge(): void
    {
        $dropoffCode = $this->createCode('636101', 54, 'addition', ['requires_dropoff' => true], enable: true);
        $this->facility->update(['yoyaku_business_id' => 77]);
        $this->child->update(['yoyaku_user_id' => 501]);
        $record = $this->createUsageRecord('2026-05-07', pickup: true);
        $record->update(['dropoff_done' => true]);
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails()->sole();
        $record->update(\App\Services\TransportEvidence::imported($record, [
            'pickup' => ['plan' => 'guardian', 'at' => '2026-05-07T05:00:00Z'],
            'dropoff' => ['plan' => 'facility', 'at' => '2026-05-07T08:00:00Z'],
        ]));

        $legs = app(\App\Services\Billing\TransportBillingReconciliation::class)
            ->forMonth($this->facility, self::YEAR_MONTH, $period, $this->child->id)->keyBy('direction');
        $this->assertSame(['guardian_conflict', 'unsupported_claim'], $legs['pickup']['alerts']);
        $this->assertSame('14:00', $legs['pickup']['recorded_at']);
        $this->assertSame(1, $legs['pickup']['claimed']);
        $this->assertSame('performed', $legs['dropoff']['actual']);
        $this->assertSame(1, $legs['dropoff']['claimed']);
        $this->assertSame([], $legs['dropoff']['alerts']);

        $row = collect(app(\App\Services\Billing\BillingBoard::class)->state($this->facility->id, self::YEAR_MONTH)['rows'])->sole();
        $this->assertSame(1, $row['transport_alerts']);
        $staff = \App\Models\User::factory()->create();
        \App\Models\Staff::create(['facility_id' => $this->facility->id, 'user_id' => $staff->id, 'name' => '架空担当者', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($staff)->get('/billing/daily-records?month='.self::YEAR_MONTH.'&transport=alerts')->assertInertia(fn ($page) => $page
            ->has('transportRows', 1)->where('transportRows.0.direction', 'pickup')->where('transportRows.0.plan', 'guardian'));
        try {
            app(\App\Services\Billing\BillingCompletenessGuard::class)->assertDetail($detail);
            $this->fail('The stale transport addition should block confirmation.');
        } catch (\App\Exceptions\BillingIssueException $error) {
            $this->assertSame('transport_claim_without_actual', $error->issueCode);
            $this->assertSame('迎え', $error->issueValues['direction']);
        }

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails()->sole();
        $additions = $detail->dailyServiceRecords()->whereHas('serviceCodeMaster', fn ($query) => $query->where('category', 'addition'))->get();
        $this->assertSame([$dropoffCode->id], $additions->pluck('service_code_master_id')->all());
        $base = $detail->dailyServiceRecords()->whereHas('serviceCodeMaster', fn ($query) => $query->where('category', 'base'))->sole();
        $this->assertFalse($base->is_pickup);
        $this->assertTrue($base->is_dropoff);
        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertDetail($detail);
    }

    public function test_欠席日には基本報酬を算定せず欠席時対応加算のみ算定する(): void
    {
        $this->createUsageRecord('2026-05-07', 'absent_notice');

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);

        $detail = $period->billingDetails->firstWhere('child_id', $this->child->id);
        $this->assertNotNull($detail);

        // 出席日数は0日
        $this->assertSame(0, $detail->total_days);

        // 欠席時対応加算 94単位のみ。基本報酬604単位が含まれていれば過請求
        $this->assertSame(94, (int) $detail->total_units);

        $codes = $detail->billingDetailLines()->pluck('service_code')->all();
        $this->assertContains('636300', $codes);
        $this->assertNotContains('631000', $codes);
    }

    public function test_利用者負担は月額上限でカットされる(): void
    {
        // 8日出席 → 基本報酬 604×8 = 4832単位 = 48320円 → 1割 4832円 > 上限4600円
        foreach (range(11, 18) as $day) {
            $this->createUsageRecord(sprintf('2026-05-%02d', $day));
        }

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails->firstWhere('child_id', $this->child->id);

        $this->assertSame(4832, (int) $detail->copayment_amount);
        $this->assertSame(4600, (int) $detail->copayment_cap_applied);
        $this->assertSame(48320 - 4600, (int) $detail->insurance_amount);
    }

    public function test_請求対象外の利用記録は算定されない(): void
    {
        $record = $this->createUsageRecord('2026-05-07');
        $record->update(['billing_target' => false]);

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);

        $this->assertCount(0, $period->billingDetails);
    }

    public function test_請求対象の出席に受給者証がなければ月次処理を停止する(): void
    {
        $this->child->recipientCertificates()->update(['status' => 'expired']);
        $this->createUsageRecord('2026-05-07');

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);

    }

    public function test_確定済みの請求期間は再計算できない(): void
    {
        $this->createUsageRecord('2026-05-07');
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $period->update(['status' => 'confirmed']);

        $this->expectException(BillingPeriodLockedException::class);

        $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
    }

    public function test_提出済みの請求期間も再計算できない(): void
    {
        $this->createUsageRecord('2026-05-07');
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $period->update(['status' => 'submitted']);

        $this->expectException(BillingPeriodLockedException::class);

        $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
    }

    public function test_欠席時対応加算は月回数上限を超えて算定されない(): void
    {
        // 欠席時対応加算（月4回上限）に上限を設定
        ServiceCodeMaster::where('service_code', '636300')->update([
            'conditions' => json_encode(['absent_with_notice' => true, 'monthly_limit' => 4]),
        ]);

        // 連絡あり欠席が6日
        foreach (range(11, 16) as $day) {
            $this->createUsageRecord(sprintf('2026-05-%02d', $day), 'absent_notice');
        }

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails->firstWhere('child_id', $this->child->id);

        $line = $detail->billingDetailLines()->where('service_code', '636300')->first();
        $this->assertNotNull($line);
        $this->assertSame(4, (int) $line->count);
        $this->assertSame(94 * 4, (int) $line->total_units);
    }

    public function test_時間区分付き基本報酬は計画支援時間で選択される(): void
    {
        // 時間区分1（30分〜1.5h）と区分2（1.5h超〜3h）のコードを用意
        ServiceCodeMaster::where('service_code', '631000')->delete();
        $this->createCode('631101', 500, 'base', ['day_type' => 'school_day', 'time_category' => 1]);
        $this->createCode('631102', 600, 'base', ['day_type' => 'school_day', 'time_category' => 2]);

        // 個別支援計画: 支援時間 120分 → 区分2
        $this->child->supportPlans()->create([
            'plan_date'                => '2026-04-01',
            'planned_duration_minutes' => 120,
        ]);

        $this->createUsageRecord('2026-05-07');

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails->firstWhere('child_id', $this->child->id);

        $codes = $detail->billingDetailLines()->pluck('service_code')->all();
        $this->assertContains('631102', $codes);
        $this->assertNotContains('631101', $codes);
    }

    public function test_無償化対象の児童は利用者負担が0円になる(): void
    {
        $this->child->recipientCertificates()->update(['is_free_of_charge' => true]);
        $this->createUsageRecord('2026-05-07');

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails->firstWhere('child_id', $this->child->id);

        $this->assertSame(0, (int) $detail->copayment_cap_applied);
        $this->assertSame((int) $detail->total_amount, (int) $detail->insurance_amount);
    }

    public function test_処遇改善加算は合計単位数に加算率を乗じて算定される(): void
    {
        $treatmentMaster = $this->createCode('636800', 0, 'addition', ['rate_based' => true], enable: true);

        \App\Models\TreatmentImprovementSetting::create([
            'facility_id'            => $this->facility->id,
            'service_code_master_id' => $treatmentMaster->id,
            'rate'                   => 13.10,
            'effective_from'         => '2024-06-01',
        ]);

        // 2日出席 → 基本 604×2 = 1208単位 → 処遇改善 round(1208 × 13.1%) = 158単位
        $this->createUsageRecord('2026-05-07');
        $this->createUsageRecord('2026-05-08');

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails->firstWhere('child_id', $this->child->id);

        $line = $detail->billingDetailLines()->where('service_code', '636800')->first();
        $this->assertNotNull($line);
        $this->assertSame(158, (int) $line->total_units);
        $this->assertSame(1208 + 158, (int) $detail->total_units);
    }

    public function test_下書きの請求期間は再計算で明細が再生成される(): void
    {
        $this->createUsageRecord('2026-05-07');
        $first = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $this->assertSame('draft', $first->status);

        $this->createUsageRecord('2026-05-08');
        $second = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);

        $this->assertSame($first->id, $second->id);
        $detail = $second->billingDetails->firstWhere('child_id', $this->child->id);
        $this->assertSame(2, $detail->total_days);
    }
 public function test_absence_status_alone_does_not_generate_an_addition(): void {
  $this->createUsageRecord('2026-05-07','absent_notice');
  \Illuminate\Support\Facades\DB::table('absence_notices')->delete();
  $period=$this->service()->calculateMonthlyBilling($this->facility->id,self::YEAR_MONTH);
  $detail=$period->billingDetails->firstWhere('child_id',$this->child->id);
  $this->assertFalse($detail->billingDetailLines()->where('service_code','636300')->exists());
 }

    public function test_monthly_calendar_overrides_an_old_school_day_snapshot_in_billing(): void
    {
        $record=$this->createUsageRecord('2026-05-07');
        $this->createCode('631111',500,'base',['day_type'=>'holiday','max_capacity'=>10]);
        \Illuminate\Support\Facades\DB::table('child_school_days')->where('child_id',$this->child->id)->update(['is_school_day'=>false]);
        $this->assertTrue($record->fresh()->is_school_day);
        $period=$this->service()->calculateMonthlyBilling($this->facility->id,'2026-05');
        $this->assertEquals(500,$period->billingDetails->first()->total_units);
    }

    public function test_school_day_must_be_confirmed_in_the_monthly_calendar_before_billing(): void
    {
        $this->createUsageRecord('2026-05-07');
        \Illuminate\Support\Facades\DB::table('child_school_days')->delete();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->expectExceptionMessage('学校日・休業日が未設定');
        $this->service()->calculateMonthlyBilling($this->facility->id,'2026-05');
    }

    public function test_missing_certificate_type_never_falls_back_to_facility_type(): void
    {
        $this->createUsageRecord('2026-05-07');
        $this->child->recipientCertificates()->update(['service_type'=>null]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->expectExceptionMessage('サービス種別が未設定');
        $this->service()->calculateMonthlyBilling($this->facility->id,'2026-05');
    }

}
