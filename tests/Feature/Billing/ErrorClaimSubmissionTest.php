<?php

namespace Tests\Feature\Billing;

use App\Models\AuditLog;
use App\Models\ErrorClaim;
use App\Models\Facility;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ErrorClaimSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private ErrorClaim $claim;
    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-07 12:00', 'Asia/Tokyo'));
        $facility = Facility::create(['designated_date' => '2020-04-01', 'service_type' => 'houday', 'name' => '【架空】申立施設', 'facility_code' => '1234567890',
            'area_category_code' => '01', 'capacity_per_day' => 10, 'area_unit_price' => 10,
            'billing_type' => 'free', 'is_active' => true]);
        $this->actor = User::factory()->create();
        Staff::create(['facility_id' => $facility->id, 'user_id' => $this->actor->id,
            'name' => '【架空】請求担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->actor);
        require_once base_path('tests/Fixtures/guardian-print.php');
        $fixture = guardianPrintFixture($facility, 2);
        $detail = $fixture['period']->billingDetails()->firstOrFail();
        $this->claim = ErrorClaim::create(['facility_id' => $facility->id, 'child_id' => $detail->child_id,
            'billing_detail_id' => $detail->id, 'original_year_month' => '2026-07',
            'claim_type' => 'partial_correction', 'reason' => '【架空】訂正理由', 'status' => 'draft']);
    }

    public function test_download_and_repeat_download_preserve_submission_state_and_csv(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $before = $this->claim->fresh()->getRawOriginal();
        foreach ([1, 2] as $attempt) {
            $response = $this->get(route('billing.error-claims.export'))->assertOk()->assertDownload();
            $contents = mb_convert_encoding($response->streamedContent(), 'UTF-8', 'SJIS-win');
            $this->assertStringContainsString('【架空】訂正理由', $contents);
            $this->assertSame($before, $this->claim->fresh()->getRawOriginal());
        }
    }

    public function test_review_link_filters_the_list_without_changing_the_export_scope(): void
    {
        $earlier = $this->claim->replicate();
        $earlier->original_year_month = '2026-06';
        $earlier->reason = '【架空】前月の申立';
        $earlier->save();

        $this->get(route('billing.error-claims.index', [
            'month' => '2026-07', 'child_id' => $this->claim->child_id,
        ]))->assertInertia(fn (Assert $page) => $page
            ->where('filtered', true)
            ->has('claims.data', 1)
            ->where('claims.data.0.id', $this->claim->id));

        \Illuminate\Support\Facades\Storage::fake('local');
        $download = $this->get(route('billing.error-claims.export', ['month' => '2026-07']))
            ->assertOk()->assertDownload();
        $contents = mb_convert_encoding($download->streamedContent(), 'UTF-8', 'SJIS-win');
        $this->assertStringContainsString('【架空】前月の申立', $contents);
    }

    public function test_only_explicit_record_creates_one_encrypted_confirmation(): void
    {
        $other = $this->claim->replicate();
        $other->save();
        $url = route('billing.error-claims.submission', $this->claim);
        $data = ['submission_date' => '2026-08-11', 'submission_reference' => '【架空】申立控えA'];
        $this->post($url, [])->assertSessionHasErrors(['submission_date', 'submission_reference']);
        $this->assertSame('draft', $this->claim->fresh()->status);
        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->post($url, $data)->assertSessionHasNoErrors();
        $saved = $this->claim->fresh();
        $this->assertSame('submitted', $saved->status);
        $this->assertSame($this->actor->id, (int) $saved->submission_recorded_by);
        $this->assertSame($data['submission_reference'], $saved->submission_reference);
        $this->assertNotSame($data['submission_reference'], $saved->getRawOriginal('submission_reference'));
        $this->assertSame('draft', $other->fresh()->status);
        $this->assertSame(1, AuditLog::where('action', 'error_claim.submission_recorded')->count());
        $this->post($url, array_merge($data, ['submission_reference' => '別の控え']))->assertSessionHasErrors('submission_date');
        $this->assertSame($data['submission_reference'], $saved->fresh()->submission_reference);
    }

    public function test_legacy_date_is_retained_and_receipt_status_is_not_inferred(): void
    {
        $this->claim->update(['status' => 'submitted', 'submitted_at' => '2026-08-05 12:34:56']);
        $this->get(route('billing.error-claims.index'))->assertInertia(fn (Assert $page) => $page
            ->where('claims.data.0.display_status', '提出状況を確認')->where('claims.data.0.can_record_submission', true));
        $this->post(route('billing.error-claims.submission', $this->claim),
            ['submission_date' => '2026-08-10', 'submission_reference' => '【架空】控え'])->assertSessionHasNoErrors();
        $this->assertSame('2026-08-05 12:34:56', $this->claim->fresh()->getRawOriginal('submitted_at'));
        $this->get(route('billing.error-claims.index'))->assertInertia(fn (Assert $page) => $page
            ->where('claims.data.0.submission_date', '2026-08-10')->where('claims.data.0.can_record_submission', false));
    }

    public function test_other_facilities_and_final_outcomes_are_protected(): void
    {
        $url = route('billing.error-claims.submission', $this->claim);
        $data = ['submission_date' => '2026-08-11', 'submission_reference' => '【架空】控え'];
        foreach (['accepted', 'rejected'] as $status) {
            $this->claim->update(['status' => $status]);
            $this->post($url, $data)->assertSessionHasErrors('submission_date');
            $this->assertSame($status, $this->claim->fresh()->status);
        }
        $other = Facility::create(['name' => '【架空】別施設', 'facility_code' => '1234567891']);
        $user = User::factory()->create();
        Staff::create(['facility_id' => $other->id, 'user_id' => $user->id, 'role' => 'admin',
            'name' => '【架空】別担当', 'is_active' => true]);
        $this->actingAs($user)->post($url, $data)->assertForbidden();
        $this->assertDatabaseCount('error_claims', 1);
        $this->assertNull(DB::table('error_claims')->value('submission_date'));
    }
}
