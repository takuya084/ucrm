<?php

namespace Tests\Feature\Billing;

use App\Models\Child;
use App\Models\Facility;
use App\Models\ServiceCodeMaster;
use App\Models\SupportPlan;
use App\Models\UsageRecord;
use App\Services\Billing\BillingCalculationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Isolated investigation only: no production calculation or master changes.
 * 990002 is a synthetic test code, NOT a submission code.
 * 609 units: CFA 2024-04-01 overview, printed p10 / PDF p12,
 * ordinary houday, capacity <=10, planned support >90 and <=180 minutes.
 * https://www.cfa.go.jp/assets/contents/node/basic_page/field_ref_resources/253aba4f-3ce0-4aa1-a777-3d42440f1ca2/25400d3f/20240412_policies_shougaijishien_shisaku_hoshukaitei_45.pdf
 * Reject incomplete/ambiguous base calculations; this is not statutory certification.
 */
class PreflightMay2026BillingTest extends TestCase
{
    use RefreshDatabase;

    private Facility $facility;
    private Child $child;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->facility = Facility::create([
            'name' => 'Synthetic billing investigation', 'facility_code' => '9999999999',
            'service_type' => 'houday', 'area_unit_price' => 10, 'capacity_per_day' => 10,
        ]);
        $this->child = Child::create([
            'facility_id' => $this->facility->id, 'name' => 'Synthetic child',
            'contract_status' => 'active',
        ]);
        $this->child->recipientCertificates()->create([
            'certificate_number' => '9999999999', 'status' => 'active',
            'valid_from' => '2026-04-01', 'valid_to' => '2026-05-31',
            'monthly_limit' => 23, 'copayment_rate' => 10,
            'copayment_cap_monthly' => 4600, 'service_type' => 'houday',
        ]);
        require_once base_path('tests/Fixtures/nhif-claim-basis.php');
        nhifClaimBasisFixture($this->child, '2026-04-01');
        UsageRecord::create([
            'facility_id' => $this->facility->id, 'child_id' => $this->child->id,
            'date' => '2026-05-07', 'status' => 'attended', 'billing_target' => true,
            'is_school_day' => true, 'service_type' => 'houday',
            'check_in_time' => '14:30', 'check_out_time' => '17:30',
            'pickup_done' => false, 'dropoff_done' => false,
        ]);
        \Illuminate\Support\Facades\DB::table('child_school_days')->insert(['facility_id'=>$this->facility->id,'child_id'=>$this->child->id,'date'=>'2026-05-07','is_school_day'=>true,'created_at'=>now(),'updated_at'=>now()]);
    }

    private function master(string $from = '2024-04-01'): void
    {
        ServiceCodeMaster::create([
            'revision_date' => $from, 'valid_from' => $from,
            'valid_to' => '2026-05-31', 'service_type' => 'houday',
            'service_code' => '990002', 'service_name' => 'Synthetic time category 2',
            'unit_count' => 609, 'unit_type' => 'per_day', 'category' => 'base',
            'conditions' => ['time_category' => 2, 'max_capacity' => 10],
        ]);
    }

    private function plan(int $minutes = 180): void
    {
        SupportPlan::create([
            'child_id' => $this->child->id, 'plan_date' => '2026-04-01',
            'valid_from' => '2026-04-01', 'valid_to' => '2026-05-31',
            'planned_duration_minutes' => $minutes,
        ]);
    }

    private function calculate(): \App\Models\BillingDetail
    {
        $period = app(BillingCalculationService::class)
            ->calculateMonthlyBilling($this->facility->id, '2026-05');
        $this->assertCount(1, $period->billingDetails);
        $detail = $period->billingDetails->first();
        $this->assertSame(1, (int) $detail->total_days);
        return $detail;
    }

    public function test_matching_master_and_planned_time_calculate_nonzero_base_reward(): void
    {
        $this->master();
        $this->plan();
        $detail = $this->calculate();
        $this->assertCount(1, $detail->billingDetailLines);
        $this->assertCount(1, $detail->dailyServiceRecords);
        $this->assertSame(609, (int) $detail->total_units);
        $this->assertSame(6090, (int) $detail->total_amount);
        $this->assertSame(609, (int) $detail->copayment_cap_applied);
        $this->assertSame(5481, (int) $detail->insurance_amount);
    }

    public function test_confirmed_billing_downloads_matching_cp932_csv_and_zip_on_sqlite(): void
    {
        $storage = \Illuminate\Support\Facades\Storage::fake('local');
        $this->facility->update(['area_category_code' => '20']);
        $this->child->update(['name_kana' => 'カクウ']);
        $this->master();
        $this->plan();
        $detail = $this->calculate();
        $this->loginAdmin();

        $url = '/billing/'.$detail->billing_period_id;
        $this->patch($url.'/confirm')->assertSessionHasNoErrors()->assertRedirect();
        $this->get($url.'/export-bundle')->assertOk()->assertDownload('JIG9999999999_202605.zip');

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($storage->path(\App\Models\BillingExport::latest('id')->firstOrFail()->file_path)));
        try {
            $csv = $zip->getFromName('K112605.CSV');
            $this->assertIsString($csv);
            $fields = str_getcsv(explode("\r\n", $csv)[3]);
            $this->assertSame(hex2bin('b6b8b3'), $fields[10]);

            $download = $this->get($url.'/export')
                ->assertOk()
                ->assertDownload('K112605.CSV')
                ->assertHeader('Content-Type', 'application/octet-stream');
            $this->assertSame($csv, $download->streamedContent());

            $this->get($url.'/export-performance')
                ->assertOk()
                ->assertDownload()
                ->assertHeader('Content-Type', 'application/octet-stream');
        } finally {
            $zip->close();
        }
    }

    public function test_direct_exports_stop_for_data_errors_before_creating_files_or_export_history(): void
    {
        $storage = \Illuminate\Support\Facades\Storage::fake('local');
        $this->master();
        $this->plan();
        $detail = $this->calculate();
        $this->loginAdmin();
        $url = '/billing/'.$detail->billing_period_id;
        $this->patch($url.'/confirm')->assertRedirect()->assertSessionHasNoErrors();

        $check = fn () => collect($this->getJson($url.'/validate-export')->assertOk()->json('warnings'));
        $this->assertSame('error', $check()->firstWhere('code', 'area_category_missing')['level']);
        foreach (['/export', '/export-performance', '/export-bundle'] as $path) {
            $this->getJson($url.$path)->assertUnprocessable()
                ->assertJsonPath('errors.billing.0', '地域区分コードが未設定です。施設情報で確認してください。');
        }
        $this->assertSame([], $storage->allFiles());
        $this->assertDatabaseCount('billing_exports', 0);
        $this->assertDatabaseMissing('audit_logs', [
            'auditable_type' => \App\Models\BillingPeriod::class,
            'auditable_id' => $detail->billing_period_id,
            'action' => 'exported',
        ]);

        $this->facility->update(['area_category_code' => '20', 'facility_code' => '1234']);
        $this->assertSame('error', $check()->firstWhere('code', 'facility_code_invalid')['level']);
        $this->getJson($url.'/export-bundle')->assertUnprocessable()
            ->assertJsonPath('errors.billing.0', '事業所番号が10桁の数字ではありません（現在値：1234）。');
        $this->assertSame([], $storage->allFiles());
        $this->assertDatabaseCount('billing_exports', 0);

        $this->facility->update(['facility_code' => '9999999999']);
        $this->get($url.'/export-bundle')->assertOk()->assertDownload('JIG9999999999_202605.zip');
        $export = \App\Models\BillingExport::sole();
        $this->facility->update(['area_category_code' => null]);
        $this->get(route('billing.exports.download', $export))->assertOk()->assertDownload($export->file_name);
        $this->assertSame($export->content_sha256, hash_file('sha256', $storage->path($export->file_path)));
        $this->assertSame('confirmed', $detail->fresh()->status);
    }

    public function test_download_routes_reject_changed_batch_but_preserve_older_exports_without_a_digest(): void
    {
        $storage = \Illuminate\Support\Facades\Storage::fake('local');
        $this->facility->update(['area_category_code' => '20']);
        $this->master();
        $this->plan();
        $detail = $this->calculate();
        $this->loginAdmin();
        $this->get(route('billing.export-bundle', $detail->billingPeriod))->assertOk();
        $export = \App\Models\BillingExport::sole();
        $original = $storage->get($export->file_path);
        $routes = ['billing.exports.download', 'billing.board.download'];
        $storage->put($export->file_path, '内容が異なる架空のファイル');

        foreach ($routes as $route) {
            $this->getJson(route($route, $export))->assertConflict()
                ->assertJsonPath('message', '出力ファイルの内容が一致しません。');
        }
        foreach (['exported', 'billing.batch_downloaded'] as $action) {
            $this->assertDatabaseMissing('audit_logs', [
                'auditable_type' => \App\Models\BillingExport::class,
                'auditable_id' => $export->id,
                'action' => $action,
            ]);
        }
        $storage->put($export->file_path, $original);
        $export->update(['content_sha256' => null]);
        foreach ($routes as $route) {
            $this->getJson(route($route, $export))->assertConflict();
        }

        $export->update(['child_ids' => null]);
        foreach ($routes as $route) {
            $this->get(route($route, $export))->assertOk()->assertDownload($export->file_name);
        }
        $export->update(['content_sha256' => hash('sha256', $original)]);
        $storage->put($export->file_path, '変更後の架空ファイル');
        $this->postJson(route('billing.exports.mark-submitted', $export))->assertConflict();
        $this->assertFalse($export->fresh()->is_submitted);
    }

    public function test_staffing_check_matches_attendance_with_a_time_component_to_the_shift_day(): void
    {
        $this->loginAdmin();
        $admin = \App\Models\Staff::where('facility_id', $this->facility->id)->sole();
        $leader = \App\Models\Staff::create([
            'user_id' => \App\Models\User::factory()->create()->id,
            'facility_id' => $this->facility->id,
            'name' => 'Synthetic shift leader',
            'role' => 'leader',
            'is_active' => true,
        ]);
        $shift = \App\Models\MonthlyShift::create([
            'facility_id' => $this->facility->id,
            'year' => 2026,
            'month' => 5,
            'status' => 'draft',
            'created_by' => $admin->id,
        ]);

        \Illuminate\Support\Facades\DB::table('usage_records')
            ->where('child_id', $this->child->id)
            ->update(['date' => '2026-05-07 00:00:00']);

        $period = new \App\Models\BillingPeriod([
            'facility_id' => $this->facility->id,
            'year_month' => '2026-05',
        ]);
        $checker = app(\App\Services\Billing\StaffingComplianceService::class);
        $this->assertCount(3, $checker->checkPeriod($period));

        foreach ([$admin, $leader] as $staff) {
            $shift->entries()->create([
                'staff_id' => $staff->id,
                'date' => '2026-05-07',
                'start_time' => '13:00',
                'work_type' => '勤務',
            ]);
        }
        $this->assertSame([], $checker->checkPeriod($period));
    }

    private function reject(string $reason, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Incomplete billing must be rejected');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $message = $e->errors()['billing'][0];
            $this->assertInstanceOf(\App\Exceptions\BillingIssueException::class,$e);
            $this->assertSame($reason,$e->reason);
            $this->assertStringNotContainsString($reason,$message);
            $this->assertStringContainsString('2026-05-07', $message);
        }
    }

    private function noNewBilling(): void
    {
        foreach (['billing_periods', 'billing_details', 'billing_detail_lines', 'daily_service_records', 'guardian_invoices'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('usage_records', 1);
    }

    public function test_missing_code_rolls_back_new_month(): void
    {
        $this->plan();
        $this->reject('base_code_missing', fn () => $this->calculate());
        $this->noNewBilling();
    }

    public function test_actual_attendance_does_not_replace_missing_planned_time(): void
    {
        $this->master();
        $this->reject('planned_time_missing', fn () => $this->calculate());
        $this->noNewBilling();
    }

    public function test_wrong_effective_month_is_rejected(): void
    {
        $this->master();
        ServiceCodeMaster::where('service_code', '990002')->update(['valid_from' => '2026-06-01', 'valid_to' => null]);
        $this->plan();
        $this->reject('base_code_period_mismatch', fn () => $this->calculate());
        $this->noNewBilling();
    }

    public function test_mismatched_planned_time_is_rejected(): void
    {
        $this->master();
        $this->plan(90);
        $this->reject('base_code_conditions_mismatch', fn () => $this->calculate());
        $this->noNewBilling();
    }

    public function test_multiple_candidates_after_filtering_are_rejected(): void
    {
        $this->master();
        $this->plan();
        $duplicate = ServiceCodeMaster::where('service_code', '990002')->sole()->replicate();
        $duplicate->service_code = '990003';
        $duplicate->save();
        $this->reject('base_code_ambiguous', fn () => $this->calculate());
        $this->noNewBilling();
    }

    public function test_multiple_initial_candidates_with_only_one_matching_are_valid(): void
    {
        $this->master();
        $this->plan();
        $other = ServiceCodeMaster::where('service_code', '990002')->sole()->replicate();
        $other->service_code = '990003';
        $other->conditions = ['time_category' => 1, 'max_capacity' => 10];
        $other->save();
        $this->assertSame(609, (int) $this->calculate()->total_units);
    }

    private function invoice(\App\Models\BillingDetail $detail): \App\Models\GuardianInvoice
    {
        $guardian = \App\Models\Guardian::create(['name' => 'Synthetic guardian']);
        $this->child->guardians()->attach($guardian->id, ['is_primary' => true, 'priority_order' => 1]);
        return \App\Models\GuardianInvoice::create([
            'billing_detail_id' => $detail->id, 'guardian_id' => $guardian->id,
            'child_id' => $this->child->id, 'facility_id' => $this->facility->id,
            'year_month' => '2026-05', 'total_amount' => $detail->copayment_cap_applied,
            'copayment_amount' => $detail->copayment_cap_applied,
        ]);
    }

    private function loginAdmin(): void
    {
        $this->facility->update(['billing_type' => 'free', 'is_active' => true]);
        $user = \App\Models\User::factory()->create();
        \App\Models\Staff::create(['user_id' => $user->id, 'facility_id' => $this->facility->id,
            'name' => 'Synthetic admin', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['billing_periods', 'billing_details', 'billing_detail_lines', 'daily_service_records', 'guardian_invoices', 'audit_logs'] as $table) {
            $result[$table] = \Illuminate\Support\Facades\DB::table($table)->orderBy('id')->get()->toJson();
        }
        return $result;
    }

    public function test_later_child_failure_restores_entire_existing_month_and_invoice(): void
    {
        $this->master();
        $this->plan();
        $this->child->update(['name_kana' => 'AAA']);
        $detail = $this->calculate();
        $invoice = $this->invoice($detail);
        $second = $this->child->replicate();
        $second->name_kana = 'ZZZ';
        $second->save();
        $cert = $this->child->recipientCertificates()->first()->replicate();
        $cert->child_id = $second->id;
        $cert->save();
        $record = UsageRecord::first()->replicate();
        $record->child_id = $second->id;
        $record->save();
        \Illuminate\Support\Facades\DB::table('child_school_days')->insert(['facility_id'=>$this->facility->id,'child_id'=>$second->id,'date'=>'2026-05-07','is_school_day'=>true,'created_at'=>now(),'updated_at'=>now()]);
        // second child has no plan; first child's rows are already recalculated when this fails.
        $before = $this->snapshot();
        $this->reject('planned_time_missing', fn () => $this->calculate());
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($detail->id, $invoice->fresh()->billing_detail_id);
        $this->assertDatabaseCount('usage_records', 2);
    }

    public function test_new_month_late_failure_does_not_save_the_first_child(): void
    {
        $this->master();
        $this->plan();
        $this->child->update(['name_kana' => 'AAA']);
        $second = $this->child->replicate();
        $second->name_kana = 'ZZZ';
        $second->save();
        $cert = $this->child->recipientCertificates()->first()->replicate();
        $cert->child_id = $second->id;
        $cert->save();
        $record = UsageRecord::first()->replicate();
        $record->child_id = $second->id;
        $record->save();
        \Illuminate\Support\Facades\DB::table('child_school_days')->insert(['facility_id'=>$this->facility->id,'child_id'=>$second->id,'date'=>'2026-05-07','is_school_day'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $before = $this->snapshot();
        $this->reject('planned_time_missing', fn () => $this->calculate());
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseCount('billing_periods', 0);
        $this->assertDatabaseCount('billing_details', 0);
    }

    public function test_web_calculation_returns_dated_error_and_preserves_month(): void
    {
        $this->master();
        $this->loginAdmin();
        $this->from('/billing')->post('/billing/calculate', ['year_month' => '2026-05'])
            ->assertRedirect('/billing')->assertSessionHasErrors('billing');
        $this->assertStringContainsString('2026-05-07', session('errors')->first('billing'));
        $this->assertSame('planned_support_missing',session('billing_issue.code'));
        $this->assertStringNotContainsString('planned_time_missing',session('errors')->first('billing'));
        $this->noNewBilling();
    }

    public function test_legacy_incomplete_details_cannot_confirm_generate_preview_or_download(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->master();
        $this->plan();
        $detail = $this->calculate();
        $invoice = $this->invoice($detail);
        $detail->dailyServiceRecords()->delete();
        $detail->billingDetailLines()->delete();
        $detail->update(['total_units' => 0, 'total_amount' => 0]);
        $this->loginAdmin();
        $period = $detail->billingPeriod;
        $export = \App\Models\BillingExport::create([
            'facility_id' => $this->facility->id, 'billing_period_id' => $period->id,
            'file_path' => 'billing_csv/legacy.zip', 'file_name' => 'legacy.zip',
        ]);
        \Illuminate\Support\Facades\Storage::disk('local')->put('billing_csv/legacy.zip', 'synthetic legacy export');
        $this->get('/billing/'.$period->id)->assertOk()->assertInertia(fn ($page) => $page
            ->component('Billing/Show')
            ->where('billingBlocker', fn ($message) => str_contains($message, '基本報酬実績')&&!str_contains($message,'base_record_incomplete')));
        $this->patchJson('/billing/'.$period->id.'/confirm')->assertUnprocessable()->assertJsonValidationErrors('billing');
        $this->assertSame('draft', $period->fresh()->status);
        $this->postJson('/billing/invoices/generate', ['year_month' => '2026-05'])->assertUnprocessable();
        foreach (['/billing/invoices/'.$invoice->id, '/billing/invoices/'.$invoice->id.'/pdf',
            '/billing/'.$period->id.'/export', '/billing/'.$period->id.'/export-bundle',
            '/billing/'.$period->id.'/export-performance', '/billing/exports/'.$export->id.'/download'] as $url) {
            $this->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('billing');
        }
        $this->postJson('/billing/exports/'.$export->id.'/mark-submitted')->assertUnprocessable();
        $this->assertFalse($export->fresh()->is_submitted);
        $this->assertDatabaseCount('guardian_invoices', 1);
        $this->assertNull($invoice->fresh()->pdf_path);
        $this->assertSame(['billing_csv/legacy.zip'], \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
    }

    public function test_invoice_pdf_embeds_japanese_font_with_fresh_storage(): void
    {
        $this->master();
        $this->plan();
        $this->child->update(['name' => '請求確認児童']);
        $invoice = $this->invoice($this->calculate());

        $originalStorage = storage_path();
        $temporaryStorage = sys_get_temp_dir().'/ucrm-invoice-test-'.bin2hex(random_bytes(8));
        \Illuminate\Support\Facades\File::ensureDirectoryExists($temporaryStorage.'/framework/cache');

        try {
            $this->app->useStoragePath($temporaryStorage);
            $disk = \Illuminate\Support\Facades\Storage::fake('local');
            $path = app(\App\Services\Billing\GuardianInvoicePdfService::class)->generateInvoice($invoice);
            $pdf = $disk->get($path);

            $this->assertStringStartsWith('%PDF-', $pdf);
            $this->assertStringContainsString('IPAexGothic', $pdf);
            $this->assertStringContainsString('/FontFile2', $pdf);
            $this->assertSame(609, (int) $invoice->fresh()->total_amount);
        } finally {
            $this->app->useStoragePath($originalStorage);
            \Illuminate\Support\Facades\File::deleteDirectory($temporaryStorage);
        }
    }

    public function test_matching_nonzero_bill_with_zero_family_copayment_can_confirm_and_generate_invoice(): void
    {
        $this->master();
        $this->plan();
        $this->child->recipientCertificates()->update(['is_free_of_charge' => true]);
        $detail = $this->calculate();
        $invoice = $this->invoice($detail);
        $this->loginAdmin();
        $this->patch('/billing/'.$detail->billing_period_id.'/confirm')->assertSessionHasNoErrors()->assertRedirect();
        $this->post('/billing/invoices/generate', ['year_month' => '2026-05'])->assertSessionHasNoErrors()->assertRedirect();
        $this->get('/billing/invoices/'.$invoice->id)->assertOk();
        $this->assertSame(0, (int) $invoice->fresh()->total_amount);
        $this->assertSame(609, (int) $detail->fresh()->total_units);
    }
}
