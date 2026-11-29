<?php
namespace Tests\Feature;

use App\Jobs\PushYoyakuBooking;
use App\Models\{Child, Facility, UsageRecord};
use App\Services\YoyakuApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, Http};
use Tests\TestCase;

class BookingCancellationTest extends TestCase
{
    use RefreshDatabase;
    private Child $child;
    private Facility $facility;
    protected function setUp(): void
    {
        parent::setUp(); Bus::fake();
        $this->facility=Facility::create(['name'=>'Synthetic A','capacity_per_day'=>10,
            'yoyaku_business_id'=>77,'yoyaku_api_token'=>'synthetic-token','yoyaku_webhook_secret'=>'synthetic-secret']);
        $this->child=Child::create(['facility_id'=>$this->facility->id,'name'=>'Synthetic child',
            'contract_status'=>'active','yoyaku_user_id'=>501]);
        config(['services.houkago_plus.base_url'=>'https://p-yoyaku.example.test']);
    }
    private function record(): UsageRecord
    {
        return UsageRecord::create(['facility_id'=>$this->facility->id,'child_id'=>$this->child->id,
            'date'=>'2026-11-04','status'=>'attended','pickup_done'=>true,'check_in_time'=>'15:00:00']);
    }
    private function send(int $revision,string $event='booking.created')
    {
        $body=['event'=>$event,'business_id'=>77,'sent_at'=>now()->toIso8601String(),
            'data'=>['user_id'=>501,'date'=>'2026-11-04','pickup_time'=>'15:00','booking_revision'=>$revision]];
        $json=json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        return $this->call('POST','/api/webhooks/yoyaku',server:['CONTENT_TYPE'=>'application/json',
            'HTTP_X_YOYAKU_SIGNATURE'=>hash_hmac('sha256',$json,'synthetic-secret')],content:$json);
    }
    public function test_cancelled_record_sends_explicit_cancellation_not_empty_create(): void
    {
        Http::fake(['*'=>Http::response(['ok'=>true,'applied'=>true])]);
        $r=$this->record(); $r->update(['status'=>'cancel']);
        (new PushYoyakuBooking($r->id))->handle(app(YoyakuApiService::class));
        Http::assertSent(fn($q)=>$q->method()==='PUT' && str_ends_with($q->url(),'/api/integration/bookings')
            && $q['cancelled']===true && $q['revision']===1 && $q['pickup_time']===null);
        Http::assertSentCount(1);
    }
    public function test_soft_delete_and_retry_re_read_latest_state_instead_of_old_delete_flag(): void
    {
        Http::fake(['*'=>Http::response(['ok'=>true,'applied'=>true])]);
        $r=$this->record(); $r->delete();
        $job=new PushYoyakuBooking($r->id,true);
        $job->handle(app(YoyakuApiService::class));
        $r->restore(); $job->handle(app(YoyakuApiService::class));
        $requests=Http::recorded();
        $this->assertTrue($requests[0][0]['cancelled']);
        Http::assertSentCount(1);
        $this->assertSame(1, (int) $r->fresh()->yoyaku_sync_revision);
    }
    public function test_failed_delivery_is_not_reported_as_a_success_or_retried_on_legacy_endpoint(): void
    {
        Http::fake(['*'=>Http::response([],503)]);
        $r=$this->record(); $r->update(['status'=>'cancel']);
        try { (new PushYoyakuBooking($r->id))->handle(app(YoyakuApiService::class)); $this->fail('Must fail visibly'); }
        catch (\RuntimeException $e) { $this->assertSame('Booking synchronization failed',$e->getMessage()); }
        Http::assertSentCount(1);
    }
    public function test_deleted_then_delayed_created_notification_does_not_restore_transport(): void
    {
        $this->send(1)->assertOk();
        $this->send(2,'booking.deleted')->assertOk();
        $this->send(1)->assertOk();
        $this->assertFalse(UsageRecord::sole()->pickup_done);
        $this->assertNull(UsageRecord::sole()->check_in_time);
        Bus::assertNotDispatched(PushYoyakuBooking::class);
    }
    public function test_delete_before_create_is_remembered_and_newer_rebooking_is_allowed(): void
    {
        $this->send(2,'booking.deleted')->assertOk();
        $this->send(1)->assertOk();
        $this->assertDatabaseCount('usage_records',0);
        $this->send(3)->assertOk();
        $this->send(2,'booking.deleted')->assertOk();
        $this->assertFalse(UsageRecord::sole()->pickup_done);
    }
    public function test_duplicate_revision_is_idempotent_but_conflicting_payload_is_rejected(): void
    {
        $this->send(1)->assertOk(); $this->send(1)->assertOk();
        $this->assertDatabaseCount('usage_records',1);
        $this->send(1,'booking.deleted')->assertStatus(409);
        $this->assertFalse(UsageRecord::sole()->pickup_done);
    }
    public function test_saving_memo_after_received_cancellation_does_not_recreate_booking(): void
    {
        Http::fake(['*'=>Http::response(['ok'=>true,'applied'=>true])]);
        $this->record();
        $this->send(1,'booking.deleted')->assertOk();
        $record=UsageRecord::sole(); $record->update(['memo'=>'Synthetic memo']);
        (new PushYoyakuBooking($record->id))->handle(app(YoyakuApiService::class));
        Http::assertSent(fn($r)=>$r['cancelled']===true);
    }
    public function test_unlinked_record_sends_nothing(): void
    {
        Http::fake(); $r=$this->record(); $this->child->update(['yoyaku_user_id'=>null]);
        (new PushYoyakuBooking($r->id))->handle(app(YoyakuApiService::class));
        Http::assertNothingSent();
    }
    public function test_in_flight_booking_cannot_restore_locally_deleted_attendance(): void
    {
        $record=$this->record(); $record->delete();
        $this->send(10)->assertOk()->assertJson(['ignored'=>'local cancellation']);
        $this->assertTrue($record->fresh()->trashed());
        $record->restore();
        $this->send(11)->assertOk();
        $this->assertFalse($record->fresh()->trashed());
    }
    public function test_actual_and_billing_edits_never_enqueue_or_send_reservation_times(): void
    {
        Http::fake();
        $record=$this->record();
        $record->update(['check_in_time'=>'15:15', 'check_out_time'=>'18:20',
            'pickup_done'=>true, 'dropoff_done'=>true, 'billing_target'=>false,
            'billing_context'=>['shortening_reason'=>'user'], 'memo'=>'Synthetic actuals']);
        Bus::assertNotDispatched(PushYoyakuBooking::class);
        // Simulate a serialized job that an older app version already queued.
        unserialize(serialize(new PushYoyakuBooking($record->id)))->handle(app(YoyakuApiService::class));
        Http::assertNothingSent();
        $this->assertSame(0,(int)$record->fresh()->yoyaku_sync_revision);
        $record->update(['status'=>'absent_notice']);
        Bus::assertDispatched(PushYoyakuBooking::class);
    }
    public function test_reservation_updates_and_deletion_preserve_recorded_actuals(): void
    {
        $record=$this->record();
        $record->update(['check_out_time'=>'18:20', 'dropoff_done'=>true,
            'billing_context'=>['shortening_reason'=>'user']]);
        foreach ([['booking.created',1], ['booking.updated',2], ['booking.deleted',3]] as [$event,$revision]) {
            $this->send($revision,$event)->assertOk();
            $actual=$record->fresh();
            $this->assertSame('15:00:00',$actual->check_in_time);
            $this->assertSame('18:20',$actual->check_out_time);
            $this->assertTrue($actual->pickup_done);
            $this->assertTrue($actual->dropoff_done);
            $this->assertSame(['shortening_reason'=>'user'],$actual->billing_context);
        }
        Bus::assertNotDispatched(PushYoyakuBooking::class);
    }
    public function test_unversioned_message_cannot_bypass_a_versioned_cancellation(): void
    {
        $this->send(2,'booking.deleted')->assertOk();
        $body=['event'=>'booking.created','business_id'=>77,'sent_at'=>now()->toIso8601String(),
            'data'=>['user_id'=>501,'date'=>'2026-11-04','pickup_time'=>'15:00']];
        $json=json_encode($body,JSON_THROW_ON_ERROR);
        $this->call('POST','/api/webhooks/yoyaku',server:['CONTENT_TYPE'=>'application/json',
            'HTTP_X_YOYAKU_SIGNATURE'=>hash_hmac('sha256',$json,'synthetic-secret')],content:$json)->assertStatus(409);
        $this->assertDatabaseCount('usage_records',0);
    }
}
