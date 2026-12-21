<?php

namespace Tests\Feature\Billing;

use App\Exceptions\BillingPeriodLockedException;
use App\Models\{AuditLog, BillingMonthlyReductionResolution, BillingNewDesignationRecord, BillingPeriod, BillingPreflightRecord, BillingReductionEvidence, Staff, User};
use App\Services\Billing\{BillingCompletenessGuard, BillingMonthlyReduction, BillingPreflight, BillingReductionReview, BillingReductionRules, NhifCsvExportService};
use App\Services\Billing\BillingNewDesignationRate;
use App\Services\Billing\BillingMedicalCareBaseCode;
use Illuminate\Support\Facades\Storage;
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
        require_once base_path('tests/Fixtures/nhif-claim-basis.php');
        nhifClaimBasisFixture($this->child, '2026-04-01');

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

    private function createUsageRecord(string $date, string $status = 'attended', bool $pickup = false, ?Child $child = null): UsageRecord
    {
        $child ??= $this->child;
        $record = UsageRecord::create([
            'child_id'       => $child->id,
            'facility_id'    => $this->facility->id,
            'date'           => $date,
            'status'         => $status,
            'is_school_day'  => true,
            'pickup_done'    => $pickup,
            'billing_target' => true,
        ]);
        \Illuminate\Support\Facades\DB::table('child_school_days')->insert(['facility_id'=>$this->facility->id,'child_id'=>$child->id,'date'=>$date,'is_school_day'=>true,'created_at'=>now(),'updated_at'=>now()]);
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

    public function test_transport_claims_without_a_matching_child_and_month_appear_in_billing_checks(): void
    {
        $this->createUsageRecord('2026-05-07', pickup: true);
        $this->createUsageRecord('2026-05-08', pickup: true);
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails()->sole();
        $prior = $this->createUsageRecord('2026-04-30', pickup: true);
        $foreign = Facility::create(['name' => '架空の別施設']);
        $foreignChild = Child::create(['facility_id' => $foreign->id, 'name' => '架空の別施設児童', 'contract_status' => 'active']);
        $other = UsageRecord::create(['facility_id' => $foreign->id, 'child_id' => $foreignChild->id,
            'date' => '2026-05-09', 'status' => 'attended', 'pickup_done' => true]);
        $claims = $detail->dailyServiceRecords()->where('service_code', '636100')->orderBy('id')->get();
        $claims[0]->update(['usage_record_id' => $prior->id]);
        $claims[1]->update(['usage_record_id' => $other->id]);

        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空照合担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $params = ['month' => self::YEAR_MONTH, 'child_id' => $this->child->id];
        $url = route('billing.daily-records.index', $params + ['transport' => 'alerts']);
        $this->get($url)->assertInertia(fn ($page) => $page
            ->has('transportRows', 3)
            ->where('transportRows.2.child_id', $this->child->id)
            ->where('transportRows.2.child_name', $this->child->name)
            ->where('transportRows.2.date', null)->where('transportRows.2.direction', 'pickup')
            ->where('transportRows.2.actual', 'unlinked_record')->where('transportRows.2.claimed', 2)
            ->where('transportRows.2.alerts', ['unmatched_usage']));
        $this->get(route('billing.board.preflight', $params))->assertInertia(fn ($page) => $page
            ->where('selected.monthly', fn ($findings) => $findings->contains(fn ($finding) =>
                $finding['area'] === '送迎実績と送迎加算' && $finding['level'] === 'blocked'
                && $finding['message'] === '迎えの加算が、この児童・利用月の利用実績に結び付いていません。')));
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();

        $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $this->get($url)->assertInertia(fn ($page) => $page->has('transportRows', 0));
    }

    public function test_transport_aggregate_is_checked_by_direction_before_confirmation(): void
    {
        $dropoff = $this->createCode('636101', 54, 'addition', ['requires_dropoff' => true], enable: true);
        $record = $this->createUsageRecord('2026-05-07', pickup: true);
        $record->update(['dropoff_done' => true]);
        $calculate = fn () => $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $guard = app(BillingCompletenessGuard::class);
        $guard->assertDetail($detail);
        $detail->billingDetailLines()->where('service_code', '636100')->sole()->update(['units_per_count' => 53]);
        $this->assertSame(712, (int) $detail->total_units);

        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空照合担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $params = ['month' => self::YEAR_MONTH, 'child_id' => $this->child->id];
        $url = route('billing.daily-records.index', $params + ['transport' => 'alerts']);
        $message = '2026-05の送迎加算（迎え）で、提出明細と日別の算定記録が一致しません。';
        $this->get($url)->assertInertia(fn ($page) => $page->has('transportRows', 1)
            ->where('transportRows.0.direction', 'pickup')->where('transportRows.0.date', null)
            ->where('transportRows.0.alerts', ['transport_aggregate_mismatch']));
        $this->get(route('billing.board.preflight', $params))->assertInertia(fn ($page) => $page
            ->where('selected.monthly', fn ($findings) => $findings->contains(fn ($finding) =>
                $finding['level'] === 'blocked'
                && $finding['message'] === $message)));
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable()
            ->assertJsonPath('errors.billing.0', $message);
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $this->get($url)->assertInertia(fn ($page) => $page->has('transportRows', 0));
        $guard->assertDetail($detail);

        $detail->billingDetailLines()->where('service_code_master_id', $dropoff->id)->sole()->delete();
        $detail->update(['total_units' => 658]);
        $this->get($url)->assertInertia(fn ($page) => $page->has('transportRows', 1)
            ->where('transportRows.0.direction', 'dropoff')->where('transportRows.0.claimed', 0));
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $period->update(['status' => 'confirmed']);
        $detail->update(['status' => 'confirmed']);
        $detail->billingDetailLines()->where('service_code', '636100')->sole()->update(['units_per_count' => 53]);
        $guard->assertDetail($detail);
        $this->get($url)->assertInertia(fn ($page) => $page->has('transportRows', 0));
    }

    public function test_reduction_thresholds_periods_and_official_overlap(): void
    {
        $rules = \App\Services\Billing\BillingReductionRules::class;
        $this->assertSame([15, 75, 76, 87], array_map($rules::dailyLimit(...), [10, 50, 51, 60]));
        $this->assertSame(140, $rules::rollingLimit(11, 10));
        $this->assertSame(150, $rules::rollingLimit(12, 10));
        $staff = ['first_month' => '2026-10', 'staff_kind' => 'count', 'required_fte' => 200, 'actual_fte' => 179];
        $this->assertSame(70, $rules::period('staff', $staff, '2026-11')['rate']);
        $this->assertSame(50, $rules::period('staff', $staff, '2027-01')['rate']);
        $small = ['actual_fte' => 180] + $staff;
        $this->assertTrue($rules::period('staff', $small, '2026-12')['unknown']);
        $this->assertSame('2027-01', $rules::period('staff', $small + ['staff_exception' => 'granted'], '2027-01')['start']);
        $this->assertSame(50, $rules::period('manager', ['first_month' => '2026-06'], '2026-12')['rate']);
        $dates = ['first_month' => '2026-10', 'resolved_month' => '2026-12'];
        $this->assertNull($rules::period('plan', $dates, '2026-12')['rate']);
        $this->assertSame(99, $rules::period('restraint', $dates, '2026-12')['rate']);
        $this->assertSame(85, $rules::period('programme', $dates, '2026-10')['rate']);
        $this->assertSame(['manager' => 50, 'evaluation' => 85], $rules::combine(['capacity' => 70, 'manager' => 50, 'plan' => 70, 'evaluation' => 85])['rates']);
        $this->assertNotEmpty($rules::combine(['capacity' => 70, 'staff' => 70])['alternatives']);
        $this->assertSame(289, $rules::estimate(417, ['capacity' => 70, 'bcp' => 99]));
    }

    public function test_reduction_requires_audited_review_invalidates_changed_basis_and_blocks_unmatched_rates(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2027-01-15 12:00', 'Asia/Tokyo'));
        $this->facility->update(['designated_date' => '2020-04-01']);
        config(['billing_workflow.required' => false]);
        $user = \App\Models\User::factory()->create();
        \App\Models\Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空担当者', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $month = '2026-12';
        $date = '2026-12-04';
        $usage = $this->createUsageRecord($date);
        $context = ['month' => $month, 'service_type' => 'houday', 'child_id' => $this->child->id];
        $scope = ['month' => $month, 'service_type' => 'houday', 'designation' => 'standard', 'units' => 1,
            'capacity' => 10, 'open_days' => 1, 'complete' => true, 'reference' => '架空の指定通知・開所日台帳'];
        $guard = app(\App\Services\Billing\BillingCompletenessGuard::class);
        $reviewer = app(\App\Services\Billing\BillingReductionReview::class);
        $assessment = fn () => $reviewer->forMonth($this->facility->id, $month, 'houday');
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, $month);
        $detail = $period->billingDetails()->sole();
        $this->assertSame('reduction_review_required', $reviewer->decision($detail, $assessment())['blocking']);

        $confirm = fn () => $context + [
            'basis' => $reviewer->basis($this->facility->id, $month, $this->child->id, 'houday', $assessment()),
            'result' => 'no_additional_reduction', 'reason' => '架空の開所日台帳と指定権者の回答を照合しました。',
            'reference' => '架空照会記録2026-12',
        ];
        $old = $confirm();
        $this->postJson('/billing/reductions/confirmations', ['reason' => '確認済み'] + $old)->assertUnprocessable();
        $this->postJson('/billing/reductions/confirmations', $old)->assertRedirect();
        $this->assertSame('manual', $reviewer->decision($detail, $assessment())['status']);
        $guard->assertPeriod($period);
        $this->postJson('/billing/reductions/scope', $scope)->assertRedirect();
        $this->assertSame('unknown', $reviewer->decision($detail, $assessment())['status']);
        $this->postJson('/billing/reductions/confirmations', $old)->assertUnprocessable()->assertJsonValidationErrors('basis');

        foreach (range(1, 15) as $n) {
            $child = Child::create(['facility_id' => $this->facility->id, 'name' => '架空定員照合児'.$n, 'contract_status' => 'active']);
            UsageRecord::create(['facility_id' => $this->facility->id, 'child_id' => $child->id, 'date' => $date,
                'status' => 'attended', 'billing_target' => false, 'service_type' => 'houday']);
            if ($n === 10 || $n === 14) {
                $this->assertTrue($assessment()['dayRows'][0]['above_capacity']);
                $this->assertFalse($assessment()['dayRows'][0]['applied']);
            }
        }
        $this->assertSame(16, $assessment()['dayRows'][0]['attendance']);
        $this->assertTrue($assessment()['dayRows'][0]['applied']);
        $this->postJson('/billing/reductions/confirmations', $confirm())->assertRedirect();
        $this->assertSame('reduction_claim_unmatched', $reviewer->decision($detail, $assessment())['blocking']);
        $this->assertDatabaseCount('billing_reduction_confirmations', 2);
        $this->get('/billing/reductions?month='.$month.'&service_type=houday&child_id='.$usage->child_id)
            ->assertInertia(fn ($page) => $page->component('Billing/ReductionReview')->has('status.history', 2)->where('status.decision.blocking', 'reduction_claim_unmatched'));
        try {
            $guard->assertPeriod($period);
            $this->fail('Unmatched reduction should stop submission even after manual review.');
        } catch (\App\Exceptions\BillingIssueException $issue) {
            $this->assertSame('reduction_claim_unmatched', $issue->issueCode);
        }

        $variant = $this->createCode('63X001', 423, 'base', ['billing_reduction' => [
            'ordinary_code' => '631000', 'rates' => ['capacity' => 70], 'reference' => '架空公式コード確認資料',
        ]]);
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, $month);
        $detail = $period->billingDetails()->sole();
        $this->assertSame($variant->id, $detail->dailyServiceRecords()->sole()->service_code_master_id);
        $this->assertSame(423, (int) $detail->total_units);
        $this->assertSame('reduction_review_required', $reviewer->decision($detail, $assessment())['blocking']);
        $this->postJson('/billing/reductions/confirmations', $confirm())->assertRedirect();
        $guard->assertPeriod($period);
        $period->update(['status' => 'confirmed']);
        $detail->update(['status' => 'confirmed']);
        $this->postJson('/billing/reductions/confirmations', $confirm())->assertStatus(423);
        $guard->assertPeriod($period);
    }

    public function test_monthly_reduction_uses_official_codes_and_a_separate_negative_export_line(): void
    {
        $this->monthlyReductionEvidence(['bcp']);
        $this->createUsageRecord('2026-12-04', pickup: true);
        $this->createUsageRecord('2026-12-05');
        $this->assertSame(['61Z006', '61Z031', '61Z051', '61Z061', '61Z081', '63Z006', '63Z031', '63Z051', '63Z061', '63Z081'],
            ServiceCodeMaster::query()->where('unit_type', 'per_month')->whereIn('service_code', [
                ...BillingMonthlyReduction::codesFor('jidou'), ...BillingMonthlyReduction::codesFor('houday'),
            ])->orderBy('service_code')->pluck('service_code')->all());
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, '2026-12');
        $detail = $period->billingDetails()->sole();
        $line = $detail->billingDetailLines()->where('service_code', '63Z061')->sole();
        $this->assertSame([1, -12, -12], [(int) $line->count, (int) $line->units_per_count, (int) $line->total_units]);
        $this->assertSame(1250, (int) $detail->total_units); // 604 × 2 + 54 for pickup − 12
        $this->assertSame(2, $detail->dailyServiceRecords()->where('service_code', '631000')->count());

        Storage::fake('local');
        $path = app(NhifCsvExportService::class)->generateBillingCsv($period);
        $csv = mb_convert_encoding(Storage::disk('local')->get($path), 'UTF-8', 'SJIS-win');
        $this->assertStringContainsString('63Z061,-12,1,-12', str_replace('"', '', $csv));

        $line->update(['units_per_count' => -11, 'total_units' => -11]);
        $detail->update(['total_units' => 1251]); // Matching aggregate alone cannot approve incorrect units.
        $review = app(BillingReductionReview::class)->forMonth($this->facility->id, '2026-12', 'houday');
        $decision = app(BillingReductionReview::class)->decision($detail->fresh(), $review);
        $this->assertSame('reduction_claim_unmatched', $decision['blocking']);
        $this->assertSame(['units_if_recalculated' => -12,
            'saved_rows' => [['units' => -11, 'count' => 1, 'total' => -11]], 'wrong_master' => false],
            $decision['missing']['2026-12']['monthly_lines']['63Z061']);
    }

    public function test_monthly_reduction_shows_candidates_records_authority_answer_and_invalidates_stale_units(): void
    {
        $this->monthlyReductionEvidence(['bcp', 'publication']);
        $this->createUsageRecord('2026-12-04');
        $this->createUsageRecord('2026-12-05');
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空算定担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $service = app(BillingMonthlyReduction::class);
        $reviewer = app(BillingReductionReview::class);
        $overview = fn () => $reviewer->forMonth($this->facility->id, '2026-12', 'houday');
        $calculate = fn () => $this->service()->calculateMonthlyBilling($this->facility->id, '2026-12');
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $pending = $service->assess($detail, $overview());
        $this->assertSame('ambiguous', $pending['state']);
        $this->assertGreaterThan(1, count($pending['candidates']));
        $this->assertSame(['min' => 60, 'max' => 60], $pending['differences']['63Z081']);
        $this->assertSame(['min' => 11, 'max' => 12], $pending['differences']['63Z061']);
        $query = '/billing/reductions?month=2026-12&service_type=houday&child_id='.$this->child->id;
        $this->get($query)->assertInertia(fn ($page) => $page->component('Billing/ReductionReview')
            ->where('status.monthly.state', 'ambiguous')->where('status.monthly.base_impact', null)->where('monthlyOpen.0.id', $this->child->id));
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();
        $this->assertSame(0, $detail->billingDetailLines()->whereIn('service_code', ['63Z061', '63Z081'])->count());

        $data = ['month' => '2026-12', 'service_type' => 'houday', 'child_id' => $this->child->id,
            'basis' => $pending['basis'], 'revision' => 0, 'authority' => 'nhif',
            'answer_date' => '2027-01-12', 'answered_by' => '架空県国保連 請求担当',
            'reference' => '架空照会票2027年1月12日 2ページ',
            'reason' => '架空の回答で対象の基本報酬と適用順、各コードへの記載単位数を確認。',
            'amounts' => ['63Z061' => 11, '63Z081' => 60]];
        $path = route('billing.reductions.monthly-resolution');
        $this->postJson($path, ['amounts' => ['63Z061' => 11]] + $data)->assertUnprocessable()->assertJsonValidationErrors('amounts');
        $this->postJson($path, $data)->assertRedirect();
        $this->postJson($path, $data)->assertUnprocessable()->assertJsonValidationErrors('monthly_basis');
        $this->assertDatabaseCount('billing_monthly_reduction_resolutions', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'billing.monthly_reduction_resolved']);
        $this->assertStringNotContainsString('架空県国保連', BillingMonthlyReductionResolution::sole()->getRawOriginal('evidence'));
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable(); // Recorded, awaiting recalculation.
        $this->get($query)->assertInertia(fn ($page) => $page
            ->where('monthlyOpen.0.id', $this->child->id)->where('monthlyOpen.0.state', 'recalculate')
            ->where('status.decision.missing.2026-12.monthly_lines.63Z061.units_if_recalculated', -11)
            ->where('status.decision.missing.2026-12.monthly_lines.63Z061.saved_rows', []));
        $this->get(route('billing.board.preflight', ['month' => '2026-12', 'child_id' => $this->child->id]))
            ->assertInertia(fn ($page) => $page->where('selected.monthly', fn ($findings) => $findings->contains(fn ($finding) =>
                $finding['level'] === 'blocked'
                && $finding['message'] === '2026-12の保存済み明細が確認済みの月単位減算と一致していません。'
                && $finding['href'] === route('billing.workflow.index', ['month' => '2026-12', 'child_id' => $this->child->id]))));

        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $this->assertSame(1137, (int) $detail->total_units);
        $this->assertSame('manual', $service->assess($detail, $overview())['state']);
        $this->get($query)->assertInertia(fn ($page) => $page->where('status.monthly.state', 'manual')
            ->where('status.monthly.base_impact', ['before_yen' => 12080, 'after_yen' => 11370, 'difference_yen' => 710])
            ->where('status.monthly_history.0.answer_date', '2027-01-12')->where('status.monthly_history.0.current', true)
            ->has('monthlyOpen', 0));
        app(BillingCompletenessGuard::class)->assertPeriod($period);

        $source = BillingReductionEvidence::where('facility_id', $this->facility->id)->where('kind', 'bcp')->sole();
        $source->update(['evidence' => array_replace($source->evidence, ['reference' => '更新された架空資料'])]);
        $this->assertTrue($service->assess($detail, $overview())['stale']);
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();

        $period->update(['status' => 'confirmed']);
        $detail->update(['status' => 'confirmed']);
        $this->postJson($path, $data)->assertStatus(423);
        app(BillingCompletenessGuard::class)->assertPeriod($period);
        $this->assertSame(1137, (int) $detail->fresh()->total_units);
        $this->get($query)->assertInertia(fn ($page) => $page->where('status.editable', false)
            ->where('status.monthly_history.0.used_at_confirmation', false));
    }

    public function test_monthly_reduction_overlapping_a_daily_reduction_requires_an_authority_answer(): void
    {
        $this->monthlyReductionEvidence(['bcp', 'plan']);
        $this->createCode('63X001', 423, 'base', ['billing_reduction' => [
            'ordinary_code' => '631000', 'rates' => ['plan' => 70], 'reference' => '架空のコードマスター',
        ]]);
        $date = '2026-12-04';
        $month = '2026-12';
        $type = 'houday';
        $this->createUsageRecord($date);
        $other = Child::create(['facility_id' => $this->facility->id, 'name' => '架空併利用児童', 'contract_status' => 'active']);
        $other->supportPlans()->create(['plan_date' => '2026-04-01', 'planned_duration_minutes' => 120]);
        $other->recipientCertificates()->create([
            'certificate_number' => '1234567891', 'status' => 'active', 'valid_from' => '2026-04-01',
            'monthly_limit' => 23, 'copayment_rate' => 10, 'copayment_cap_monthly' => 4600, 'service_type' => $type,
        ]);
        nhifClaimBasisFixture($other, '2026-04-01');
        BillingReductionEvidence::create(['facility_id' => $this->facility->id, 'service_type' => $type,
            'review_month' => $month, 'kind' => 'plan', 'scope_id' => $other->id,
            'evidence' => ['state' => 'compliant', 'reference' => '架空確認資料']]);
        $this->createUsageRecord($date, child: $other);
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空算定担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);

        $calculate = fn () => $this->service()->calculateMonthlyBilling($this->facility->id, $month);
        $period = $calculate();
        $detail = $period->billingDetails()->where('child_id', $this->child->id)->sole();
        $reviewer = app(BillingReductionReview::class);
        $review = $reviewer->forMonth($this->facility->id, $month, $type);
        $monthly = app(BillingMonthlyReduction::class);
        $plan = $monthly->assess($detail, $review);
        $code = '63Z061';
        $this->assertSame('ambiguous', $plan['state']);
        $this->assertSame(['daily_overlap'], $plan['uncertainty']);
        $this->assertSame(['min' => 4, 'max' => 4], $plan['differences'][$code]);
        $this->assertSame('631000', $plan['days'][0]['ordinary_code']);
        $this->assertSame('63X001', $plan['days'][0]['code']);
        $this->assertFalse($detail->billingDetailLines()->where('service_code', $code)->exists());
        $otherDetail = $period->billingDetails()->where('child_id', $other->id)->sole();
        $this->assertSame('automatic', $monthly->assess($otherDetail, $review)['state']);
        $this->assertSame(-6, (int) $otherDetail->billingDetailLines()->where('service_code', $code)->sole()->total_units);
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();
        $this->get(route('billing.reductions.index', ['month' => $month, 'service_type' => $type, 'child_id' => $this->child->id]))
            ->assertInertia(fn ($page) => $page->has('monthlyOpen', 1)
                ->where('status.monthly.uncertainty.0', 'daily_overlap')
                ->where('status.monthly.days.0.ordinary_code', '631000'));

        $this->postJson(route('billing.reductions.monthly-resolution'), [
            'month' => $month, 'service_type' => $type, 'child_id' => $this->child->id, 'basis' => $plan['basis'], 'revision' => 0,
            'authority' => 'nhif', 'answer_date' => '2027-01-12', 'answered_by' => '架空県国保連',
            'reference' => '架空照会票 令和9年1月12日', 'reason' => '架空の回答で明細に記載する単位数を確認しました。',
            'amounts' => [$code => 4],
        ])->assertRedirect();
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();
        $period = $calculate();
        $detail = $period->billingDetails()->where('child_id', $this->child->id)->sole();
        $this->assertSame(-4, (int) $detail->billingDetailLines()->where('service_code', $code)->sole()->total_units);
        $this->patchJson(route('billing.confirm', $period))->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_monthly_reduction_zero_units_require_explicit_official_line_treatment(): void
    {
        $this->monthlyReductionEvidence(['bcp']);
        ServiceCodeMaster::where('service_code', '631000')->sole()->update(['unit_count' => 40]);
        $this->createUsageRecord('2026-12-04');
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空算定担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $reviewer = app(BillingReductionReview::class);
        $monthly = app(BillingMonthlyReduction::class);
        $calculate = fn () => $this->service()->calculateMonthlyBilling($this->facility->id, '2026-12');
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $review = $reviewer->forMonth($this->facility->id, '2026-12', 'houday');
        $pending = $monthly->assess($detail, $review);
        $code = '63Z061';
        $this->assertSame(['zero_line'], $pending['uncertainty']);
        $this->assertSame([$code => 0], $pending['candidates'][0]['amounts']);
        $path = route('billing.reductions.monthly-resolution');
        $answer = ['authority' => 'nhif', 'answer_date' => '2027-01-12', 'answered_by' => '架空県国保連',
            'reference' => '架空照会票 第1版', 'reason' => '架空の回答で0単位と請求明細の記載方法を確認しました。',
            'amounts' => [$code => 0]];
        $data = ['month' => '2026-12', 'service_type' => 'houday', 'child_id' => $this->child->id,
            'basis' => $pending['basis'], 'revision' => 0] + $answer;
        $this->postJson($path, $data)->assertUnprocessable()->assertJsonValidationErrors('zero_line_actions');
        $this->postJson($path, ['zero_line_actions' => ['63Z031' => 'omit']] + $data)
            ->assertUnprocessable()->assertJsonValidationErrors('zero_line_actions');

        $legacy = BillingMonthlyReductionResolution::create([
            'facility_id' => $this->facility->id, 'year_month' => '2026-12', 'child_id' => $this->child->id,
            'service_type' => 'houday', 'actor_id' => $user->id, 'basis_hash' => $pending['basis'],
            'evidence' => $answer + ['reviewer' => $user->name],
        ]);
        $this->assertContains('zero_line_unrecorded', $monthly->assess($detail, $review)['uncertainty']);
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();
        $this->postJson($path, ['revision' => $legacy->id, 'zero_line_actions' => [$code => 'include']] + $data)->assertRedirect();
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();

        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $line = $detail->billingDetailLines()->where('service_code', $code)->sole();
        $this->assertSame([1, 0, 0], [(int) $line->count, (int) $line->units_per_count, (int) $line->total_units]);
        $this->assertSame(40, (int) $detail->total_units);
        app(BillingCompletenessGuard::class)->assertPeriod($period);
        Storage::fake('local');
        $csv = function (BillingPeriod $billingPeriod): string {
            $filename = app(NhifCsvExportService::class)->generateBillingCsv($billingPeriod);
            return str_replace('"', '', mb_convert_encoding(Storage::disk('local')->get($filename), 'UTF-8', 'SJIS-win'));
        };
        $this->assertStringContainsString("$code,0,1,0", $csv($period));

        $this->postJson($path, ['revision' => $monthly->history($detail)->firstOrFail()->id,
            'zero_line_actions' => [$code => 'omit']] + $data)->assertRedirect();
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();
        $this->get(route('billing.reductions.index', ['month' => '2026-12', 'service_type' => 'houday', 'child_id' => $this->child->id]))
            ->assertInertia(fn ($page) => $page->where('monthlyOpen.0.state', 'recalculate')
                ->where('status.decision.missing.2026-12.monthly_lines.63Z061.units_if_recalculated', null)
                ->where('status.decision.missing.2026-12.monthly_lines.63Z061.saved_rows.0.total', 0));
        $period = $calculate();
        $this->assertFalse($period->billingDetails()->sole()->billingDetailLines()->where('service_code', $code)->exists());
        $this->assertStringNotContainsString($code, $csv($period));
        app(BillingCompletenessGuard::class)->assertPeriod($period);
        $this->assertDatabaseCount('billing_monthly_reduction_resolutions', 3);

        $preflight = app(BillingPreflight::class);
        $preflightRow = fn () => $preflight->assess($this->facility, '2026-12', [$this->child->id])->get($this->child->id);
        $reviewPath = route('billing.board.preflight.record', $this->child);
        $recordReview = fn (array $row) => $this->postJson($reviewPath, ['month' => '2026-12', 'basis' => $row['basis']]);
        $before = $preflightRow();
        $recordReview($before)->assertRedirect();
        $this->postJson($path, ['revision' => $before['monthly_reduction']['resolution_id'],
            'reference' => '架空照会票 第2版', 'zero_line_actions' => [$code => 'omit']] + $data)->assertRedirect();
        $after = $preflightRow();
        $this->assertSame($before['checks'], $after['checks']);
        $recordReview($before)->assertUnprocessable()->assertJsonValidationErrors('preflight');

        $this->patchJson(route('billing.confirm', $period))->assertRedirect()->assertSessionHasNoErrors();
        $history = BillingPreflightRecord::orderBy('id')->get()->keyBy('kind');
        $this->assertSame($before['monthly_reduction'], $history['review']->result['monthly_reduction']);
        $this->assertSame($after['monthly_reduction'], $history['finalize']->result['monthly_reduction']);
        $this->assertNotSame($history['review']->basis_hash, $history['finalize']->basis_hash);
        $this->assertStringNotContainsString($code, $history['finalize']->getRawOriginal('result'));
        $reductionUrl = route('billing.reductions.index', ['month' => '2026-12', 'child_id' => $this->child->id, 'service_type' => 'houday']);
        $answerId = $after['monthly_reduction']['resolution_id'];
        $this->get($reductionUrl)->assertInertia(fn ($page) => $page->where('status.editable', false)
            ->where('status.monthly_history.0.id', $answerId)
            ->where('status.monthly_history.0.used_at_confirmation', true)
            ->where('status.monthly_history.0.reference', '架空照会票 第2版')
            ->where('status.monthly_history.1.used_at_confirmation', false));
        $this->get(route('billing.board.preflight', ['month' => '2026-12', 'child_id' => $this->child->id]))
            ->assertInertia(fn ($page) => $page->where('selected.past', true)
                ->where('selected.history.0.kind', 'finalize')
                ->where('selected.history.0.monthly_reduction.status', '照会回答を適用')
                ->where('selected.history.0.monthly_reduction.answer_href', $reductionUrl.'#monthly-answer-'.$answerId)
                ->where('selected.history.1.monthly_reduction.answer_href', null)
                ->where('selected.history.0.monthly_reduction.rows.0.code', $code)
                ->where('selected.history.0.monthly_reduction.rows.0.zero_line_action', '明細行を省略する'));
    }

    public function test_new_designation_requires_office_and_child_evidence_and_verified_z006_units(): void
    {
        $this->monthlyReductionEvidence([]);
        $this->facility->update(['designated_date' => null]);
        $sensory = $this->createCode('635705', 100, 'addition', [], enable: true);
        $this->createUsageRecord('2026-12-04');
        $this->createUsageRecord('2026-12-05');
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $master=ServiceCodeMaster::where('service_code','635705')->sole();
        foreach (UsageRecord::where('child_id',$this->child->id)->get() as $visit) {
            $support=\App\Models\SupportRecord::create(['usage_record_id'=>$visit->id,'child_id'=>$visit->child_id,'date'=>$visit->date,'staff_id'=>$user->staff->id,'care_note'=>'架空の意思疎通支援実施記録']);
            \Illuminate\Support\Facades\DB::table('nhif_daily_reviews')->insert(['support_record_id'=>$support->id,'service_code_master_id'=>$master->id,
                'reviewer_id'=>$user->id,'evidence'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode([
                    'basis'=>\App\Services\Billing\Nhif\DailyAdditionEvidence::basis($support->fresh(),$visit,$master),'eligibility_checked'=>true,
                    'communication_support_full_session'=>true,'specialist_checked'=>true,'reference'=>'架空の原簿']))]);
        }
        $calculate = fn () => $this->service()->calculateMonthlyBilling($this->facility->id, '2026-12');
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $type = 'houday';
        $month = '2026-12';
        $child = $this->child->id;
        $designation = app(BillingNewDesignationRate::class);
        $reviewer = app(BillingReductionReview::class);
        $review = fn () => $reviewer->forMonth($this->facility->id, $month, $type);
        $monthly = app(BillingMonthlyReduction::class);
        $this->assertSame('reduction_new_designation_unverified', $reviewer->decision($detail, $review())['blocking']);
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();
        $common = ['month' => $month, 'service_type' => $type, 'child_id' => $child,
            'reference' => '架空の指定通知と事業所台帳', 'reason' => '架空事業所と架空児童の配慮措置を資料で照合しました。'];
        $office = ['revision' => $designation->office($this->facility->id, $type, $month)['revision'],
            'designated_on' => '2026-06-01', 'opened_on' => '2026-06-10', 'exception' => 'none'] + $common;
        $officePath = route('billing.reductions.new-designation-office');
        $this->postJson($officePath, ['opened_on' => '2027-01-01'] + $office)->assertUnprocessable();
        $this->postJson($officePath, ['exception' => 'region'] + $office)->assertRedirect();
        $this->assertSame('excluded', $designation->assess($detail)['state']);
        $this->assertNull($reviewer->decision($detail, $review())['blocking']);
        $this->postJson($officePath, $office)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $office['revision'] = $designation->office($this->facility->id, $type, $month)['revision'];
        $this->postJson($officePath, ['reference' => '架空の事業所台帳・改訂版'] + $office)->assertRedirect();
        $this->assertSame('unverified', $designation->office($this->facility->id, 'jidou', $month)['state']);
        $status = $designation->assess($detail);
        $this->assertSame('child_unverified', $status['state']);
        $this->assertSame('reduction_new_designation_unverified', $reviewer->decision($detail, $review())['blocking']);

        $path = route('billing.reductions.new-designation-rate');
        $evidence = ['basis' => $status['basis'], 'revision' => $status['revision'], 'exception' => 'sensory', 'claim_code' => '635705'] + $common;
        $this->postJson($path, ['claim_code' => '631000'] + $evidence)->assertUnprocessable()->assertJsonValidationErrors('claim_code');
        $this->postJson($path, ['exception' => 'none', 'claim_code' => null] + $evidence)->assertUnprocessable()->assertJsonValidationErrors('claim_code');
        $this->postJson($path, $evidence)->assertRedirect();
        $this->assertSame('excluded', $designation->assess($detail)['state']);
        FacilityServiceSetting::where('service_code_master_id', $sensory->id)->sole()->update(['is_enabled' => false]);
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $status = $designation->assess($detail);
        $this->assertSame('child_unverified', $status['state']);
        $this->postJson($path, $evidence)->assertUnprocessable()->assertJsonValidationErrors('basis');
        $proof = ['basis' => $status['basis'], 'revision' => $status['revision'], 'exception' => 'none'] + $common;
        $this->postJson($path, $proof)->assertRedirect();
        $childUrl = route('billing.reductions.index', ['month' => $month, 'service_type' => $type, 'child_id' => $child]);
        $this->get($childUrl)->assertInertia(fn ($page) => $page
            ->has('designationHistory.office', 2)->has('designationHistory.child', 2)
            ->where('designationHistory.office.0.fact.reference', '架空の事業所台帳・改訂版')
            ->where('designationHistory.office.1.fact.exception', 'region')
            ->where('designationHistory.child.0.fact.exception', 'none')
            ->where('designationHistory.child.1.fact.claim_code', '635705')
            ->missing('designationHistory.child.1.fact.basis'));
        $this->assertSame([], $designation->history($this->facility->id, 'jidou', $month, 0));
        $this->assertSame([], $designation->history($this->facility->id, $type, '2026-11', $child));
        $foreign = Facility::create(['name' => '架空の別施設']);
        $this->assertSame([], $designation->history($foreign->id, $type, $month, $child));
        $plan = $monthly->assess($detail, $review());
        $this->assertSame('ambiguous', $plan['state']);
        $this->assertSame(1.8, $plan['codes']['63Z006']['percent']);
        $this->assertContains('designation_units', $plan['uncertainty']);
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();

        $this->postJson(route('billing.reductions.monthly-resolution'), [
            'basis' => $plan['basis'], 'revision' => $plan['revision'], 'authority' => 'nhif', 'answer_date' => '2027-01-12',
            'answered_by' => '架空県国保連', 'amounts' => ['63Z006' => 22],
        ] + $common)->assertRedirect();
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $this->assertSame(1186, (int) $detail->total_units);
        $line = $detail->billingDetailLines()->where('service_code', '63Z006')->sole();
        $this->assertSame([1, -22, -22], [(int) $line->count, (int) $line->units_per_count, (int) $line->total_units]);
        $this->assertSame('manual', $monthly->assess($detail, $review())['state']);
        app(BillingCompletenessGuard::class)->assertPeriod($period);
        Storage::fake('local');
        $file = app(NhifCsvExportService::class)->generateBillingCsv($period);
        $csv = mb_convert_encoding(Storage::disk('local')->get($file), 'UTF-8', 'SJIS-win');
        $this->assertStringContainsString('63Z006,-22,1,-22', str_replace('"', '', $csv));
        $this->patchJson(route('billing.confirm', $period))->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($path, $evidence)->assertStatus(423);
        $this->postJson($officePath, $office)->assertStatus(423);
        $this->assertDatabaseCount('billing_new_designation_records', 4);
        $this->assertCount(4, AuditLog::where('action', 'billing.new_designation_rate_reviewed')
            ->where('auditable_type', BillingNewDesignationRecord::class)->get());
    }

    public function test_preflight_retains_the_new_designation_exclusion_used_at_confirmation(): void
    {
        $this->monthlyReductionEvidence([]);
        $this->facility->update(['designated_date' => null]);
        $this->createCode('635705', 100, 'addition', [], enable: true);
        $this->createUsageRecord('2026-12-04');
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $master=ServiceCodeMaster::where('service_code','635705')->sole();
        foreach (UsageRecord::where('child_id',$this->child->id)->get() as $visit) {
            $support=\App\Models\SupportRecord::create(['usage_record_id'=>$visit->id,'child_id'=>$visit->child_id,'date'=>$visit->date,'staff_id'=>$user->staff->id,'care_note'=>'架空の意思疎通支援実施記録']);
            \Illuminate\Support\Facades\DB::table('nhif_daily_reviews')->insert(['support_record_id'=>$support->id,'service_code_master_id'=>$master->id,
                'reviewer_id'=>$user->id,'evidence'=>\Illuminate\Support\Facades\Crypt::encryptString(json_encode([
                    'basis'=>\App\Services\Billing\Nhif\DailyAdditionEvidence::basis($support->fresh(),$visit,$master),'eligibility_checked'=>true,
                    'communication_support_full_session'=>true,'specialist_checked'=>true,'reference'=>'架空の原簿']))]);
        }
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, '2026-12');
        $detail = $period->billingDetails()->sole();
        $designation = app(BillingNewDesignationRate::class);
        $preflight = app(BillingPreflight::class);
        $month = '2026-12';
        $child = $this->child->id;
        $common = ['month' => $month, 'child_id' => $child, 'service_type' => 'houday',
            'reason' => '架空事業所の台帳と児童の請求明細を確認しました。'];
        $office = $designation->office($this->facility->id, 'houday', $month);
        $this->postJson(route('billing.reductions.new-designation-office'), [
            'revision' => $office['revision'], 'designated_on' => '2026-06-01', 'opened_on' => '2026-06-10',
            'exception' => 'none', 'reference' => '架空事業所台帳',
        ] + $common)->assertRedirect();
        $record = function (string $reference) use ($designation, $detail, $common) {
            $decision = $designation->assess($detail);
            $this->postJson(route('billing.reductions.new-designation-rate'), [
                'basis' => $decision['basis'], 'revision' => $decision['revision'],
                'exception' => 'sensory', 'claim_code' => '635705', 'reference' => $reference,
            ] + $common)->assertRedirect();
        };
        $read = fn () => $preflight->assess($this->facility, $month, [$child])->get($child);
        $record('架空児童明細・初版');
        $first = $read();
        $this->assertNull($first['monthly_reduction']);
        $review = ['month' => $month, 'basis' => $first['basis']];
        $reviewUrl = route('billing.board.preflight.record', $child);
        $this->postJson($reviewUrl, $review)->assertRedirect();
        $record('架空児童明細・改訂版');
        $current = $read();
        $this->assertSame($first['checks'], $current['checks']);
        $this->postJson($reviewUrl, $review)->assertUnprocessable()->assertJsonValidationErrors('preflight');

        $this->patchJson(route('billing.confirm', $period))->assertRedirect()->assertSessionHasNoErrors();
        $history = BillingPreflightRecord::orderBy('id')->get()->keyBy('kind');
        $this->assertSame($first['new_designation'], $history['review']->result['new_designation']);
        $this->assertSame($current['new_designation'], $history['finalize']->result['new_designation']);
        $this->assertStringNotContainsString('635705', $history['finalize']->getRawOriginal('result'));
        $this->assertFalse($detail->billingDetailLines()->where('service_code', '63Z006')->exists());
        $this->get(route('billing.board.preflight', ['month' => $month, 'child_id' => $child]))
            ->assertInertia(fn ($page) => $page->where('selected.past', true)
                ->where('selected.history.0.new_designation.status', '適用対象外')
                ->where('selected.history.0.new_designation.evidence.office.reference', '架空事業所台帳')
                ->where('selected.history.0.new_designation.evidence.child.reference', '架空児童明細・改訂版')
                ->where('selected.history.0.new_designation.evidence.child.claim_code', '635705')
                ->missing('selected.history.0.new_designation.evidence.child.basis')
                ->missing('selected.history.0.new_designation.office_revision')
                ->where('selected.history.1.new_designation.evidence.child.reference', '架空児童明細・初版'));
    }

    public function test_new_designation_medical_exception_requires_an_official_billed_base_code(): void
    {
        foreach ([
            ['61D001', 'jidou', true], ['61DE51', 'jidou', true], ['61PY31', 'jidou', true],
            ['61D757', 'jidou', false], ['61DC99', 'houday', false], ['61C9ZZ', 'jidou', false],
            ['63G301', 'houday', true], ['63L365', 'houday', true], ['63P655', 'houday', true],
            ['63H574', 'houday', false], ['63M000', 'houday', false], ['636241', 'houday', false],
        ] as [$code, $type, $expected]) {
            $this->assertSame($expected, BillingMedicalCareBaseCode::matches($code, '2026-12', $type), $code);
        }
        $this->assertFalse(BillingMedicalCareBaseCode::matches('63G301', '2026-05', 'houday'));
        $this->assertFalse(BillingMedicalCareBaseCode::matches('63G301', '2027-04', 'houday'));

        $this->monthlyReductionEvidence([]);
        $this->facility->update(['designated_date' => null]);
        $this->createUsageRecord('2026-12-04');
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, '2026-12');
        $detail = $period->billingDetails()->sole();
        $designation = app(BillingNewDesignationRate::class);
        $key = ['facility_id' => $this->facility->id, 'service_type' => 'houday', 'review_month' => '2026-12',
            'kind' => BillingNewDesignationRate::KIND];
        BillingReductionEvidence::create($key + ['scope_id' => 0, 'evidence' => [
            'designated_on' => '2026-06-01', 'opened_on' => '2026-06-10', 'exception' => 'none',
        ]]);
        $status = $designation->assess($detail);
        $path = route('billing.reductions.new-designation-rate');
        $common = ['month' => '2026-12', 'service_type' => 'houday', 'child_id' => $this->child->id,
            'reference' => '架空の算定記録', 'reason' => '当月の基本報酬のコードを架空の資料と照合しました。'];
        $ordinary = ['basis' => $status['basis'], 'revision' => $status['revision'], 'exception' => 'medical', 'claim_code' => '631000'];
        $this->postJson($path, $ordinary + $common)->assertUnprocessable()->assertJsonValidationErrors('claim_code');
        $legacy = BillingReductionEvidence::create($key + ['scope_id' => $this->child->id, 'evidence' => $ordinary]);
        $this->assertSame('child_unverified', $designation->assess($detail)['state']);
        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable();

        // Replace the synthetic daily line with a combined medical-care base code from the official table.
        $master = $this->createCode('63L365', 1814, 'base', []);
        $detail->dailyServiceRecords()->sole()->update(['service_code' => $master->service_code, 'service_code_master_id' => $master->id, 'units' => 1814]);
        $status = $designation->assess($detail);
        $this->assertSame(['63L365'], $status['eligible_codes']['medical']);
        $proof = ['basis' => $status['basis'], 'revision' => $status['revision'], 'exception' => 'medical', 'claim_code' => '63L365'];
        $this->postJson($path, ['exception' => 'none', 'claim_code' => null] + $proof + $common)
            ->assertUnprocessable()->assertJsonValidationErrors('claim_code');
        $this->postJson($path, $proof + $common)->assertRedirect();
        $this->assertSame('63L365', $legacy->fresh()->evidence['claim_code']);
        $this->assertSame('excluded', $designation->assess($detail)['state']);
        $versions = BillingNewDesignationRecord::where('scope_id', $this->child->id)->orderBy('id')->get();
        $this->assertCount(2, $versions);
        $this->assertNull($versions[0]->actor_id);
        $this->assertSame('631000', $versions[0]->evidence['claim_code']);
        $this->assertSame($user->id, $versions[1]->actor_id);
        $this->assertStringNotContainsString('架空の算定記録', $versions[1]->getRawOriginal('evidence'));
        $this->assertDatabaseMissing('audit_logs', ['auditable_type' => BillingReductionEvidence::class,
            'auditable_id' => $legacy->id, 'action' => 'updated']);
        $this->expectException(\LogicException::class);
        $versions[0]->update(['evidence' => ['reference' => '改ざん試験']]);
    }

    public function test_reduction_evidence_updates_keep_previous_values_encrypted_in_the_audit_log(): void
    {
        $record = BillingReductionEvidence::create(['facility_id' => $this->facility->id, 'service_type' => 'houday',
            'review_month' => '2026-12', 'kind' => 'bcp', 'scope_id' => 0,
            'evidence' => ['reference' => '架空資料・以前の根拠']]);
        $before = $record->getRawOriginal('evidence');
        $record->update(['evidence' => ['reference' => '架空資料・変更後の根拠']]);
        $audit = AuditLog::where(['auditable_type' => BillingReductionEvidence::class, 'auditable_id' => $record->id,
            'action' => 'updated'])->sole();
        $this->assertSame($before, $audit->old_values['evidence']);
        $this->assertSame($record->getRawOriginal('evidence'), $audit->new_values['evidence']);
        $this->assertStringNotContainsString('以前の根拠', $audit->getRawOriginal('old_values'));
    }

    private function monthlyReductionEvidence(array $active): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2027-01-15 12:00', 'Asia/Tokyo'));
        $this->facility->update(['designated_date' => '2020-04-01']);
        config(['billing_workflow.required' => false]);
        $keys = ['facility_id' => $this->facility->id, 'service_type' => 'houday'];
        foreach (['2026-09', '2026-10', '2026-11', '2026-12'] as $month) {
            BillingReductionEvidence::create($keys + ['review_month' => $month, 'kind' => 'scope', 'scope_id' => 0,
                'evidence' => ['designation' => 'standard', 'units' => 1, 'capacity' => 10, 'complete' => true, 'open_days' => 2]]);
        }
        foreach (array_diff(array_keys(BillingReductionRules::LABELS), ['capacity']) as $kind) {
            BillingReductionEvidence::create($keys + ['review_month' => '2026-12', 'kind' => $kind, 'scope_id' => $kind === 'plan' ? $this->child->id : 0,
                'evidence' => ['state' => in_array($kind, $active, true) ? 'deficient' : 'compliant',
                    'first_month' => '2026-11', 'reference' => '架空確認資料']]);
        }
    }

    public function test_professional_support_counts_only_verified_dates_and_requires_manual_selection_over_the_limit(): void
    {
        $code = $this->createCode('639901', 150, 'addition', [], enable: true);
        $code->update(['service_name' => '放デイ専門的支援実施加算']);
        $old = $this->createCode('636500', 187, 'addition', ['requires_qualification' => 'specialist'], enable: true);
        $old->update(['service_name' => '専門的支援加算']);
        $user = \App\Models\User::factory()->create();
        $staff = \App\Models\Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空PT', 'role' => 'admin', 'is_active' => true]);
        $staff->qualifications()->create(['qualification' => 'pt']);
        $this->actingAs($user);
        $context = ['month' => self::YEAR_MONTH, 'child_id' => $this->child->id];
        $qualification = ['staff_id' => $staff->id, 'qualification' => 'pt', 'qualification_reference' => '架空資格台帳', 'five_years_verified' => false];
        $this->postJson('/billing/professional-support/plans', $context + $qualification + [
            'support_plan_id' => $this->child->supportPlans()->sole()->id, 'valid_from' => '2026-05-01', 'valid_to' => '2026-05-31',
            'authored_on' => '2026-04-20', 'explained_on' => '2026-04-21', 'consented_on' => '2026-04-22',
            'domains' => ['motor'], 'content' => '架空の評価・目標・支援',
        ])->assertRedirect();
        $plan = \App\Models\ProfessionalSupportPlan::sole();
        $this->assertStringNotContainsString('架空の評価', $plan->getRawOriginal('evidence'));
        $this->postJson('/billing/professional-support/month', $context + ['planned_days' => 3])->assertRedirect();
        $otherFacility = Facility::create(['name' => '架空別施設']);
        $otherChild = Child::create(['facility_id' => $otherFacility->id, 'name' => '架空別施設児童', 'contract_status' => 'active']);
        $this->postJson('/billing/professional-support/month', ['child_id' => $otherChild->id] + $context + ['planned_days' => 3])->assertNotFound();
        $dates = ['2026-05-07', '2026-05-08', '2026-05-11'];
        $values = [];
        foreach ($dates as $date) {
            $usage = $this->createUsageRecord($date);
            $usage->update(['check_in_time' => '14:00', 'check_out_time' => '17:00']);
            $support = \App\Models\SupportRecord::create(['child_id' => $this->child->id, 'usage_record_id' => $usage->id, 'staff_id' => $staff->id, 'date' => $date]);
            $values[$date] = $context + $qualification + [
                'usage_record_id' => $usage->id, 'support_record_id' => $support->id, 'professional_support_plan_id' => $plan->id,
                'start' => '14:05', 'end' => '14:35', 'content' => '架空の実施内容', 'delivery' => 'individual', 'group_verified' => false,
            ];
            $this->postJson('/billing/professional-support/sessions', $values[$date] + ['claim_choice' => 'auto'])->assertRedirect();
        }

        $billing = app(\App\Services\Billing\ProfessionalSupportBilling::class);
        $review = fn () => $billing->assessMonth($this->facility->id, self::YEAR_MONTH, $this->child->id);
        $this->assertSame(array_fill_keys($dates, 'selection'), $review()['issues']);
        $this->assertSame([], $review()['charges']);
        foreach ($dates as $date) {
            $this->postJson('/billing/professional-support/sessions', $values[$date] + ['claim_choice' => 'include'])->assertRedirect();
        }
        $this->assertSame(array_fill_keys($dates, 'over_limit'), $review()['issues']);
        $this->assertSame([], $review()['charges']);
        $staff->qualifications()->create(['qualification' => 'hoikushi']);
        $this->postJson('/billing/professional-support/sessions', ['qualification' => 'hoikushi'] + $values[$dates[2]] + ['claim_choice' => 'include'])
            ->assertUnprocessable()->assertJsonValidationErrors('qualification');
        $this->postJson('/billing/professional-support/sessions', ['end' => '14:34'] + $values[$dates[2]] + ['claim_choice' => 'include'])->assertRedirect();
        $this->assertSame('duration', $review()['issues'][$dates[2]]);
        $this->postJson('/billing/professional-support/sessions', ['delivery' => 'small_group'] + $values[$dates[2]] + ['claim_choice' => 'include'])->assertRedirect();
        $this->assertSame('group', $review()['issues'][$dates[2]]);
        $plan->update(['valid_to' => $dates[1]]);
        $this->assertSame('plan', $review()['issues'][$dates[2]]);
        $plan->update(['valid_to' => '2026-05-31']);
        foreach ($dates as $index => $date) {
            $this->postJson('/billing/professional-support/sessions', $values[$date] + ['claim_choice' => $index === 0 ? 'exclude' : 'include'])->assertRedirect();
        }
        $this->assertSame([$values[$dates[1]]['usage_record_id'], $values[$dates[2]]['usage_record_id']], array_keys($review()['charges']));
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails()->sole();
        $this->assertSame(['2026-05-08', '2026-05-11'], $detail->dailyServiceRecords()->where('service_code_master_id', $code->id)
            ->with('usageRecord')->get()->map(fn ($line) => $line->usageRecord->date->toDateString())->all());
        $this->assertSame(2, $detail->dailyServiceRecords()->where('service_code_master_id', $code->id)->count());
        $this->assertSame(0, $detail->dailyServiceRecords()->where('service_code_master_id', $old->id)->count());
        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertDetail($detail);

        $line = $detail->billingDetailLines()->where('service_code_master_id', $code->id)->sole();
        $line->update(['units_per_count' => 149]);
        $this->assertSame([self::YEAR_MONTH => 'unmatched_aggregate'], $billing->differences($detail, $review()['charges']));
        $line->update(['units_per_count' => 150, 'service_code' => '999999']);
        $this->assertSame([self::YEAR_MONTH => 'unmatched_aggregate'], $billing->differences($detail, $review()['charges']));
        $this->get(route('billing.professional-support.index', $context))
            ->assertInertia(fn ($page) => $page->where('data.differences.'.self::YEAR_MONTH, 'unmatched_aggregate'));
        $this->get(route('billing.board.preflight', $context))->assertInertia(fn ($page) => $page
            ->where('selected.monthly', fn ($findings) => $findings->contains(fn ($finding) =>
                $finding['area'] === '専門的支援実施加算' && $finding['level'] === 'blocked'
                && $finding['message'] === '提出明細の加算コード・単位数・回数が日別の算定記録と一致しません。')));
        try {
            app(BillingCompletenessGuard::class)->assertDetail($detail);
            $this->fail('Invalid professional support aggregate code should block confirmation.');
        } catch (\App\Exceptions\BillingIssueException $error) {
            $this->assertSame('professional_support_claim_mismatch', $error->issueCode);
        }
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails()->sole();
        $this->assertSame([], $billing->differences($detail, $review()['charges']));

        $missed = $detail->dailyServiceRecords()->where('service_code_master_id', $code->id)->where('usage_record_id', $values[$dates[2]]['usage_record_id'])->sole();
        $missed->delete();
        $this->assertSame('missing_claim', $billing->differences($detail, $review()['charges'])[$dates[2]]);
        $missed->replicate()->save();
        $this->postJson('/billing/professional-support/month', $context + ['planned_days' => 6])->assertRedirect();
        $this->assertSame(array_fill_keys($dates, 'different_limits'), $review()['issues']);
        $this->assertSame([], $review()['charges']);
        $differences = $billing->differences($detail, []);
        $this->assertSame([$dates[1] => 'unmatched_claim', $dates[2] => 'unmatched_claim'], $differences);
        try {
            app(\App\Services\Billing\BillingCompletenessGuard::class)->assertDetail($detail);
            $this->fail('The stale professional support charges should block confirmation.');
        } catch (\App\Exceptions\BillingIssueException $error) {
            $this->assertSame('professional_support_claim_mismatch', $error->issueCode);
        }
        $this->get('/billing/professional-support?month='.self::YEAR_MONTH.'&child_id='.$this->child->id)
            ->assertInertia(fn ($page) => $page->component('Billing/ProfessionalSupport')->where('data.plannedDays', 6)->has('data.usage', 3));

        $period->update(['status' => 'confirmed']);
        $detail->update(['status' => 'confirmed']);
        $this->postJson('/billing/professional-support/month', $context + ['planned_days' => 3])->assertStatus(423);
        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertDetail($detail);
    }

    public function test_professional_support_rejects_a_duplicate_aggregate_replacing_another_code(): void
    {
        $first = $this->createUsageRecord('2026-05-07');
        $second = $this->createUsageRecord('2026-05-08');
        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails()->sole();
        $expected = [$first->id => $this->createCode('639991', 150, 'addition', ['professional_support_implementation' => true]),
            $second->id => $this->createCode('639992', 150, 'addition', ['professional_support_implementation' => true])];
        foreach ($expected as $usage => $code) {
            $detail->dailyServiceRecords()->create([
                'usage_record_id' => $usage, 'service_code_master_id' => $code->id, 'service_code' => $code->service_code, 'units' => 150,
            ]);
            $detail->billingDetailLines()->create([
                'service_code_master_id' => $code->id, 'service_code' => $code->service_code, 'service_name' => $code->service_name,
                'count' => 1, 'units_per_count' => 150, 'total_units' => 150,
            ]);
        }
        $billing = app(\App\Services\Billing\ProfessionalSupportBilling::class);
        $this->assertSame([], $billing->differences($detail, $expected));
        $detail->billingDetailLines()->where('service_code_master_id', $expected[$second->id]->id)->sole()->update([
            'service_code_master_id' => $expected[$first->id]->id, 'service_code' => $expected[$first->id]->service_code,
        ]);
        $this->assertSame([self::YEAR_MONTH => 'unmatched_aggregate'], $billing->differences($detail, $expected));
    }

    public function test_professional_support_2026_rules_use_service_specific_boundaries(): void
    {
        $limit = fn ($type, $days) => \App\Services\Billing\ProfessionalSupportBilling::limit('2026-12', $type, $days);
        $this->assertSame([2, 4, 4, 6], array_map(fn ($days) => $limit('houday', $days), [5, 6, 11, 12]));
        $this->assertSame([4, 4, 4, 6], array_map(fn ($days) => $limit('jidou', $days), [5, 6, 11, 12]));
        $this->assertNull(\App\Services\Billing\ProfessionalSupportBilling::limit('2027-04', 'houday', 12));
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

    public function test_absence_only_claim_requires_consistent_submitted_lines_and_totals(): void
    {
        $this->createUsageRecord('2026-05-07', 'absent_notice');
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空請求担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $calculate = fn () => $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $line = $detail->billingDetailLines()->sole();
        $this->assertSame(0, (int) $detail->total_days);
        $this->assertSame(94, (int) $detail->total_units);
        $guard = app(BillingCompletenessGuard::class);
        $guard->assertDetail($detail);

        $message = '2026-05の欠席時対応加算の提出明細を日別の算定記録と照合できません。';
        $reject = fn () => $this->patchJson(route('billing.confirm', $period))->assertUnprocessable()
            ->assertJsonPath('errors.billing.0', $message);
        $line->update(['units_per_count' => 93]);
        $reject();
        $line->update(['units_per_count' => 94, 'service_code' => '999999']);
        $reject();
        $line->update(['service_code' => '636300']);
        $detail->update(['total_units' => 93]);
        $reject();
        $line->delete();
        $detail->update(['total_units' => 0]);
        $reject();

        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $this->assertSame(94, (int) $detail->billingDetailLines()->sole()->units_per_count);
        $this->patchJson(route('billing.confirm', $period))->assertRedirect()->assertSessionHasNoErrors();
        $detail->billingDetailLines()->sole()->update(['units_per_count' => 93]);
        $guard->assertDetail($detail->fresh());
        $this->assertSame('confirmed', $detail->fresh()->status);
    }

    public function test_confirmation_blocks_a_missing_absence_only_detail_until_recalculated(): void
    {
        $record = $this->createUsageRecord('2026-05-07', 'absent_notice');
        $period = BillingPeriod::create([
            'facility_id' => $this->facility->id,
            'year_month' => self::YEAR_MONTH,
            'status' => 'draft',
        ]);
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空請求担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);

        $this->patchJson(route('billing.confirm', $period))->assertUnprocessable()
            ->assertJsonPath('errors.billing.0', '2026-05-07：欠席時対応加算の対象となる記録に対応する請求明細がありません。');
        $this->assertTrue($period->fresh()->isDraft());
        $this->assertFalse($period->billingDetails()->exists());

        $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $detail = $period->billingDetails()->sole();
        $this->assertSame(0, (int) $detail->total_days);
        $this->assertSame(94, (int) $detail->total_units);
        $this->patchJson(route('billing.confirm', $period))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $detail->fresh()->status);
        $this->assertSame('absent_notice', $record->fresh()->status);
    }

    public function test_missing_absence_detail_check_respects_claim_scope_and_enabled_codes(): void
    {
        $this->createUsageRecord('2026-05-07', 'absent_notice');
        $other = Child::create([
            'facility_id' => $this->facility->id,
            'name' => '別の児童',
            'name_kana' => 'ベツノジドウ',
            'contract_status' => 'active',
        ]);
        $other->supportPlans()->create(['plan_date' => '2026-04-01', 'planned_duration_minutes' => 120]);
        $certificate = $this->child->recipientCertificates()->sole()->replicate(['certificate_number']);
        $certificate->certificate_number = '1234567891';
        $other->recipientCertificates()->save($certificate);
        $this->createUsageRecord('2026-05-07', child: $other);

        $period = $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH, [$other->id]);
        $guard = app(BillingCompletenessGuard::class);
        $guard->assertPeriod($period);
        $this->assertSame([$other->id], $period->billingDetails()->pluck('child_id')->all());

        $absenceCode = ServiceCodeMaster::where('service_code', '636300')->sole();
        $setting = FacilityServiceSetting::where('facility_id', $this->facility->id)
            ->where('service_code_master_id', $absenceCode->id)->sole();
        $setting->update(['is_enabled' => false]);
        $guard->assertPeriod($period->fresh());
        $this->assertSame([$other->id], $period->fresh()->billingDetails()->pluck('child_id')->all());
    }

    public function test_confirmation_requires_consistent_claim_amounts_and_exact_yen_rounding(): void
    {
        $this->facility->update(['area_unit_price' => '10.70']);
        ServiceCodeMaster::where('service_code', '631000')->sole()->update(['unit_count' => 650]);
        $this->createUsageRecord('2026-05-07');
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空請求担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);

        $calculate = fn () => $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $this->assertSame(650, (int) $detail->total_units);
        $this->assertSame(6955, (int) $detail->total_amount);
        $this->assertSame(695, (int) $detail->copayment_cap_applied);
        $this->assertSame(6260, (int) $detail->insurance_amount);

        $detail->update(['cap_result_amount' => 0, 'copayment_cap_applied' => 0, 'insurance_amount' => 6955]);
        $line = $detail->billingDetailLines()->sole();
        $this->patchJson(route('billing.details.update', $detail), [
            'lines' => [$line->only(['id', 'count', 'units_per_count', 'total_units'])],
            'adjustment_note' => '提出明細を確認',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, (int) $detail->fresh()->copayment_cap_applied);
        $this->assertSame(6955, (int) $detail->fresh()->insurance_amount);
        $detail->update(['cap_result_amount' => null, 'copayment_cap_applied' => 695, 'insurance_amount' => 6260]);

        $reject = fn () => $this->patchJson(route('billing.confirm', $period))->assertUnprocessable()
            ->assertJsonPath('errors.billing.0', '2026-05の給付単位数または請求額の内訳が提出明細と一致しません。');
        $detail->update(['total_amount' => 6954, 'insurance_amount' => 6259]);
        $reject();
        $detail->update(['total_amount' => 6955]);
        $reject();
        $detail->update(['insurance_amount' => 6260, 'cap_result_amount' => 694]);
        $reject();
        $this->assertTrue($period->fresh()->isDraft());

        $this->facility->update(['area_unit_price' => '10.71']);
        $calculate();
        $this->assertSame(6961, (int) $detail->fresh()->total_amount);
        $this->patchJson(route('billing.confirm', $period))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $detail->fresh()->status);
    }

    public function test_confirmation_reconciles_other_daily_additions_with_submitted_lines(): void
    {
        $master = $this->createCode('639801', 25, 'addition', [], enable: true);
        $master->update(['service_name'=>'放デイ児童指導員等加配加算１']);
        FacilityServiceSetting::where('service_code_master_id',$master->id)->sole()->update(['calculation_rule'=>['scope'=>'facility_daily','notification_reference'=>'架空届出']]);
        $this->createUsageRecord('2026-05-07');
        $otherUsage = $this->createUsageRecord('2026-05-08');
        $otherUsage->update(['billing_target' => false]);
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空請求担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);

        $calculate = fn () => $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $line = fn () => $detail->billingDetailLines()->where('service_code_master_id', $master->id)->sole();
        $this->assertSame(25, (int) $line()->total_units);
        $reject = fn () => $this->patchJson(route('billing.confirm', $period))->assertUnprocessable()
            ->assertJsonPath('errors.billing.0', '2026-05の日別加算の算定記録と提出明細が一致しません。');

        $line()->update(['service_code' => '999999', 'units_per_count' => 24]);
        $reject();
        $line()->delete();
        $detail->update(['total_units' => 604, 'total_amount' => 6040, 'insurance_amount' => 5411]);
        $reject();

        $calculate();
        $unexpected = $this->createCode('639802', 25, 'addition', []);
        $extraLine = $detail->billingDetailLines()->create([
            'service_code_master_id' => $unexpected->id, 'service_code' => $unexpected->service_code,
            'service_name' => $unexpected->service_name, 'count' => 1, 'units_per_count' => 25, 'total_units' => 25,
        ]);
        $detail->update(['total_units' => 654, 'total_amount' => 6540, 'insurance_amount' => 5911]);
        $reject();
        $extraLine->delete();

        $daily = $detail->dailyServiceRecords()->where('service_code_master_id', $master->id)->sole()->replicate();
        $daily->usage_record_id = $otherUsage->id;
        $daily->save();
        $line()->update(['count' => 2, 'total_units' => 50]);
        $reject();
        $this->assertTrue($period->fresh()->isDraft());

        $unmarkedRate = $this->createCode('639803', 0, 'addition', []);
        \App\Models\TreatmentImprovementSetting::create([
            'facility_id' => $this->facility->id, 'service_code_master_id' => $unmarkedRate->id,
            'rate' => 10, 'effective_from' => '2026-05-01',
        ]);
        $calculate();
        $this->assertSame(25, (int) $line()->total_units);
        $this->assertSame(63, (int) $detail->billingDetailLines()->where('service_code_master_id', $unmarkedRate->id)->sole()->total_units);
        $this->patchJson(route('billing.confirm', $period))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $detail->fresh()->status);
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

    public function test_confirmation_rejects_missing_malformed_and_stale_monthly_rate_additions(): void
    {
        $master = $this->createCode('636800', 0, 'addition', ['rate_based' => true], enable: true);
        $setting = \App\Models\TreatmentImprovementSetting::create([
            'facility_id' => $this->facility->id,
            'service_code_master_id' => $master->id,
            'rate' => 13.10,
            'effective_from' => '2024-06-01',
        ]);
        $this->createUsageRecord('2026-05-07');
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空請求担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $calculate = fn () => $this->service()->calculateMonthlyBilling($this->facility->id, self::YEAR_MONTH);
        $period = $calculate();
        $detail = $period->billingDetails()->sole();
        $line = $detail->billingDetailLines()->where('service_code', '636800')->sole();
        $this->assertSame(79, (int) $line->total_units);

        $reject = fn () => $this->patchJson(route('billing.confirm', $period))->assertUnprocessable()
            ->assertJsonPath('errors.billing.0', '2026-05の処遇改善加算など、率で算定する加算の提出明細が現在の計算結果と一致しません。');
        $line->update(['service_code' => '999999', 'count' => 2]);
        $reject();
        $line->delete();
        $detail->update(['total_units' => 604]);
        $reject();

        $calculate();
        $setting->update(['rate' => 10]);
        $reject();
        $calculate();
        $this->assertSame(60, (int) $detail->billingDetailLines()->where('service_code', '636800')->sole()->total_units);
        $setting->update(['effective_to' => '2026-04-30']);
        $reject();
        $this->assertTrue($period->fresh()->isDraft());

        $calculate();
        $this->assertFalse($detail->billingDetailLines()->where('service_code', '636800')->exists());
        $this->patchJson(route('billing.confirm', $period))->assertRedirect()->assertSessionHasNoErrors();
        $setting->update(['effective_to' => null]);
        app(BillingCompletenessGuard::class)->assertDetail($detail->fresh());
        $this->assertSame('confirmed', $detail->fresh()->status);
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
