<?php

namespace Tests\Feature\Billing;

use App\Models\AuditLog;
use App\Models\BillingExport;
use App\Models\Child;
use App\Models\Contract;
use App\Models\Facility;
use App\Models\FacilityServiceSetting;
use App\Models\Guardian;
use App\Models\ServiceCodeMaster;
use App\Models\Staff;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\Billing\BillingCalculationService;
use App\Services\Billing\BillingExportBundleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 国の様式による帳票（請求書 様式第一・明細書 様式第二・実績記録票 様式5・上限額管理結果票 様式第18号）。
 *
 * 期待値は、事例の設定（基本報酬604単位×2日、送迎54単位×3回、欠席時対応94単位、単価10円）から手で計算した値と、
 * テスト内で提出用ファイル（ZIP）を直接読んだ値で確かめる。帳票は電子請求データと同じ内容でなければならない。
 */
class NhifOfficialFormTest extends TestCase
{
    use RefreshDatabase, \Tests\ConfirmsAbsenceFixture;

    private const MONTH = '2026-05';

    private Facility $facility;
    private Child $child;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->facility = Facility::create([
            'name' => '架空の放デイ事業所', 'facility_code' => '1310000001', 'service_type' => 'houday', 'address' => '架空市1-2-3', 'tel' => '000-0000-0000',
            'area_unit_price' => 10.00, 'area_category_code' => '20', 'capacity_per_day' => 10,
        ]);
        $this->child = Child::create(['facility_id' => $this->facility->id, 'name' => '架空児童', 'name_kana' => 'カクウジドウ', 'contract_status' => 'active']);
        $guardian = Guardian::create(['name' => '架空保護者', 'name_kana' => 'カクウホゴシャ']);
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
        $this->user = User::factory()->create();
        Staff::create(['user_id' => $this->user->id, 'facility_id' => $this->facility->id, 'name' => '架空職員', 'role' => 'admin', 'is_active' => true]);
    }

    private function code(string $code, int $units, string $category, array $conditions, bool $enable = false): void
    {
        $names = ['631000' => '放デイ基本', '636240' => '放デイ送迎加算１', '636241' => '放デイ送迎加算１', '635495' => '放デイ欠席時対応加算Ⅰ'];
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

    private function period()
    {
        return app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id, self::MONTH)->fresh();
    }

    /** 提出用ZIPのデータレコード（項番1から） */
    private function zipRows(BillingExport $export): array
    {
        $zip = new \ZipArchive();
        $zip->open(Storage::disk('local')->path($export->file_path));
        $rows = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            foreach (explode("\r\n", mb_convert_encoding((string) $zip->getFromIndex($i), 'UTF-8', 'SJIS-win')) as $line) {
                $r = str_getcsv($line);
                if (($r[0] ?? null) === '2') {
                    $rows[] = array_slice($r, 2);
                }
            }
        }
        return $rows;
    }

    public function test_確定前は下書きとして国の様式で表示し一時ファイルを残さない(): void
    {
        $period = $this->period();
        $before = Storage::disk('local')->allFiles();

        $html = $this->actingAs($this->user)->get(route('billing.official-forms', $period->id))->assertOk()->getContent();

        $this->assertSame($before, Storage::disk('local')->allFiles(), '下書きのために作った電子請求データは残さない');
        foreach (['（様式第一）', '障害児通所給付費・入所給付費等請求書', '（様式第二）', '障害児通所給付費・入所給付費等明細書', '（様式5）', '放課後等デイサービス提供実績記録票'] as $title) {
            $this->assertStringContainsString($title, $html);
        }
        $this->assertStringContainsString('確定前の下書き（提出不可）', $html);
        // 604×2 + 54×3 + 94 = 1,464単位、単価10円で14,640円。1割相当額 1,464円は上限4,600円以下
        $this->assertStringContainsString('1,464', $html);
        $this->assertStringContainsString('14,640', $html);
        $this->assertStringContainsString('13,176', $html, '給付費＝14,640−1,464');
        // 明細書・実績記録票は氏名（電子請求データにない）を登録内容から記載し、実績は提供日ごと
        $this->assertStringContainsString('架空児童', $html);
        $this->assertStringContainsString('架空保護者', $html);
        $this->assertStringContainsString('放デイ欠席時対応加算Ⅰ', $html);
        $this->assertMatchesRegularExpression('/>7<\/td><td class="c">木<\/td>/u', $html);
        $this->assertMatchesRegularExpression('/>12<\/td><td class="c">火<\/td><td class="c">欠席<\/td>/u', $html);
        $this->assertStringContainsString('15:30', $html);
        $this->assertNotNull(AuditLog::where('action', 'viewed')->first(), '要配慮個人情報を含む帳票の閲覧を記録する');
        $this->assertStringNotContainsString(resource_path(), $html, '画面にはサーバー内のファイルの場所を出さない（PDF用のフォント指定はPDFだけに使う）');
    }

    public function test_確定後は提出用ファイルと同じ内容を表示し下書きの印を付けない(): void
    {
        $export = app(BillingExportBundleService::class)->generateBundle($this->period(), $this->user->id);
        $rows = $this->zipRows($export);
        $invoice = collect($rows)->first(fn ($r) => $r[0] === 'K112' && $r[1] === '01');
        $sums = collect($rows)->first(fn ($r) => $r[0] === 'K122' && $r[1] === '04');

        $html = $this->actingAs($this->user)->get(route('billing.official-forms', $export->billing_period_id))->assertOk()->getContent();

        $this->assertStringNotContainsString('確定前の下書き（提出不可）', $html);
        $this->assertStringContainsString($export->file_name, $html);
        $this->assertStringContainsString(number_format((int) $invoice[5]).' 円', $html, '請求金額は請求書情報（K112）の項番6');
        $this->assertStringContainsString(number_format((int) $sums[12]), $html, '総費用額は明細書情報（K122 集計）の項番13');
        $this->assertSame('14640', $sums[12]);
    }

    public function test_PDFをダウンロードできる(): void
    {
        $period = $this->period();
        $response = $this->actingAs($this->user)->get(route('billing.official-forms.pdf', $period->id))->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('draft', $response->headers->get('content-disposition'));
        $this->assertNotNull(AuditLog::where('action', 'exported')->first());
    }

    public function test_作れない場合は理由と修正先を示す(): void
    {
        $period = $this->period();
        $this->child->recipientCertificates()->update(['decision_service_code' => null]);
        $this->child->recipientCertificates()->first()->forceFill(['decision_service_code' => null])->save();

        $html = $this->actingAs($this->user)->get(route('billing.official-forms', $period->id))->assertOk()->getContent();
        $this->assertStringContainsString('まだ帳票を作れません。', $html);
        $this->assertStringNotContainsString('（様式第一）', $html);
        $this->actingAs($this->user)->get(route('billing.official-forms.pdf', $period->id))->assertStatus(422);
    }

    public function test_partial_inspection_is_scoped_and_does_not_change_the_claim(): void
    {
        $period=$this->period();
        $other=Child::create(['name'=>'架空の未登録児童','facility_id'=>$this->facility->id,'contract_status'=>'active']);
        $bad=$period->billingDetails()->sole()->replicate();
        $bad->child_id=$other->id;
        $bad->recipient_certificate_id=null;
        $bad->save();
        $before=$period->billingDetails()->get()->toArray();
        $this->child->update(['name'=>str_repeat('長い児童名',8)]);
        $html=$this->actingAs($this->user)->get(route('billing.official-forms',$period))->assertOk()->getContent();
        $this->assertStringContainsString('一部のみ表示・提出不可',$html);
        $this->assertStringContainsString('架空の未登録児童',$html);
        $this->assertStringContainsString(str_repeat('長い児童名',8),$html);
        $this->assertStringContainsString('（様式第二）',$html);
        $this->assertStringNotContainsString('（様式第一）',$html);
        $this->get(route('billing.official-forms.pdf',$period))->assertOk()->assertHeader('content-type','application/pdf');
        $forms=app(\App\Services\Billing\Nhif\OfficialForms::class)->draft($period);
        $print=view('billing.nhif-official-forms',['forms'=>$forms,'pdf'=>true,'pdfUrl'=>null])->render();
        $nameLines=implode('<br>',mb_str_split(str_repeat('長い児童名',8),12));
        $this->assertGreaterThanOrEqual(2,substr_count($print,$nameLines));
        $this->assertSame($before,$period->fresh()->billingDetails()->get()->toArray());
        $this->assertDatabaseCount('billing_exports',0);
        $this->assertTrue($period->fresh()->isDraft());
    }

    public function test_他の事業所の帳票は見られない(): void
    {
        $period = $this->period();
        $other = Facility::create(['name' => '架空別事業所', 'facility_code' => '1310000002']);
        $user = User::factory()->create();
        Staff::create(['user_id' => $user->id, 'facility_id' => $other->id, 'name' => '架空別職員', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user)->get(route('billing.official-forms', $period->id))->assertForbidden();
        $this->actingAs($user)->get(route('billing.official-forms.pdf', $period->id))->assertForbidden();
    }
}
