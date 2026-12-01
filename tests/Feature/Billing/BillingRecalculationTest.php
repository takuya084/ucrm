<?php
namespace Tests\Feature\Billing;

use App\Models\{BillingDetail,BillingPeriod,Child,ClaimReturn,ErrorClaim,Facility,GuardianInvoice,Staff,UsageRecord,User};
use App\Services\Billing\{BillingCalculationService,GuardianInvoicePdfService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan,DB};
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BillingRecalculationTest extends TestCase
{
    use RefreshDatabase;
    private Facility $facility;
    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->facility=Facility::create(['name'=>'架空再計算確認','facility_code'=>'1234567890','capacity_per_day'=>10,'area_unit_price'=>10,'billing_type'=>'free','is_active'=>true]);
        $user=User::factory()->create();
        Staff::create(['facility_id'=>$this->facility->id,'user_id'=>$user->id,'name'=>'架空確認担当','role'=>'admin','is_active'=>true]);
        $this->actingAs($user);
        require_once base_path('tests/Fixtures/guardian-print.php');
        $this->fixture=guardianPrintFixture($this->facility);
        $this->fixture['period']->update(['status'=>'draft']);
        $this->fixture['period']->billingDetails()->update(['status'=>'draft']);
    }

    private function recalculate(): BillingPeriod
    {
        return app(BillingCalculationService::class)->calculateMonthlyBilling($this->facility->id,'2026-07');
    }

    private function addDay(int $index): void
    {
        $child=$this->fixture['children'][$index];
        $record=UsageRecord::where('child_id',$child->id)->firstOrFail()->replicate();
        $record->date='2026-07-02';$record->save();
        DB::table('child_school_days')->insert(['facility_id'=>$this->facility->id,'child_id'=>$child->id,'date'=>'2026-07-02','is_school_day'=>true,'created_at'=>now(),'updated_at'=>now()]);
    }

    private function histories(): array
    {
        $detail=$this->fixture['period']->billingDetails()->where('child_id',$this->fixture['children'][1]->id)->sole();
        $error=ErrorClaim::create(['facility_id'=>$this->facility->id,'billing_detail_id'=>$detail->id,'original_year_month'=>'2026-07','child_id'=>$detail->child_id,'claim_type'=>'partial_correction','reason'=>'架空の訂正記録','status'=>'draft']);
        $return=ClaimReturn::create(['facility_id'=>$this->facility->id,'billing_detail_id'=>$detail->id,'resubmitted_billing_detail_id'=>$detail->id,'year_month'=>'2026-07','child_id'=>$detail->child_id,'original_amount'=>1000,'status'=>'returned','return_reason'=>'架空の返戻記録']);
        return [$detail,$error,$return];
    }

    private function snapshot(): array
    {
        $result=[];
        foreach(['billing_periods','billing_details','billing_detail_lines','daily_service_records','guardian_invoices','error_claims','claim_returns','audit_logs'] as $table)
            $result[$table]=DB::table($table)->orderBy('id')->get()->toJson();
        return $result;
    }

    public function test_http_recalculation_preserves_referenced_details_invoices_and_correction_history(): void
    {
        [$detail,$error,$return]=$this->histories();
        $errorBefore=$error->fresh()->getRawOriginal();$returnBefore=$return->fresh()->getRawOriginal();
        $invoicesBefore=DB::table('guardian_invoices')->orderBy('id')->get()->toJson();
        $ids=$this->fixture['period']->billingDetails()->orderBy('id')->pluck('id')->all();
        $this->from('/billing?month=2026-07')->post('/billing/calculate',['year_month'=>'2026-07'])
            ->assertRedirect('/billing/'.$this->fixture['period']->id)->assertSessionHasNoErrors();
        $this->assertSame($ids,$this->fixture['period']->billingDetails()->orderBy('id')->pluck('id')->all());
        $this->assertSame($errorBefore,$error->fresh()->getRawOriginal());$this->assertSame($returnBefore,$return->fresh()->getRawOriginal());
        $this->assertSame($invoicesBefore,DB::table('guardian_invoices')->orderBy('id')->get()->toJson());
        $this->assertTrue($error->fresh()->billingDetail->is($detail));
        $this->assertSame([],DB::select('PRAGMA foreign_key_check'));
    }

    public function test_unpaid_invoice_keeps_its_id_payment_metadata_and_extra_charges_when_refreshed_explicitly(): void
    {
        [$detail,$error,$return]=$this->histories();
        $invoice=$this->fixture['invoices'][1];
        $invoice->update(['other_charges'=>250,'total_amount'=>350,'notes'=>'架空の請求メモ','due_date'=>'2026-08-15']);
        $before=$invoice->fresh()->getRawOriginal();$this->addDay(1);$this->recalculate();
        $this->assertSame($detail->id,$invoice->fresh()->billing_detail_id);
        $this->assertSame($before,$invoice->fresh()->getRawOriginal());
        $this->assertSame(200,(int)$detail->fresh()->copayment_amount);
        app(GuardianInvoicePdfService::class)->createInvoicesFromBillingPeriod($this->fixture['period']->fresh());
        $fresh=$invoice->fresh();$this->assertSame($invoice->id,$fresh->id);$this->assertSame(450,(int)$fresh->total_amount);
        $this->assertSame('架空の請求メモ',$fresh->notes);$this->assertSame('2026-08-15',$fresh->due_date->format('Y-m-d'));
        $this->assertSame(40,(int)$this->fixture['invoices'][0]->fresh()->paid_amount);
        $this->assertSame($detail->id,$error->fresh()->billing_detail_id);$this->assertSame($detail->id,$return->fresh()->resubmitted_billing_detail_id);
    }

    public function test_repeated_recalculation_replaces_derived_rows_without_duplicates_or_orphans(): void
    {
        for($i=0;$i<3;$i++)$this->recalculate();
        $this->assertDatabaseCount('billing_details',2);$this->assertDatabaseCount('billing_detail_lines',2);
        $this->assertDatabaseCount('daily_service_records',2);$this->assertDatabaseCount('guardian_invoices',2);
        $this->assertSame(0,DB::table('daily_service_records')->whereNull('billing_detail_id')->count());
        $this->assertSame(0,Artisan::call('privacy:verify'));
        $this->assertTrue(DB::table('audit_logs')->where('action','billing.recalculated')->exists());
    }

    public function test_removing_a_claimed_child_with_history_returns_a_validation_error_and_rolls_back_everything(): void
    {
        $this->histories();UsageRecord::where('child_id',$this->fixture['children'][1]->id)->firstOrFail()->update(['billing_target'=>false]);
        $before=$this->snapshot();
        $this->postJson('/billing/calculate',['year_month'=>'2026-07'])->assertStatus(422)->assertJsonValidationErrors('billing');
        $this->assertSame($before,$this->snapshot());$this->assertDatabaseCount('usage_records',2);
    }

    public function test_obsolete_unreferenced_draft_is_removed_without_removing_original_attendance(): void
    {
        $invoice=$this->fixture['invoices'][1];$id=$invoice->billing_detail_id;$invoice->delete();
        $usage=UsageRecord::where('child_id',$this->fixture['children'][1]->id)->firstOrFail();$usage->update(['billing_target'=>false]);
        $this->recalculate();$this->assertDatabaseMissing('billing_details',['id'=>$id]);
        $this->assertDatabaseCount('daily_service_records',1);$this->assertDatabaseCount('billing_detail_lines',1);
        $this->assertDatabaseCount('usage_records',2);$this->assertFalse($usage->fresh()->billing_target);
    }

    public function test_paid_invoice_amount_change_is_rejected_without_losing_any_existing_record(): void
    {
        $this->addDay(0);$before=$this->snapshot();
        $this->postJson('/billing/calculate',['year_month'=>'2026-07'])->assertStatus(422)->assertJsonValidationErrors('billing');
        $this->assertSame($before,$this->snapshot());$this->assertSame(40,(int)$this->fixture['invoices'][0]->fresh()->paid_amount);
    }

    public function test_another_facility_same_month_is_untouched(): void
    {
        $foreign=Facility::create(['name'=>'架空の別施設']);$child=Child::create(['facility_id'=>$foreign->id,'name'=>'別施設児童','contract_status'=>'active']);
        $period=BillingPeriod::create(['facility_id'=>$foreign->id,'year_month'=>'2026-07','status'=>'draft']);
        $detail=BillingDetail::create(['billing_period_id'=>$period->id,'child_id'=>$child->id,'service_type'=>'houday','total_amount'=>1234]);
        $before=$detail->fresh()->getRawOriginal();$this->recalculate();$this->assertSame($before,$detail->fresh()->getRawOriginal());
    }
    public function test_exact_reported_sequence_retains_two_invoices_including_one_fully_paid_and_audits_recalculation():void
    {
        $invoice=$this->fixture['invoices'][0];$invoice->update(['payment_status'=>'paid','paid_amount'=>$invoice->total_amount,'paid_at'=>'2026-08-01']);
        $before=DB::table('guardian_invoices')->orderBy('id')->get()->toJson();
        $this->assertDatabaseCount('guardian_invoices',2);
        $this->post('/billing/calculate',['year_month'=>'2026-07'])->assertRedirect('/billing/'.$this->fixture['period']->id)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('guardian_invoices',2);$this->assertSame($before,DB::table('guardian_invoices')->orderBy('id')->get()->toJson());
        $audit=\App\Models\AuditLog::where('action','billing.recalculated')->latest('id')->firstOrFail();
        $this->assertCount(2,$audit->old_values['details']);$this->assertCount(2,$audit->new_values['details']);
        $this->assertArrayHasKey('daily_service_records_count',$audit->old_values['details'][0]);
        $this->assertSame([],DB::select('PRAGMA foreign_key_check'));
    }

}
