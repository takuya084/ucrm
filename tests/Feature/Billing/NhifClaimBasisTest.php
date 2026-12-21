<?php

namespace Tests\Feature\Billing;

use App\Models\BillingPeriod;
use App\Models\Child;
use App\Models\Contract;
use App\Models\CopaymentCapDetail;
use App\Models\CopaymentCapManagement;
use App\Models\Facility;
use App\Models\FacilityServiceSetting;
use App\Models\Guardian;
use App\Models\RecipientCertificate;
use App\Models\ServiceCodeMaster;
use App\Models\UsageRecord;
use App\Services\Billing\BillingCalculationService;
use App\Services\Billing\BillingExportBundleService;
use App\Services\Billing\Nhif\NhifClaimBasis;
use App\Services\Billing\NhifCsvExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * 明細書の日数情報・契約情報と上限管理結果票の根拠（対象月・確定時点）を、
 * インタフェース仕様書 事業所編（令和7年4月版。障害児分は令和7年10月版と同一）の規定から独立に組み立てた期待値で検証する。
 *
 * - 契約情報レコード（K122-05）: 「サービス提供月における最新の契約内容のみを毎月設定」（事業所編 (10)）、決定サービスコードごと、全項目の◎
 * - 日数情報レコード（K122-02）開始年月日: 通所は「一連とみなされる利用契約の下で最初にサービスを提供した日付」（事業所編 ①開始年月日の設定方法）
 * - 上限額管理結果票: 管理が必要ない場合は送信しない（事業所編 2.1.3.4 注）
 */
class NhifClaimBasisTest extends TestCase
{
    use RefreshDatabase, \Tests\ConfirmsAbsenceFixture;

    private Facility $facility;
    private Child $child;
    private RecipientCertificate $certificate;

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
        $this->certificate = $this->child->recipientCertificates()->create([
            'certificate_number' => '1234567890', 'status' => 'active', 'valid_from' => '2026-04-01',
            'monthly_limit' => 23, 'copayment_rate' => 10, 'copayment_cap_monthly' => 4600,
            'service_type' => 'houday', 'municipality_code' => '131059', 'decision_service_code' => '631000',
        ]);

        $base = ServiceCodeMaster::create([
            'revision_date' => '2024-04-01', 'service_type' => 'houday', 'service_code' => '631000',
            'service_name' => 'テスト基本', 'unit_count' => 604, 'unit_type' => 'per_day', 'category' => 'base',
            'conditions' => ['day_type' => 'school_day', 'max_capacity' => 10], 'valid_from' => '2024-04-01',
        ]);
    }

    private function contract(array $attributes): Contract
    {
        return Contract::create($attributes + [
            'child_id' => $this->child->id, 'facility_id' => $this->facility->id,
            'recipient_certificate_id' => $this->certificate->id, 'record_number' => '1',
        ]);
    }

    private function attend(string $date): UsageRecord
    {
        DB::table('child_school_days')->insert(['facility_id' => $this->facility->id, 'child_id' => $this->child->id, 'date' => $date, 'is_school_day' => true, 'created_at' => now(), 'updated_at' => now()]);
        return UsageRecord::create([
            'child_id' => $this->child->id, 'facility_id' => $this->facility->id, 'date' => $date, 'status' => 'attended',
            'is_school_day' => true, 'check_in_time' => '15:30', 'check_out_time' => '17:30', 'billing_target' => true,
        ]);
    }

    private function calculate(string $month): BillingPeriod
    {
        return app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id, $month);
    }

    /** @return array<int, array<int, string>> */
    private function rows(string $path): array
    {
        $utf8 = mb_convert_encoding(Storage::disk('local')->get($path), 'UTF-8', 'SJIS-win');
        return array_map(fn ($line) => array_slice(str_getcsv($line), 2), array_values(array_filter(explode("\r\n", $utf8), fn ($l) => $l !== '')));
    }

    /** @return array<int, array<int, string>> 交換情報識別番号・レコード種別で絞ったデータ部（項番1始まりは index+1） */
    private function records(array $rows, string $id, string $type): array
    {
        return array_values(array_filter($rows, fn ($r) => ($r[0] ?? null) === $id && ($r[1] ?? null) === $type));
    }

    public function test_過去月の契約情報に後の月の契約変更が混入しない(): void
    {
        $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2026-04-01', 'contract_end_date' => '2026-05-31']);
        $this->contract(['contracted_amount' => 10, 'contract_start_date' => '2026-06-01']);
        $this->attend('2026-04-06');
        $this->attend('2026-05-07');
        $this->attend('2026-05-08');

        $rows = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($this->calculate('2026-05')));
        $contract = $this->records($rows, 'K122', '05');

        $this->assertCount(1, $contract, '決定サービスコードごとに最新の契約1件');
        $this->assertSame('631000', $contract[0][6]);
        $this->assertSame('2300', $contract[0][7], '5月に有効な契約支給量23日');
        $this->assertSame('20260401', $contract[0][8]);
        $this->assertSame('20260531', $contract[0][9]);
        $this->assertSame('1', $contract[0][10]);
    }

    public function test_月途中の契約変更はサービス提供月で最新の契約内容を1件だけ設定する(): void
    {
        // 事業所編 (10): 「契約が月途中で変更になった場合でも1レコードのみを送信すればよい」
        $this->contract(['contracted_amount' => 10, 'contract_start_date' => '2026-04-01', 'contract_end_date' => '2026-05-14']);
        $this->contract(['contracted_amount' => 15, 'contract_start_date' => '2026-05-15']);
        $this->attend('2026-04-03');
        $this->attend('2026-05-07');

        $rows = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($this->calculate('2026-05')));
        $contract = $this->records($rows, 'K122', '05');

        $this->assertCount(1, $contract);
        $this->assertSame('1500', $contract[0][7]);
        $this->assertSame('20260515', $contract[0][8]);
        $this->assertSame('', $contract[0][9]);
        // 一連の契約の下で最初にサービスを提供した日（4月3日）。変更契約の開始日ではない
        $this->assertSame('20260403', $this->records($rows, 'K122', '02')[0][7]);
    }

    public function test_日数情報の開始年月日は契約開始日ではなく最初にサービスを提供した日(): void
    {
        // 事業所編の設定例: 9月1日契約・9月3日から提供 → 開始年月日 9月3日。翌月以降も同じ日を設定する
        $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2026-04-01']);
        $this->attend('2026-04-03');
        $this->attend('2026-05-07');

        $april = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($this->calculate('2026-04')));
        $may = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($this->calculate('2026-05')));

        $this->assertSame('20260403', $this->records($april, 'K122', '02')[0][7]);
        $this->assertSame('20260403', $this->records($may, 'K122', '02')[0][7]);
        $this->assertSame('', $this->records($may, 'K122', '02')[0][8], '継続中は終了年月日を設定しない');
    }

    public function test_月途中で契約を終了した月は最後にサービスを提供した日を終了年月日に設定する(): void
    {
        $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2026-04-01', 'contract_end_date' => '2026-05-20']);
        $this->attend('2026-04-03');
        $this->attend('2026-05-07');
        $this->attend('2026-05-12');

        $rows = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($this->calculate('2026-05')));

        $this->assertSame('20260512', $this->records($rows, 'K122', '02')[0][8]);
        $this->assertSame('20260520', $this->records($rows, 'K122', '05')[0][9], '契約情報は事業者記入欄の終了日');
    }

    public function test_システム導入前から続く契約は最初の提供日を記録するまで出力しない(): void
    {
        // 一連の契約が利用記録の始まりより前に開始している場合、最初の提供日は記録から決められない
        $contract = $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2025-04-01']);
        $this->attend('2026-05-07');
        $period = $this->calculate('2026-05');

        $basis = app(NhifClaimBasis::class)->resolve($period->billingDetails->first());
        $this->assertContains('nhif_first_service_unknown', array_column($basis['issues'], 'code'));
        $this->assertBlocked(fn () => app(NhifCsvExportService::class)->generateBillingCsv($period));

        $contract->update(['first_service_date' => '2025-04-08']);
        $rows = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($period->fresh()));
        $this->assertSame('20250408', $this->records($rows, 'K122', '02')[0][7]);
    }

    public function test_契約がない児童の請求データは作成しない(): void
    {
        $this->attend('2026-05-07');
        $period = $this->calculate('2026-05');

        $warnings = app(BillingExportBundleService::class)->validate($period);
        $issue = collect($warnings)->firstWhere('code', 'nhif_contract_missing');
        $this->assertNotNull($issue, '契約情報の不足を検出する');
        $this->assertSame('error', $issue['level']);
        $this->assertSame($this->child->id, $issue['child_id']);
        $this->assertStringContainsString('/children/'.$this->child->id.'/certificates/'.$this->certificate->id.'/edit', $issue['issue']['fixes'][0]['href'], '該当する受給者証の契約欄へ移動できる');
        $this->assertStringEndsWith('#certificate-contracts', $issue['issue']['fixes'][0]['href']);

        $this->assertBlocked(fn () => app(NhifCsvExportService::class)->generateBillingCsv($period));
        $this->assertBlocked(fn () => app(BillingExportBundleService::class)->generateBundle($period));
    }

    public function test_決定サービスコードは受給者証の支給決定から設定し未設定なら作成しない(): void
    {
        $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2026-04-01']);
        $this->attend('2026-04-02');
        $this->attend('2026-05-07');
        $this->certificate->update(['decision_service_code' => null]);
        $period = $this->calculate('2026-05');

        $this->assertContains('nhif_decision_code_missing', array_column(app(BillingExportBundleService::class)->validate($period), 'code'));
        $this->assertBlocked(fn () => app(NhifCsvExportService::class)->generateBillingCsv($period));

        // 放課後等デイサービス基本決定（重症心身障害児）= 632000（事業所編 (9) 契約情報レコードの作成対象サービス）
        $this->certificate->update(['decision_service_code' => '632000']);
        $rows = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($period->fresh()));
        $this->assertSame('632000', $this->records($rows, 'K122', '05')[0][6]);
    }

    public function test_サービス種類と異なる決定サービスコードは作成しない(): void
    {
        $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2026-04-01']);
        $this->attend('2026-04-02');
        $this->attend('2026-05-07');
        $this->certificate->update(['decision_service_code' => '611000']); // 児童発達支援の決定を放デイの請求に使わない
        $period = $this->calculate('2026-05');

        $this->assertContains('nhif_decision_code_mismatch', array_column(app(BillingExportBundleService::class)->validate($period), 'code'));
        $this->assertBlocked(fn () => app(NhifCsvExportService::class)->generateBillingCsv($period));
    }

    public function test_契約支給量が受給者証の支給量を超える場合は作成しない(): void
    {
        $this->contract(['contracted_amount' => 25, 'contract_start_date' => '2026-04-01']);
        $this->attend('2026-04-02');
        $this->attend('2026-05-07');
        $period = $this->calculate('2026-05');

        $this->assertContains('nhif_contract_exceeds_decision', array_column(app(BillingExportBundleService::class)->validate($period), 'code'));
        $this->assertBlocked(fn () => app(NhifCsvExportService::class)->generateBillingCsv($period));
    }

    public function test_別の受給者証や他事業所の契約は使わない(): void
    {
        $other = Facility::create(['name' => '他事業所', 'facility_code' => '1310000002', 'service_type' => 'houday', 'area_unit_price' => 10, 'area_category_code' => '20', 'capacity_per_day' => 10]);
        Contract::create(['child_id' => $this->child->id, 'facility_id' => $other->id, 'contracted_amount' => 5, 'contract_start_date' => '2026-05-01', 'record_number' => '2']);
        $old = $this->child->recipientCertificates()->create([
            'certificate_number' => '1234567890', 'status' => 'expired', 'valid_from' => '2025-04-01', 'valid_to' => '2026-03-31',
            'monthly_limit' => 23, 'service_type' => 'houday', 'municipality_code' => '131059', 'decision_service_code' => '631000',
        ]);
        Contract::create(['child_id' => $this->child->id, 'facility_id' => $this->facility->id, 'recipient_certificate_id' => $old->id, 'contracted_amount' => 20, 'contract_start_date' => '2026-05-01', 'record_number' => '3']);
        $this->contract(['contracted_amount' => 12, 'contract_start_date' => '2026-04-01']);
        $this->attend('2026-04-02');
        $this->attend('2026-05-07');

        $rows = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($this->calculate('2026-05')));
        $contract = $this->records($rows, 'K122', '05');
        $this->assertCount(1, $contract);
        $this->assertSame('1200', $contract[0][7]);
        $this->assertSame('1', $contract[0][10]);
    }

    public function test_確定後に契約や受給者証を変更しても確定済み請求の再出力は確定時点の内容(): void
    {
        $contract = $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2026-04-01']);
        $this->attend('2026-04-02');
        $this->attend('2026-05-07');
        $period = $this->calculate('2026-05');
        $detail = $period->billingDetails->first();

        app(NhifClaimBasis::class)->freeze($detail, null);
        $detail->update(['status' => 'confirmed']);
        $contract->update(['contracted_amount' => 8, 'contract_start_date' => '2026-03-01', 'record_number' => '4']);
        $this->certificate->update(['decision_service_code' => '632000']);

        $rows = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($period->fresh()));
        $record = $this->records($rows, 'K122', '05')[0];
        $this->assertSame(['631000', '2300', '20260401'], [$record[6], $record[7], $record[8]]);
        $this->assertSame('1', $record[10]);
        $this->assertSame('20260402', $this->records($rows, 'K122', '02')[0][7]);

        // 確定時点の根拠は追記専用で残り、現在の内容との差は確認できる
        $this->assertDatabaseCount('nhif_claim_bases', 1);
        $this->assertNotEmpty(app(NhifClaimBasis::class)->driftFromCurrent($detail->fresh()));
    }

    public function test_確定済みの請求で確定時点の根拠がない場合は現在の契約から作らない(): void
    {
        $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2026-04-01']);
        $this->attend('2026-04-02');
        $this->attend('2026-05-07');
        $period = $this->calculate('2026-05');
        $period->billingDetails()->update(['status' => 'confirmed']);

        $this->assertContains('nhif_claim_basis_missing', array_column(app(BillingExportBundleService::class)->validate($period->fresh()), 'code'));
        $this->assertBlocked(fn () => app(NhifCsvExportService::class)->generateBillingCsv($period->fresh()));
    }

    public function test_以前に確定した請求の根拠は児童を指定して照合後に記録した場合だけ出力できる(): void
    {
        $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2026-04-01']);
        $this->attend('2026-04-02');
        $this->attend('2026-05-07');
        $period = $this->calculate('2026-05');
        $archive = app(BillingExportBundleService::class)->generateBundle($period->fresh());
        $archive->update(['is_submitted'=>true,'submitted_at'=>now()]);
        $user = \App\Models\User::factory()->create();
        \App\Models\Staff::create(['facility_id'=>$this->facility->id,'user_id'=>$user->id,'name'=>'テスト','role'=>'admin','is_active'=>true]);
        Contract::sole()->update(['contracted_amount'=>8]);
        $period->billingDetails()->update(['status' => 'confirmed']);
        $args = ['facility' => $this->facility->id, 'month' => '2026-05'];

        $this->artisan('billing:record-claim-basis', $args)->assertExitCode(2);
        $this->artisan('billing:record-claim-basis', $args + ['--child' => [$this->child->id]])->assertSuccessful();
        $this->assertDatabaseCount('nhif_claim_bases', 0);

        $this->artisan('billing:record-claim-basis', $args + ['--child'=>[$this->child->id], '--apply'=>true])->assertExitCode(2);
        $args += ['--export'=>$archive->id,'--user'=>$user->id];
        $this->artisan('billing:record-claim-basis', $args + ['--child'=>[$this->child->id], '--apply'=>true,'--sha256'=>str_repeat('a',64)])->assertFailed();
        $this->assertDatabaseCount('nhif_claim_bases', 0);
        $args['--sha256']=$archive->content_sha256;
        $this->artisan('billing:record-claim-basis', $args + ['--child' => [$this->child->id], '--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('nhif_claim_bases', 1);
        $rows = $this->rows(app(NhifCsvExportService::class)->generateBillingCsv($period->fresh()));
        $this->assertSame('2300', $this->records($rows, 'K122', '05')[0][7]);

        // 記録済みの根拠は上書きしない
        $this->artisan('billing:record-claim-basis', $args + ['--child' => [$this->child->id], '--apply' => true])->assertSuccessful();
        $this->assertDatabaseCount('nhif_claim_bases', 1);
    }

    public function test_上限管理の対象がない月は上限額管理結果票をZIPに入れない(): void
    {
        $this->contract(['contracted_amount' => 23, 'contract_start_date' => '2026-04-01']);
        $this->attend('2026-04-02');
        $this->attend('2026-05-07');

        $export = app(BillingExportBundleService::class)->generateBundle($this->calculate('2026-05'));

        $this->assertSame(['K112605.CSV', 'K612605.CSV'], $export->included_files);
        $zip = new \ZipArchive();
        $zip->open(Storage::disk('local')->path($export->file_path));
        $this->assertSame(2, $zip->numFiles);
        $this->assertFalse($zip->locateName('K412605.CSV'));
        $zip->close();
    }

    public function test_上限額管理結果票はサービス提供月の受給者証を使う(): void
    {
        $this->certificate->update(['valid_to' => '2026-05-31']);
        $this->child->recipientCertificates()->create([
            'certificate_number' => '9999999999', 'status' => 'active', 'valid_from' => '2026-06-01',
            'monthly_limit' => 23, 'service_type' => 'houday', 'municipality_code' => '132012', 'decision_service_code' => '631000',
        ]);
        $mgmt = CopaymentCapManagement::create([
            'child_id' => $this->child->id, 'year_month' => '2026-05', 'managing_facility_id' => $this->facility->id,
            'cap_amount' => 4600, 'total_copayment' => 6000, 'adjusted_copayment' => 4600, 'management_result' => '3', 'status' => 'confirmed',
        ]);
        CopaymentCapDetail::create([
            'copayment_cap_management_id' => $mgmt->id, 'facility_id' => $this->facility->id,
            'billable_facility_type' => Facility::class, 'billable_facility_id' => $this->facility->id,
            'facility_name' => 'テスト事業所', 'total_amount' => 40000, 'copayment_amount' => 4000, 'adjusted_amount' => 4000, 'is_managing_facility' => true,
        ]);

        $rows = $this->rows(app(NhifCsvExportService::class)->generateCapManagementCsv($this->facility->id, '2026-05'));
        $basic = $this->records($rows, 'K411', '01')[0];
        $this->assertSame('131059', $basic[4]);
        $this->assertSame('1234567890', $basic[6]);
    }

    public function test_利用者負担上限月額が0円の上限管理は結果票を送信しない(): void
    {
        $mgmt = CopaymentCapManagement::create([
            'child_id' => $this->child->id, 'year_month' => '2026-05', 'managing_facility_id' => $this->facility->id,
            'cap_amount' => 0, 'total_copayment' => 0, 'adjusted_copayment' => 0, 'management_result' => '2', 'status' => 'confirmed',
        ]);

        $this->assertNull(app(NhifCsvExportService::class)->generateCapManagementCsv($this->facility->id, '2026-05'));
    }

    private function assertBlocked(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
            return;
        }
        $this->fail('仕様上の必須情報が欠けた請求データが作成された');
    }
}
