<?php

namespace Tests\Feature\Billing;

use App\Models\{BillingInterofficeEvidence, Child, ClaimReturn, ErrorClaim, ExternalFacility, Facility, Staff, UsageRecord, User};
use App\Services\Billing\{BillingBoard, BillingWorkflow, InterofficeBillingReview};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, DB};
use Tests\TestCase;

class InterofficeBillingReviewTest extends TestCase
{
    use RefreshDatabase;

    private const MONTH = '2026-07';
    private Facility $facility;
    private Child $child;
    private ExternalFacility $office;
    private User $user;
    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->travelTo(Carbon::parse('2026-08-01 12:00:00', 'Asia/Tokyo'));
        $this->facility = Facility::create(['designated_date' => '2020-04-01', 'service_type' => 'houday', 'name' => '架空事業所', 'facility_code' => '1234567890', 'capacity_per_day' => 10, 'area_unit_price' => 10]);
        $this->user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $this->user->id, 'name' => '担当者', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->user);
        require_once base_path('tests/Fixtures/guardian-print.php');
        $this->fixture = guardianPrintFixture($this->facility);
        $this->child = $this->fixture['children'][0];
        $this->office = $this->office($this->facility, '9876543210');
        $this->child->recipientCertificates()->sole()->externalFacilities()->attach($this->office->id);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function office(Facility $facility, string $number): ExternalFacility
    {
        return ExternalFacility::create(['facility_id' => $facility->id, 'name' => '架空の併用先 '.$number, 'facility_number' => $number, 'service_type' => 'after_school']);
    }

    private function review(): array
    {
        return app(InterofficeBillingReview::class)->forMonth($this->facility->id, self::MONTH, focus: $this->child->id)->get($this->child->id);
    }

    private function url(): string
    {
        return route('billing.interoffice-review.index', ['month' => self::MONTH, 'child_id' => $this->child->id]);
    }

    private function usage(array $values = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(route('billing.interoffice-review.usage'), $values + [
            'month' => self::MONTH, 'child_id' => $this->child->id, 'provider_id' => $this->office->id,
            'revision' => 0, 'status' => 'partial', 'reference' => '架空の受領資料A', 'visits' => [],
        ]);
    }

    private function attendance(string $date, string $status = 'attended'): void
    {
        UsageRecord::create(['child_id' => $this->child->id, 'facility_id' => $this->facility->id, 'date' => $date,
            'status' => $status, 'service_type' => 'houday', 'check_in_time' => '15:05:30', 'check_out_time' => '17:05:30']);
    }

    public function test_compares_service_dates_times_and_monthly_quotas_using_only_known_actuals(): void
    {
        $this->child->recipientCertificates()->sole()->update(['monthly_limit' => 2]);
        $this->attendance('2026-07-02');
        $this->attendance('2026-07-03');
        $this->attendance('2026-07-04', 'absent_notice');
        $this->attendance('2026-07-31');
        $this->usage(['visits' => [
            ['date' => '2026-07-01', 'type' => 'houday'],
            ['date' => '2026-07-01', 'type' => 'visit_support', 'start' => '13:00', 'end' => '15:05'],
            ['date' => '2026-07-02', 'type' => 'visit_support', 'start' => '17:05', 'end' => '17:30'],
            ['date' => '2026-07-03', 'type' => 'visit_support'],
            ['date' => '2026-07-04', 'type' => 'houday'],
        ]])->assertRedirect($this->url());
        $review = $this->review();
        $this->assertSame(['same_day', 'exception', 'time_overlap', 'time_unknown'], array_column($review['same_day'], 'status'));
        $this->assertSame(['2026-07-01', '2026-07-02', '2026-07-03', '2026-07-04', '2026-07-31'], $review['quotas'][0]['dates']);
        $this->assertSame('exceeded', $review['quotas'][0]['status']);
        $this->assertSame('certificate_unknown', $review['quotas'][1]['status']);
        $this->assertSame('partial', $review['usage'][0]['status']);
        $this->get($this->url())->assertInertia(fn ($page) => $page->component('Billing/InterofficeReview')->where('review.quotas.0.limit', 2));
        $board = app(BillingBoard::class)->state($this->facility->id, self::MONTH);
        $this->assertSame($review['count'], $board['interoffice_alerts']);
        $this->assertSame(0, collect($board['rows'])->firstWhere('child_id', $this->fixture['children'][1]->id)['interoffice_alerts']);
    }

    public function test_missing_and_partial_data_are_unknown_and_explicit_zero_is_auditable(): void
    {
        $this->assertSame('unknown', $this->review()['usage'][0]['status']);
        $this->assertSame('usage_unknown', $this->review()['quotas'][0]['status']);
        $this->usage(['status' => 'complete'])->assertUnprocessable()->assertJsonValidationErrors('zero_confirmed');
        $this->usage(['visits' => [['date' => '2026-06-20', 'type' => 'houday']]])->assertUnprocessable()->assertJsonValidationErrors('visits.0.date');
        $this->usage(['visits' => [['date' => '2026-07-30', 'type' => 'houday', 'start' => '15:00']]])->assertUnprocessable()->assertJsonValidationErrors('visits.0.end');
        $this->usage()->assertRedirect();
        $first = BillingInterofficeEvidence::sole();
        $this->assertSame('usage_unknown', $this->review()['quotas'][0]['status']);
        $this->usage(['status' => 'complete', 'zero_confirmed' => true])->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->usage(['status' => 'complete', 'zero_confirmed' => true, 'revision' => $first->id])->assertRedirect();
        $review = $this->review();
        $this->assertSame('within_limit', $review['quotas'][0]['status']);
        $this->assertSame([], $review['usage'][0]['visits']);
        $this->assertSame(['complete', 'partial'], array_column($review['usage'][0]['history'], 'status'));
        $this->assertSame($this->user->name, $review['usage'][0]['history'][0]['actor']);
        $raw = DB::connection()->getPdo()->query('select evidence from billing_interoffice_evidence')->fetchColumn();
        $this->assertStringNotContainsString('架空の受領資料A', $raw);
        $this->assertNotSame(json_encode($first->evidence), $raw);
        $this->assertDatabaseHas('audit_logs', ['facility_id' => $this->facility->id, 'user_id' => $this->user->id, 'auditable_id' => $first->id]);
    }

    public function test_allows_external_only_month_and_detects_a_midmonth_quota_change(): void
    {
        UsageRecord::where('child_id', $this->child->id)->delete();
        $this->fixture['period']->billingDetails()->where('child_id', $this->child->id)->delete();
        $this->fixture['invoices'][0]->delete();
        $this->child->recipientCertificates()->sole()->update(['monthly_limit' => 2, 'valid_to' => '2026-07-15']);
        $this->child->recipientCertificates()->create(['service_type' => 'houday', 'status' => 'active', 'valid_from' => '2026-07-16', 'valid_to' => '2026-08-31', 'monthly_limit' => 3]);
        $this->usage(['status' => 'complete', 'visits' => [['date' => '2026-07-30', 'type' => 'houday']]])->assertRedirect();
        $this->assertSame('certificate_unknown', $this->review()['quotas'][0]['status']);
        $this->assertSame(1, $this->review()['quotas'][0]['days']);
    }

    public function test_compares_each_service_to_its_own_limit(): void
    {
        UsageRecord::where('child_id', $this->child->id)->update(['service_type' => 'houday']);
        $this->child->recipientCertificates()->sole()->update(['monthly_limit' => 1]);
        $this->child->recipientCertificates()->create(['service_type' => 'visit_support', 'status' => 'active',
            'valid_from' => '2026-07-01', 'valid_to' => '2026-07-31', 'monthly_limit' => 2]);
        $this->usage(['status' => 'complete', 'visits' => [
            ['date' => '2026-07-01', 'type' => 'visit_support', 'start' => '13:00', 'end' => '14:00'],
            ['date' => '2026-07-02', 'type' => 'visit_support'],
        ]])->assertRedirect();
        $quotas = collect($this->review()['quotas'])->keyBy('type');
        $this->assertSame('within_limit', $quotas['houday']['status']);
        $this->assertSame(1, $quotas['houday']['days']);
        $this->assertSame('within_limit', $quotas['visit_support']['status']);
        $this->assertSame(2, $quotas['visit_support']['days']);
    }

    public function test_deleting_an_address_book_entry_preserves_historical_evidence(): void
    {
        $this->usage(['status' => 'complete', 'zero_confirmed' => true])->assertRedirect();
        $revision = BillingInterofficeEvidence::sole()->id;
        $this->delete(route('external-facilities.destroy', $this->office->id))->assertRedirect();
        $office = $this->review()['usage'][0];
        $this->assertFalse($office['registered']);
        $this->assertSame($this->office->name, $office['name']);
        $this->assertSame('complete', $office['history'][0]['status']);
        $this->usage(['revision' => $revision])->assertNotFound();
    }

    public function test_deadline_warnings_follow_existing_waiver_and_transfer_evidence(): void
    {
        $this->fixture['period']->update(['status' => 'draft']);
        $this->fixture['period']->billingDetails()->update(['status' => 'draft']);
        $this->child->recipientCertificates()->sole()->update(['is_cap_management_target' => true, 'cap_managing_facility_id' => $this->facility->id, 'copayment_cap_monthly' => 50]);
        $this->fixture['period']->billingDetails()->where('child_id', $this->child->id)->sole()->update(['copayment_cap' => 50, 'copayment_cap_applied' => 50, 'insurance_amount' => 950]);
        $documents = collect($this->review()['documents'])->keyBy('deadline');
        $this->assertTrue($documents['2026-08-03']['alert']);
        $this->assertFalse($documents['2026-08-06']['alert']);
        $this->markTask('actual');
        $this->markTask('list:'.$this->child->id.':'.$this->office->id, ['waived' => true, 'reason' => '架空：自事業所のみで上限到達・不要を通知']);
        $this->travelTo(Carbon::parse('2026-08-05 00:00:00', 'Asia/Tokyo'));
        $documents = collect($this->review()['documents'])->keyBy('deadline');
        $this->assertSame('waived', $documents['2026-08-03']['status']);
        $this->assertFalse($documents['2026-08-03']['alert']);
        $this->assertSame(1, $documents['2026-08-06']['days']);
        $this->assertTrue($documents['2026-08-06']['alert']);
        $this->markTask('result:'.$this->child->id);
        $this->markTask('result_sent:'.$this->child->id.':'.$this->office->id);
        $this->assertSame('recorded', collect($this->review()['documents'])->firstWhere('deadline', '2026-08-06')['status']);
    }

    public function test_external_manager_documents_use_opposite_directions_and_show_overdue_and_near_deadlines(): void
    {
        $this->child->recipientCertificates()->sole()->update(['is_cap_management_target' => true, 'cap_managing_external_facility_id' => $this->office->id]);
        $this->travelTo(Carbon::parse('2026-08-04 00:00:00', 'Asia/Tokyo'));
        $documents = collect($this->review()['documents'])->keyBy('deadline');
        $this->assertSame('利用者負担額一覧表の送付', $documents['2026-08-03']['document']);
        $this->assertSame(-1, $documents['2026-08-03']['days']);
        $this->assertTrue($documents['2026-08-03']['alert']);
        $this->assertSame('利用者負担上限額管理結果票の受領', $documents['2026-08-06']['document']);
        $this->assertSame(2, $documents['2026-08-06']['days']);
        $this->assertTrue($documents['2026-08-06']['alert']);
        $this->fixture['period']->update(['status' => 'draft']);
        $this->fixture['period']->billingDetails()->update(['status' => 'draft']);
        $this->fixture['invoices'][0]->update(['payment_status' => 'unpaid', 'paid_at' => null, 'paid_amount' => 0]);
        $row = app(\App\Services\Billing\BillingPreflight::class)->assess($this->facility, self::MONTH, [$this->child->id])->get($this->child->id);
        $checks = collect($row['checks'])->whereIn('code', ['document_overdue', 'document_due_soon'])->keyBy('code');
        $this->assertSame('review', $checks['document_overdue']['level']);
        $this->assertSame('2026-08-03', $checks['document_overdue']['values']['due']);
        $this->assertSame('review', $checks['document_due_soon']['level']);
        $this->assertSame('2026-08-06', $checks['document_due_soon']['values']['due']);
    }

    public function test_case_contact_preserves_confirmed_and_paid_values_and_separates_facilities(): void
    {
        $period = $this->fixture['period'];
        $detail = $period->billingDetails()->where('child_id', $this->child->id)->sole();
        $detail->update(['status' => 'confirmed']);
        $invoice = $this->fixture['invoices'][0];
        $invoice->update(['paid_amount' => $invoice->total_amount, 'payment_status' => 'paid']);
        $before = [$period->fresh()->getRawOriginal(), $detail->fresh()->getRawOriginal(), $invoice->fresh()->getRawOriginal()];
        $common = ['facility_id' => $this->facility->id, 'child_id' => $this->child->id, 'billing_detail_id' => $detail->id];
        $correction = ErrorClaim::create($common + ['original_year_month' => self::MONTH, 'claim_type' => 'partial_correction', 'reason' => '架空訂正', 'status' => 'draft']);
        $return = ClaimReturn::create($common + ['year_month' => self::MONTH, 'return_code' => 'E005', 'return_reason' => '架空返戻', 'original_amount' => 1000, 'status' => 'returned', 'received_at' => '2026-08-01']);
        $input = ['month' => self::MONTH, 'child_id' => $this->child->id, 'provider_id' => $this->office->id,
            'kind' => 'error_claim', 'case_id' => $correction->id, 'revision' => 0, 'status' => 'awaiting', 'reference' => '架空の連絡控え'];
        $this->postJson(route('billing.interoffice-review.contact'), $input)->assertUnprocessable()->assertJsonValidationErrors('contact_date');
        $this->postJson(route('billing.interoffice-review.contact'), $input + ['contact_date' => '2026-08-01'])->assertRedirect();
        $entry = BillingInterofficeEvidence::sole();
        $this->postJson(route('billing.interoffice-review.contact'), array_replace($input, ['revision' => $entry->id, 'status' => 'completed', 'contact_date' => '2026-08-01']))->assertRedirect();
        $foreign = Facility::create(['name' => '架空別施設']);
        $foreignOffice = $this->office($foreign, '1234567888');
        $this->child->recipientCertificates()->sole()->externalFacilities()->attach($foreignOffice->id);
        $this->usage(['provider_id' => $foreignOffice->id])->assertNotFound();
        $this->postJson(route('billing.interoffice-review.contact'), array_replace($input, ['provider_id' => $foreignOffice->id, 'contact_date' => '2026-08-01']))->assertNotFound();
        $cases = collect($this->review()['corrections'])->keyBy('kind');
        $this->assertSame('pending', $cases['return']['providers'][0]['status']);
        $this->assertSame($return->id, $cases['return']['id']);
        $this->assertSame('completed', $cases['error_claim']['providers'][0]['status']);
        $this->assertSame(['completed', 'awaiting'], array_column($cases['error_claim']['providers'][0]['history'], 'status'));
        $this->assertCount(1, $cases['error_claim']['providers']);
        $this->assertSame($before, [$period->fresh()->getRawOriginal(), $detail->fresh()->getRawOriginal(), $invoice->fresh()->getRawOriginal()]);
        $foreignUser = User::factory()->create();
        Staff::create(['facility_id' => $foreign->id, 'user_id' => $foreignUser->id, 'name' => '別施設の担当者', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($foreignUser)->get($this->url())->assertInertia(fn ($page) => $page->where('review', null)->has('children', 0));
        $this->usage()->assertNotFound();
        $this->actingAs($this->user);
        $this->user->staff->update(['role' => 'staff']);
        $this->get($this->url())->assertForbidden();
        $this->usage()->assertForbidden();
    }

    private function markTask(string $key, array $data = []): void
    {
        $overview = app(BillingWorkflow::class)->overview($this->facility->id, self::MONTH, false);
        $task = collect($overview['steps'])->flatMap(fn ($step) => $step['tasks'])->firstWhere('key', $key);
        $this->postJson(route('billing.workflow.record'), ['month' => self::MONTH, 'key' => $key,
            'token' => $task['token'], 'revision' => $overview['revision'], 'confirmed' => true, 'data' => $data])->assertRedirect();
    }
}
