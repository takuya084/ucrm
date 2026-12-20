<?php

namespace Tests\Feature\Billing;

use App\Exceptions\BillingIssueException;
use App\Models\AuditLog;
use App\Models\Child;
use App\Models\CopaymentCapDetail;
use App\Models\CopaymentCapManagement;
use App\Models\Facility;
use App\Models\Guardian;
use App\Models\NhifCapResultEvent;
use App\Models\Staff;
use App\Models\User;
use App\Services\Billing\Nhif\CapResultRevision;
use App\Services\Billing\NhifCsvExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 上限額管理結果票（K411）の作成区分。期待値は事業所編 2.1.3.4（障害児）※1・(7) から:
 *   新規 … 当該サービス提供年月の中で初めて送付する場合、返戻となった結果票を再提出する場合
 *   修正 … 一度決定した結果票の内容に変更が発生し、再度送付する場合
 *   取消 … 一度決定した情報自体を取り消す場合（基本情報レコードのみ）
 */
class NhifCapResultRevisionTest extends TestCase
{
    use RefreshDatabase;

    private Facility $facility;
    private CopaymentCapManagement $mgmt;
    private CopaymentCapDetail $own;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->facility = Facility::create(['name' => 'テスト事業所', 'facility_code' => '1310000001', 'service_type' => 'houday', 'area_unit_price' => 10.00, 'area_category_code' => '20']);
        $child = Child::create(['facility_id' => $this->facility->id, 'name' => 'テスト児童', 'name_kana' => 'テストジドウ', 'contract_status' => 'active']);
        $guardian = Guardian::create(['name' => 'テスト保護者', 'name_kana' => 'テストホゴシャ']);
        $child->guardians()->attach($guardian->id, ['is_primary' => true, 'priority_order' => 1]);
        $child->recipientCertificates()->create(['certificate_number' => '1234567890', 'status' => 'active', 'valid_from' => '2026-04-01',
            'monthly_limit' => 23, 'copayment_cap_monthly' => 4600, 'service_type' => 'houday', 'municipality_code' => '131059', 'decision_service_code' => '631000']);
        $this->mgmt = CopaymentCapManagement::create(['child_id' => $child->id, 'year_month' => '2026-05', 'managing_facility_id' => $this->facility->id,
            'cap_amount' => 4600, 'total_copayment' => 6000, 'adjusted_copayment' => 4600, 'management_result' => '3', 'status' => 'confirmed']);
        $this->own = CopaymentCapDetail::create(['copayment_cap_management_id' => $this->mgmt->id, 'facility_id' => $this->facility->id, 'billable_facility_type' => Facility::class,
            'billable_facility_id' => $this->facility->id, 'facility_name' => 'テスト事業所', 'total_amount' => 40000, 'copayment_amount' => 4000, 'adjusted_amount' => 4000, 'is_managing_facility' => true]);
        $this->user = User::factory()->create();
        Staff::create(['user_id' => $this->user->id, 'facility_id' => $this->facility->id, 'name' => '架空職員', 'role' => 'admin', 'is_active' => true]);
    }

    /** 結果票を作成し、作成の記録を残す（単独ダウンロードと同じ）。返り値は [作成区分, 明細レコード数] */
    private function generate(): array
    {
        $csv = app(NhifCsvExportService::class);
        $path = $csv->generateCapManagementCsv($this->facility->id, '2026-05');
        if ($path === null) {
            return [null, 0];
        }
        foreach ($csv->capGenerated as $item) {
            app(CapResultRevision::class)->recordGenerated($item['management'], $item['category'], $item['content'], $item['sha256'], null, $this->user->id);
        }
        $rows = array_map(fn ($l) => array_slice(str_getcsv($l), 2), array_filter(explode("\r\n", mb_convert_encoding(Storage::disk('local')->get($path), 'UTF-8', 'SJIS-win'))));
        $k411 = array_values(array_filter($rows, fn ($r) => ($r[0] ?? null) === 'K411'));
        return [$k411[0][3], count(array_filter($k411, fn ($r) => $r[1] === '02'))];
    }

    private function event(string $kind, ?string $reason = null, string $date = '2026-06-10')
    {
        $this->actingAs($this->user);
        return $this->postJson(route('billing.cap-management.nhif-events.store', $this->mgmt->id), ['kind' => $kind, 'date' => $date, 'reason' => $reason]);
    }

    private function blockedWith(string $issue): void
    {
        try {
            $this->generate();
            $this->fail('作成区分が決まらない結果票は作らない: '.$issue);
        } catch (BillingIssueException $e) {
            $this->assertSame($issue, $e->issueCode);
        }
    }

    public function test_初めて送付する結果票は新規で、作成しただけでは送付にならない(): void
    {
        $this->assertSame(['1', 1], $this->generate());
        // 送付を記録していない（ダウンロードしただけ）なら、作り直しても新規
        $this->assertSame(['1', 1], $this->generate());
    }

    public function test_送付後に結果が記録されていなければ作らない_受付済みで審査中も作らない(): void
    {
        $this->generate();
        $this->event('sent')->assertRedirect();
        $this->blockedWith('nhif_cap_result_outcome_unknown');
        $this->event('accepted')->assertRedirect();
        $this->blockedWith('nhif_cap_result_under_review');
    }

    public function test_返戻された結果票の再提出は新規_受付できなかった送付は同じ区分で作り直す(): void
    {
        $this->generate();
        $this->event('sent');
        $this->event('returned', '架空の返戻理由')->assertRedirect();
        $this->assertSame(['1', 1], $this->generate());
        $this->event('sent');
        $this->event('rejected')->assertRedirect();
        $this->assertSame(['1', 1], $this->generate());
    }

    public function test_決定後に内容が同じなら送らず_変わったら理由を記録して修正(): void
    {
        $this->generate();
        $this->event('sent');
        $this->event('decided')->assertRedirect();
        $this->assertSame([null, 0], $this->generate(), '決定済みの内容と同じ結果票は送付しない');

        $this->own->update(['copayment_amount' => 3000, 'adjusted_amount' => 3000]);
        $this->blockedWith('nhif_cap_result_revision_reason_required');
        $this->event('revision_requested')->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->event('revision_requested', '他事業所の負担額の訂正')->assertRedirect();
        $this->assertSame(['2', 1], $this->generate(), '修正は基本情報レコード単位に修正後の最新レコード（明細を含む）');
    }

    public function test_決定した結果票の取消は基本情報レコードのみ_決定前は取り消せない(): void
    {
        $this->generate();
        $this->event('cancel_requested', '架空の取消理由')->assertUnprocessable();
        $this->event('sent');
        $this->event('decided');
        $this->event('cancel_requested', '上限額管理の対象外と判明')->assertRedirect();
        $this->assertSame(['3', 0], $this->generate());
        // 取消が決定した後は送付しない（同じファイルに取消と新規を入れない）
        $this->event('sent');
        $this->event('decided');
        $this->assertSame([null, 0], $this->generate());
    }

    public function test_起きた順でない記録は残さず_記録は追記専用で監査ログに残る(): void
    {
        $this->event('decided')->assertUnprocessable();
        $this->event('sent')->assertUnprocessable();
        $this->generate();
        $this->event('sent')->assertRedirect();
        $this->event('decided')->assertRedirect();
        $this->event('returned', '架空')->assertUnprocessable();

        $event = NhifCapResultEvent::where('kind', 'decided')->sole();
        $this->assertNotNull(AuditLog::where('action', 'billing.cap_result_decided')->first());
        $this->expectException(\LogicException::class);
        $event->update(['occurred_on' => '2026-06-11']);
    }

    public function test_他の事業所の上限管理には記録できない(): void
    {
        $other = Facility::create(['name' => '架空別事業所', 'facility_code' => '1310000002']);
        $user = User::factory()->create();
        Staff::create(['user_id' => $user->id, 'facility_id' => $other->id, 'name' => '架空別職員', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($user)->postJson(route('billing.cap-management.nhif-events.store', $this->mgmt->id), ['kind' => 'sent', 'date' => '2026-06-10'])->assertForbidden();
        $this->assertSame(0, NhifCapResultEvent::count());
    }

    public function test_上限管理の画面にやりとりと次の作成区分を表示する(): void
    {
        $this->generate();
        $this->event('sent');
        $this->actingAs($this->user)->get(route('billing.cap-management.show', $this->mgmt->id))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Billing/CapManagement/Show')
                ->where('nhif.events.0.kind', 'generated')->where('nhif.events.0.category', '1')
                ->where('nhif.events.1.kind', 'sent')
                ->where('nhif.next.issue.code', 'nhif_cap_result_outcome_unknown')
                ->where('billingGuide.ui.cap_nhif_title', '国保連への上限額管理結果票'));
    }
}
