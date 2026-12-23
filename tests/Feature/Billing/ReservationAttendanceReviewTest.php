<?php

namespace Tests\Feature\Billing;

use App\Models\{BillingPreflightRecord, BillingReservationReason, BillingReservationSnapshot, Child, Facility, Staff, UsageRecord, User};
use App\Services\Billing\{BillingBoard, BillingPreflight, ReservationAttendanceDifference, ReservationAttendanceReview};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, Http};
use Tests\TestCase;

final class ReservationAttendanceReviewTest extends TestCase
{
    use RefreshDatabase;

    private const MONTH = '2026-07';
    private Facility $facility;
    private array $fixture;
    private Child $child;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        config(['services.houkago_plus.base_url' => 'https://reservations.example.test']);
        $this->travelTo(Carbon::parse('2026-08-02 10:00', 'Asia/Tokyo'));
        $this->facility = Facility::create(['designated_date' => '2020-04-01', 'service_type' => 'houday', 'name' => '架空事業所', 'facility_code' => '1234567890', 'capacity_per_day' => 10,
            'area_unit_price' => 10, 'yoyaku_business_id' => 700, 'yoyaku_api_token' => 'fixture-token']);
        $this->actingAs($this->staff($this->facility));
        require_once base_path('tests/Fixtures/guardian-print.php');
        $this->fixture = guardianPrintFixture($this->facility);
        $this->child = $this->fixture['children'][0];
        $this->child->update(['yoyaku_user_id' => 123]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function staff(Facility $facility): User
    {
        $user = User::factory()->create();
        Staff::create(['facility_id' => $facility->id, 'user_id' => $user->id, 'name' => '架空担当者', 'role' => 'admin', 'is_active' => true]);
        return $user;
    }

    private function reviewed(): array
    {
        return collect(app(ReservationAttendanceReview::class)->forMonth($this->facility, self::MONTH, focus: $this->child->id)['rows'])
            ->where('child_id', $this->child->id)->keyBy('date')->all();
    }

    private function snapshot(array $days): void
    {
        BillingReservationSnapshot::updateOrCreate(['facility_id' => $this->facility->id, 'year_month' => self::MONTH], [
            'evidence' => ['scope' => app(ReservationAttendanceReview::class)->scope($this->facility), 'days' => $days],
        ]);
    }

    private function day(array $times = [], bool $known = true): array
    {
        return ['status' => 'loaded', 'bookings' => $times ? [123 => [$times]] : [], 'verified_accounts' => $known ? [123] : []];
    }

    public function test_connection_failure_is_not_an_empty_schedule_or_an_http_error(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*/api/users*' => Http::response([['id' => 123]]),
            '*2026-07-01*' => Http::failedConnection(), '*' => Http::response([], 503)]);
        $this->postJson(route('billing.reservation-review.refresh'), ['month' => self::MONTH, 'child_id' => $this->child->id])->assertRedirect();
        $snapshot = BillingReservationSnapshot::sole()->evidence['days'];
        $this->assertSame('connection', $snapshot['2026-07-01']['cause']);
        $this->assertSame('fetch', $snapshot['2026-07-02']['cause']);
        $this->assertSame('unavailable', $this->reviewed()['2026-07-01']['status']);
        $this->assertSame(['2026-07-01'], app(ReservationAttendanceReview::class)->forMonth($this->facility, self::MONTH)['offline']);
    }

    public function test_common_checks_count_distinct_children_and_preserve_individual_and_archived_evidence(): void
    {
        $date = '2026-07-01';
        $scope = fn ($key) => ['area'=>'reduction','code'=>'reduction_review_required','date'=>null,'level'=>'unknown','reason'=>$key];
        $row = ['id'=>1,'service_type'=>'houday','past'=>false,'reductionKeys'=>['plan'=>'plan','rolling'=>'rolling_2026-06','staff'=>'staff'],
            'checks'=>[$scope('plan'), $scope('rolling'), $scope('staff'),
            ['area'=>'reservation','date'=>$date,'code'=>'unavailable','level'=>'unknown','reason'=>null]]];
        $groups = collect(\App\Services\Billing\BillingFocus::common([$row, ['id'=>2]+$row, $row, ['past'=>true,'id'=>3]+$row], self::MONTH))->keyBy('key');
        $this->assertCount(2, $groups);
        $this->assertSame(2, $groups['reservation']['count']);
        $this->assertSame(['rolling'=>'month','staff'=>'facility'], $groups['reduction:houday']['items']);
        $this->assertFalse($groups['reduction:houday']['blocks']);
    }

    public function test_only_verified_empty_reservations_count_as_missing(): void
    {
        $this->assertSame('not_checked', $this->reviewed()['2026-07-01']['status']);
        $this->snapshot(['2026-07-01' => ['status' => 'failed']]);
        $this->assertSame('unavailable', $this->reviewed()['2026-07-01']['status']);
        $this->snapshot(['2026-07-01' => $this->day(known: false)]);
        $this->assertSame('account_unconfirmed', $this->reviewed()['2026-07-01']['status']);
        $this->snapshot(['2026-07-01' => $this->day()]);
        $this->assertSame('missing_booking', $this->reviewed()['2026-07-01']['status']);
        $this->facility->update(['yoyaku_api_token' => 'rotated-fixture-token']);
        $this->assertSame('not_checked', $this->reviewed()['2026-07-01']['status']);
    }

    public function test_reads_facility_scoped_service_times_and_preserves_unknown_legacy_times(): void
    {
        $actual = UsageRecord::where('child_id', $this->child->id)->sole();
        foreach (['2026-07-04', '2026-07-05', '2026-07-06', '2026-07-07'] as $date) {
            $actual->replicate()->fill(['date' => $date])->save();
        }
        Http::preventStrayRequests();
        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer fixture-token'));
            $this->assertSame(700, (int) $request['business_id']);
            if (str_contains($request->url(), '/api/users')) {
                return Http::response([['id' => 123, 'name' => '架空の個人名']]);
            }
            $this->assertSame(1, (int) $request['include_service_times']);
            return match ($request['date']) {
                '2026-07-01' => Http::response([['user_id' => 123, 'pickup_time' => '14:30', 'dropoff_time' => '17:30']]),
                '2026-07-02' => Http::response([], 503),
                '2026-07-03' => Http::response([['user_id' => null]]),
                '2026-07-04' => Http::response([['user_id' => 123, 'pickup_time' => '14:30', 'dropoff_time' => '18:30',
                    'service_start_time' => '15:00', 'service_end_time' => '17:20']]),
                '2026-07-05' => Http::response([['user_id' => 123, 'service_start_time' => null, 'service_end_time' => null]]),
                '2026-07-06' => Http::response([['user_id' => 123, 'service_start_time' => '18:00', 'service_end_time' => '15:00']]),
                '2026-07-07' => Http::response([['user_id' => 123, 'service_start_time' => '15:00', 'dropoff_time' => '17:20']]),
                default => Http::response([]),
            };
        });
        $this->postJson(route('billing.reservation-review.refresh'), ['month' => self::MONTH, 'child_id' => $this->child->id])->assertRedirect();
        Http::assertSentCount(32);
        $rows = $this->reviewed();
        foreach (['2026-07-01', '2026-07-05', '2026-07-06', '2026-07-07'] as $date) {
            $this->assertSame('booking_time_unconfirmed', $rows[$date]['status']);
            $this->assertNull($rows[$date]['booked_start']);
            $this->assertNull($rows[$date]['booked_end']);
        }
        $this->assertSame('time_difference', $rows['2026-07-04']['status']);
        $this->assertSame(5, $rows['2026-07-04']['start_offset']);
        $this->assertSame(-15, $rows['2026-07-04']['end_offset']);
        $snapshot = BillingReservationSnapshot::sole();
        $this->assertSame('failed', $snapshot->evidence['days']['2026-07-02']['status']);
        $this->assertSame('failed', $snapshot->evidence['days']['2026-07-03']['status']);
        $this->assertSame([123], $snapshot->evidence['days']['2026-07-04']['verified_accounts']);
        $this->assertStringNotContainsString('架空の個人名', json_encode($snapshot->evidence, JSON_UNESCAPED_UNICODE));
    }

    public function test_booking_without_actual_and_placeholder_and_recorded_absence_are_distinct(): void
    {
        $dates = ['2026-07-01', '2026-07-02', '2026-07-03', '2026-07-04'];
        $this->snapshot(array_fill_keys($dates, $this->day(['start' => '15:00', 'end' => '17:00'])));
        UsageRecord::where('child_id', $this->child->id)->update(['check_in_time' => null, 'check_out_time' => null]);
        UsageRecord::create(['facility_id' => $this->facility->id, 'child_id' => $this->child->id, 'date' => $dates[2], 'status' => 'absent_notice']);
        UsageRecord::create(['facility_id' => $this->facility->id, 'child_id' => $this->child->id, 'date' => $dates[3], 'status' => 'attended', 'check_in_time' => '15:00']);
        $this->assertSame(['missing_actual', 'missing_actual', 'booked_absent', 'actual_time_unconfirmed'], array_column($this->reviewed(), 'status'));
        $board = app(BillingBoard::class)->state($this->facility->id, self::MONTH);
        $this->assertSame(3, $board['reservation_review']['alerts']);
    }

    public function test_daily_sync_refreshes_linked_facilities_in_the_previous_and_current_month(): void
    {
        $this->facility->update(['is_active' => true]);
        $unlinked = Facility::create(['name' => '架空別事業所', 'is_active' => true, 'yoyaku_business_id' => 701, 'yoyaku_api_token' => 'unused-token']);
        Http::preventStrayRequests();
        Http::fake(fn (\Illuminate\Http\Client\Request $request) => str_contains($request->url(), '/api/users')
            ? Http::response([['id' => 123]]) : Http::response([]));
        $this->app['auth']->guard()->forgetUser();

        $this->artisan('yoyaku:refresh-billing-reservations')->assertSuccessful();
        Http::assertSentCount(35);
        Http::assertNotSent(fn (\Illuminate\Http\Client\Request $request) => (int) $request['business_id'] !== 700);
        $this->assertDatabaseHas('billing_reservation_snapshots', ['facility_id' => $this->facility->id, 'year_month' => '2026-08']);
        $this->assertDatabaseMissing('billing_reservation_snapshots', ['facility_id' => $unlinked->id]);
        $this->assertDatabaseHas('audit_logs', ['facility_id' => $this->facility->id, 'user_id' => null]);
        $this->assertSame('missing_booking', $this->reviewed()['2026-07-01']['status']);
    }

    public function test_reserved_use_window_uses_signed_start_and_end_offsets_without_guessing(): void
    {
        $this->snapshot(['2026-07-01' => $this->day(['start' => null, 'end' => null, 'pickup_time' => '14:45', 'dropoff_time' => '17:30'])]);
        $unknown = $this->reviewed()['2026-07-01'];
        $this->assertSame('booking_time_unconfirmed', $unknown['status']);
        $this->assertNull($unknown['start_offset']);
        $this->assertNull($unknown['booked_start']);
        $this->snapshot(['2026-07-01' => $this->day(['start' => '15:00', 'end' => '17:20'])]);
        $different = $this->reviewed()['2026-07-01'];
        $this->assertSame(5, $different['start_offset']);
        $this->assertSame(-15, $different['end_offset']);
        $this->assertTrue($different['billing_review']);
        $parallelShift = app(ReservationAttendanceDifference::class)->assess('reserved', ['start' => '15:00', 'end' => '17:00'],
            ['status' => 'attended', 'billing_target' => true, 'check_in_time' => '15:05', 'check_out_time' => '17:05']);
        $this->assertSame('time_difference', $parallelShift['status']);
        $this->assertFalse($parallelShift['billing_review']);
    }

    public function test_reason_history_is_scoped_and_rejects_stale_writes_without_touching_finances(): void
    {
        $this->snapshot(['2026-07-01' => $this->day(['start' => '15:00', 'end' => '17:20'])]);
        $period = $this->fixture['period'];
        $invoice = $this->fixture['invoices'][0];
        $actual = UsageRecord::where('child_id', $this->child->id)->sole();
        $before = [$period->fresh()->getRawOriginal(), $invoice->fresh()->getRawOriginal(), $actual->fresh()->getRawOriginal()];
        $row = $this->reviewed()['2026-07-01'];
        $url = route('billing.reservation-review.reason');
        $data = ['month' => self::MONTH, 'child_id' => $this->child->id, 'date' => '2026-07-01', 'basis' => $row['basis'],
            'revision' => 0, 'reason' => '架空の理由'];
        $this->postJson($url, $data)->assertRedirect();
        $entry = BillingReservationReason::sole();
        $this->assertStringNotContainsString('架空の理由', $entry->getRawOriginal('evidence'));
        $this->assertSame('架空の理由', $this->reviewed()['2026-07-01']['reason']);
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame($before, [$period->fresh()->getRawOriginal(), $invoice->fresh()->getRawOriginal(), $actual->fresh()->getRawOriginal()]);
        $this->snapshot(['2026-07-01' => $this->day(['start' => '15:10', 'end' => '17:20'])]);
        $this->assertTrue($this->reviewed()['2026-07-01']['reason_stale']);
        $foreign = Facility::create(['name' => '架空別事業所']);
        $this->actingAs($this->staff($foreign))->postJson($url, $data)->assertNotFound();
        $this->get(route('billing.reservation-review.index', ['month' => self::MONTH, 'child_id' => $this->child->id]))
            ->assertInertia(fn ($page) => $page->has('review.rows', 0));
    }

    public function test_preflight_consistently_uses_current_reservation_reasons_for_single_and_batched_children(): void
    {
        $child = $this->fixture['children'][1];
        $child->update(['yoyaku_user_id' => 124]);
        $period = $this->fixture['period'];
        $period->update(['status' => 'draft']);
        $period->billingDetails()->update(['status' => 'draft']);
        $date = '2026-07-01';
        $book = fn (string $start, string $end) => $this->snapshot([$date => [
            'status' => 'loaded', 'bookings' => [124 => [['start' => $start, 'end' => $end]]], 'verified_accounts' => [124],
        ]]);
        $book('15:00', '17:00');
        $preflight = app(BillingPreflight::class);
        $check = fn (?array $ids = null) => $preflight->assess($this->facility, self::MONTH, $ids)->get($child->id);
        $reservation = fn (array $row) => collect($row['checks'])->where('area', 'reservation')->pluck('code')->values()->all();
        $reason = function () use ($child, $date) {
            $row = collect(app(ReservationAttendanceReview::class)->forMonth($this->facility, self::MONTH, focus: $child->id)['rows'])
                ->where('child_id', $child->id)->firstWhere('date', $date);
            $this->postJson(route('billing.reservation-review.reason'), [
                'month' => self::MONTH, 'child_id' => $child->id, 'date' => $date, 'basis' => $row['basis'],
                'revision' => $row['revision'], 'reason' => '架空の送り迎えの都合による時刻変更',
            ])->assertRedirect();
        };
        $this->assertSame(['time_difference'], $reservation($check()));
        $reason();
        $this->assertSame([], $reservation($check()));
        $this->assertSame($check([$child->id])['basis'], $check()['basis']);
        $preflight->recordFinalization($period, (int) auth()->id());
        $record = BillingPreflightRecord::where('child_id', $child->id)->where('kind', 'finalize')->sole();
        $this->assertSame([], $reservation($record->result));

        $book('15:01', '17:01');
        $this->assertSame(['time_difference'], $reservation($check()));
        $this->assertSame($reservation($check([$child->id])), $reservation($check()));
        $book('15:01', '17:02');
        $reason();
        $this->assertSame(['billing_time_difference'], $reservation($check()));
        $finding = collect($check()['checks'])->firstWhere('code', 'billing_time_difference');
        $this->assertSame('review', $finding['level']);
        $this->assertSame(['start' => '+4', 'end' => '+3'], $finding['values']);
        $this->assertSame('架空の送り迎えの都合による時刻変更', $finding['reason']);
        $this->assertSame($reservation($check([$child->id])), $reservation($check()));
    }
}
