<?php

namespace Tests\Feature\Billing;

use App\Exceptions\BillingIssueException;
use App\Models\AuditLog;
use App\Models\BillingPeriod;
use App\Models\Child;
use App\Models\Contract;
use App\Models\CopaymentCapDetail;
use App\Models\CopaymentCapManagement;
use App\Models\Facility;
use App\Models\FacilityServiceSetting;
use App\Models\Guardian;
use App\Models\ServiceCodeMaster;
use App\Models\UsageRecord;
use App\Services\Billing\BillingCalculationService;
use App\Services\Billing\BillingExportBundleService;
use App\Services\Billing\Nhif\SubmissionReconciler;
use App\Services\Billing\NhifCsvExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 提出用CSVの最終照合（請求前の確認の3段目）。
 *
 * 生成したファイルの値を、仕様の関係（請求書の件数・単位数＝明細書の合計、明細行の単位数×回数＝サービス単位数、
 * 実績記録票の送迎（片道）回数＝明細書の送迎加算の回数 など）を壊す形で書き換え、照合が検出することを確かめる。
 */
class NhifSubmissionReconcileTest extends TestCase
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
        $this->child = Child::create(['facility_id' => $this->facility->id, 'name' => 'テスト児童', 'name_kana' => 'テストジドウ', 'contract_status' => 'active']);
        $guardian = Guardian::create(['name' => 'テスト保護者', 'name_kana' => 'テストホゴシャ']);
        $this->child->guardians()->attach($guardian->id, ['is_primary' => true, 'priority_order' => 1]);
        $this->child->supportPlans()->create(['plan_date' => '2026-03-01', 'planned_duration_minutes' => 120]);
        $certificate = $this->child->recipientCertificates()->create([
            'certificate_number' => '1234567890', 'status' => 'active', 'valid_from' => '2026-04-01', 'monthly_limit' => 23,
            'copayment_rate' => 10, 'copayment_cap_monthly' => 4600, 'service_type' => 'houday', 'municipality_code' => '131059', 'decision_service_code' => '631000',
        ]);
        Contract::create(['child_id' => $this->child->id, 'facility_id' => $this->facility->id, 'recipient_certificate_id' => $certificate->id,
            'contracted_amount' => 23, 'contract_start_date' => '2026-04-01', 'first_service_date' => '2026-04-03', 'record_number' => '1']);
        $this->code('631000', 604, 'base', ['day_type' => 'school_day', 'max_capacity' => 10]);
        $this->code('636240', 54, 'addition', ['requires_pickup' => true], true);
        $this->code('636241', 54, 'addition', ['requires_dropoff' => true], true);
        $this->code('635495', 94, 'addition', ['absent_with_notice' => true], true);
        $this->usage('2026-05-07', pickup: true, dropoff: true);
        $this->usage('2026-05-08', pickup: true);
        $this->usage('2026-05-12', 'absent_notice');
    }

    private function code(string $code, int $units, string $category, array $conditions, bool $enable = false): void
    {
        $names = ['631000' => 'テスト基本', '636240' => '放デイ送迎加算１', '636241' => '放デイ送迎加算１', '635495' => '放デイ欠席時対応加算Ⅰ'];
        $master = ServiceCodeMaster::create(['revision_date' => '2024-04-01', 'service_type' => 'houday', 'service_code' => $code, 'service_name' => $names[$code],
            'unit_count' => $units, 'unit_type' => 'per_day', 'category' => $category, 'conditions' => $conditions, 'valid_from' => '2024-04-01']);
        if ($enable) {
            FacilityServiceSetting::create(['facility_id' => $this->facility->id, 'service_code_master_id' => $master->id, 'is_enabled' => true, 'effective_from' => '2024-04-01']);
        }
    }

    private function usage(string $date, string $status = 'attended', bool $pickup = false, bool $dropoff = false): void
    {
        DB::table('child_school_days')->insert(['facility_id' => $this->facility->id, 'child_id' => $this->child->id, 'date' => $date, 'is_school_day' => true, 'created_at' => now(), 'updated_at' => now()]);
        $record = UsageRecord::create(['child_id' => $this->child->id, 'facility_id' => $this->facility->id, 'date' => $date, 'status' => $status, 'is_school_day' => true,
            'check_in_time' => $status === 'attended' ? '15:30' : null, 'check_out_time' => $status === 'attended' ? '17:30' : null,
            'pickup_done' => $pickup, 'dropoff_done' => $dropoff, 'billing_target' => true]);
        if ($status === 'absent_notice') {
            $this->confirmAbsence($record);
        }
    }

    private function capManagement(): void
    {
        $mgmt = CopaymentCapManagement::create(['child_id' => $this->child->id, 'year_month' => self::MONTH, 'managing_facility_id' => $this->facility->id,
            'cap_amount' => 4600, 'total_copayment' => 6000, 'adjusted_copayment' => 4600, 'management_result' => '3', 'status' => 'confirmed']);
        CopaymentCapDetail::create(['copayment_cap_management_id' => $mgmt->id, 'facility_id' => $this->facility->id, 'billable_facility_type' => Facility::class,
            'billable_facility_id' => $this->facility->id, 'facility_name' => 'テスト事業所', 'total_amount' => 40000, 'copayment_amount' => 4000, 'adjusted_amount' => 4000, 'is_managing_facility' => true]);
    }

    /** @return array{0: BillingPeriod, 1: string, 2: string, 3: ?string} */
    private function files(bool $cap = false): array
    {
        if ($cap) {
            $this->capManagement();
        }
        $period = app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id, self::MONTH);
        $csv = app(NhifCsvExportService::class);
        return [$period->fresh(), $csv->generateBillingCsv($period->fresh()), $csv->generatePerformanceRecordCsv($period->fresh()), $cap ? $csv->generateCapManagementCsv($this->facility->id, self::MONTH) : null];
    }

    /** 交換情報識別番号・レコード種別が一致する最初のデータレコードの項番 $item（1始まり）を書き換える */
    private function tamper(string $path, string $id, string $type, int $item, string $value, int $nth = 0): void
    {
        $lines = explode("\r\n", mb_convert_encoding(Storage::disk('local')->get($path), 'UTF-8', 'SJIS-win'));
        $seen = 0;
        foreach ($lines as $i => $line) {
            $row = str_getcsv($line);
            if (($row[2] ?? null) === $id && ($row[3] ?? null) === $type && $seen++ === $nth) {
                $row[$item + 1] = $value;
                $lines[$i] = implode(',', $row);
                break;
            }
        }
        Storage::disk('local')->put($path, mb_convert_encoding(implode("\r\n", $lines), 'SJIS-win', 'UTF-8'));
    }

    private function checks(array $issues): array
    {
        return array_values(array_unique(array_column($issues, 'check')));
    }

    public function test_生成したままのファイルは照合で問題がない(): void
    {
        [$period, $billing, $records, $cap] = $this->files(cap: true);
        $this->assertNotNull($cap);
        $this->assertSame([], app(SubmissionReconciler::class)->reconcile($period, $billing, $records, $cap));
    }

    public function test_請求書の単位数が明細書の合計と違えば検出する(): void
    {
        [$period, $billing, $records] = $this->files();
        $this->tamper($billing, 'K112', '01', 8, '1');
        $this->assertSame(['invoice_units'], $this->checks(app(SubmissionReconciler::class)->reconcile($period, $billing, $records, null)));
    }

    public function test_明細書の明細行と基本情報・請求データの違いを検出する(): void
    {
        [$period, $billing, $records] = $this->files();
        // 基本報酬の回数を2→3（単位数×回数は保ったまま）: 合計単位数・請求データ・実績記録票の日数と食い違う
        $this->tamper($billing, 'K122', '03', 9, '3');
        $this->tamper($billing, 'K122', '03', 10, '1812');
        $checks = $this->checks(app(SubmissionReconciler::class)->reconcile($period, $billing, $records, null));
        $this->assertContains('statement_units', $checks);
        $this->assertContains('statement_source', $checks);
    }

    public function test_実績記録票の送迎回数が明細書の送迎加算の回数と違えば検出する(): void
    {
        [$period, $billing, $records] = $this->files();
        $this->tamper($records, 'K611', '01', 34, '2');
        $this->assertSame(['record_additions'], $this->checks(app(SubmissionReconciler::class)->reconcile($period, $billing, $records, null)));
    }

    public function test_実績記録票の欠席の印と利用日数の違いを検出する(): void
    {
        [$period, $billing, $records] = $this->files();
        // 12日（欠席）の状況8を消すと、出席の日が3日になり利用日数2日と合わず、欠席時対応加算の回数とも合わない
        $this->tamper($records, 'K611', '02', 36, '', 2);
        $checks = $this->checks(app(SubmissionReconciler::class)->reconcile($period, $billing, $records, null));
        $this->assertContains('record_days', $checks);
        $this->assertContains('record_additions', $checks);
    }

    public function test_レコード件数が合わないファイルを検出する(): void
    {
        [$period, $billing, $records] = $this->files();
        $lines = explode("\r\n", mb_convert_encoding(Storage::disk('local')->get($records), 'UTF-8', 'SJIS-win'));
        $control = str_getcsv($lines[0]);
        $control[3] = (string) ((int) $control[3] + 1);
        $lines[0] = implode(',', $control);
        Storage::disk('local')->put($records, mb_convert_encoding(implode("\r\n", $lines), 'SJIS-win', 'UTF-8'));
        $this->assertSame(['structure'], $this->checks(app(SubmissionReconciler::class)->reconcile($period, $billing, $records, null)));
    }

    public function test_上限額管理結果票の合計と明細の違いを検出する(): void
    {
        [$period, $billing, $records, $cap] = $this->files(cap: true);
        $this->tamper($cap, 'K411', '01', 14, '4700');
        $this->assertSame(['cap_totals'], $this->checks(app(SubmissionReconciler::class)->reconcile($period, $billing, $records, $cap)));
    }

    public function test_照合で一致しなければZIPも提出用ファイルも作らず記録する(): void
    {
        $period = app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id, self::MONTH);
        $this->app->instance(SubmissionReconciler::class, new class extends SubmissionReconciler {
            public function __construct() {}
            public function reconcile(BillingPeriod $period, string $billingPath, string $performancePath, ?string $capPath): array
            {
                return [['code' => 'nhif_reconcile_mismatch', 'values' => ['check' => '請求書の単位数と明細書の合計単位数'], 'child_id' => null, 'certificate_number' => null, 'check' => 'invoice_units']];
            }
        });

        try {
            app(BillingExportBundleService::class)->generateBundle($period->fresh());
            $this->fail('最終照合で一致しなければ提出用ファイルを作らない');
        } catch (BillingIssueException $e) {
            $this->assertSame('nhif_reconcile_mismatch', $e->issueCode);
            $this->assertStringContainsString('請求書の単位数と明細書の合計単位数', $e->getMessage());
        }
        $this->assertSame([], Storage::disk('local')->allFiles('billing_csv'), 'CSV・ZIPを残さない');
        $this->assertSame(0, \App\Models\BillingExport::count());
        $this->assertSame(['invoice_units'], AuditLog::where('action', 'billing.bundle_reconcile_failed')->sole()->new_values['checks']);
    }

    public function test_同じ保護者の児童が複数いれば複数児童の上限額管理を確認するよう知らせる(): void
    {
        $validate = fn () => collect(app(BillingExportBundleService::class)->validate(app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id, self::MONTH)->fresh()))
            ->where('code', 'nhif_cap_household_check');
        $this->assertCount(0, $validate(), 'きょうだいがいなければ知らせない');

        $sibling = Child::create(['facility_id' => $this->facility->id, 'name' => '架空のきょうだい', 'name_kana' => 'カクウ', 'contract_status' => 'active']);
        $sibling->guardians()->attach($this->child->guardians()->first()->id, ['is_primary' => true, 'priority_order' => 1]);
        $warnings = $validate();
        $this->assertSame([$this->child->id], $warnings->pluck('child_id')->all(), '請求対象の児童に知らせる');
        $this->assertSame('warning', $warnings->first()['level'], '世帯の判定は推測できないため、出力は止めず確認を促す');
        $gate=app(\App\Services\Billing\Nhif\HouseholdReview::class);
        $ids=[$this->child->id,$sibling->id];
        $facility=$this->facility->id;
        $states=$gate->states($facility,self::MONTH,$ids);
        $this->assertSame(['unknown','unknown'],array_column($states,'status'));
        $board = \App\Services\Billing\BillingFocus::board(
            app(\App\Services\Billing\BillingBoard::class)->state($facility, self::MONTH), $facility);
        $cap = collect($board['flow'])->firstWhere('key', 'cap');
        $this->assertContains($this->child->id, $cap['scope_ids']);
        $this->assertNotContains($this->child->id, $cap['completed_ids']);
        $this->assertTrue(collect($board['rows'])->firstWhere('child_id', $this->child->id)['household_pending']);
        $this->assertDatabaseCount('nhif_household_reviews', 0);
        $user=\App\Models\User::factory()->create();
        \App\Models\Staff::create(['user_id'=>$user->id,'facility_id'=>$facility,'name'=>'管理','is_active'=>true,'role'=>'admin']);
        $this->actingAs($user);
        $request=['month'=>self::MONTH,'children'=>$ids,'main'=>$ids[0],'external'=>false,
            'status'=>'managed','certificate_checked'=>'2025-04-01','guardian_checked'=>'2025-04-01',
            'municipality_checked'=>'2025-04-01','tokens'=>array_column($states,'token','child_id')];
        $this->postJson(route('billing.household'),$request)->assertRedirect();
        $this->assertSame(['managed','managed'],array_column($gate->states($facility,self::MONTH,$ids),'status'));
        $this->postJson(route('billing.household'),$request)->assertUnprocessable();
        $this->assertDatabaseCount('nhif_household_reviews',2);
        $this->assertStringNotContainsString('managed',\Illuminate\Support\Facades\DB::table('nhif_household_reviews')->value('payload'));
        $this->expectException(\App\Exceptions\BillingIssueException::class);
        $gate->assertIndividual($facility,self::MONTH,[$ids[1]]);
    }
}
