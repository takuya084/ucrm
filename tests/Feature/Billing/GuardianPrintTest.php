<?php
namespace Tests\Feature\Billing;

use App\Models\{Facility, Guardian, Staff, UsageRecord, User};
use App\Services\Billing\{GuardianPdfMerger, GuardianPrintService, PerformanceRecordPdfService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Bus, File, Storage, View};
use Tests\TestCase;

class GuardianPrintTest extends TestCase
{
    use RefreshDatabase;
    private Facility $facility;
    private array $fixture;
    protected function setUp(): void
    {
        parent::setUp(); Bus::fake(); Storage::fake('local');
        $this->facility=Facility::create(['name'=>'架空印刷事業所','capacity_per_day'=>10,'area_unit_price'=>10,'billing_type'=>'free','is_active'=>true]);
        $admin=User::factory()->create();
        Staff::create(['facility_id'=>$this->facility->id,'user_id'=>$admin->id,'name'=>'架空印刷管理者','role'=>'admin','is_active'=>true]);
        $this->actingAs($admin);
        require_once base_path('tests/Fixtures/guardian-print.php');
        $this->fixture=guardianPrintFixture($this->facility);
    }
    private function input(array $changes=[]): array
    {
        return $changes+['year_month'=>'2026-07','child_ids'=>array_map(fn($c)=>$c->id,$this->fixture['children']),
            'types'=>array_keys(GuardianPrintService::TYPES),'grouping'=>'child'];
    }
    private function preview(array $input): array
    {
        return $this->postJson('/billing/guardian-print/preview',$input)->assertOk()->json();
    }
    public function test_same_name_children_keep_all_documents_and_both_sort_orders(): void
    {
        $this->fixture['children'][1]->update(['name'=>$this->fixture['children'][0]->name]);
        $child=$this->preview($this->input());
        $this->assertSame(7,$child['ready']);$this->assertSame(1,$child['skipped']);$this->assertSame(0,$child['blocked']);
        $this->assertSame(['performance','invoice','receipt','proxy','performance','invoice','receipt','proxy'],array_column($child['rows'],'type'));
        $docs=$this->preview($this->input(['grouping'=>'document']));
        $this->assertSame(['performance','performance','invoice','invoice','receipt','receipt','proxy','proxy'],array_column($docs['rows'],'type'));
        $this->assertSame(2,count(array_unique(array_column($docs['rows'],'child_id'))));
        $this->assertNotSame($child['token'],$docs['token']);
    }
    public function test_performance_only_is_one_printable_pdf_and_cleans_private_temporary_files(): void
    {
        $input=$this->input(['types'=>['performance'],'grouping'=>'document']);$preview=$this->preview($input);
        $response=$this->postJson('/billing/guardian-print/pdf',$input+['token'=>$preview['token']]);
        $response->assertOk()->assertHeader('Content-Type','application/pdf')->assertHeader('X-Print-Documents','2');
        $bytes=$response->streamedContent();$this->assertStringStartsWith('%PDF',$bytes);
        $this->assertSame([],File::directories(Storage::disk('local')->path('guardian-print')));
        $this->assertDatabaseHas('audit_logs',['action'=>'exported_guardian_print','facility_id'=>$this->facility->id]);
    }
    public function test_all_ready_documents_are_merged_and_existing_invoice_paths_and_payments_are_unchanged(): void
    {
        $before=$this->fixture['invoices'][0]->fresh()->getRawOriginal();
        $input=$this->input();$preview=$this->preview($input);
        $file=app(GuardianPrintService::class)->generate($this->facility->id,$input+['token'=>$preview['token']]);
        $this->assertSame(7,$file['documents']);$this->assertGreaterThanOrEqual(7,$file['pages']);
        $this->assertStringStartsWith('%PDF',file_get_contents($file['path']));
        $this->assertSame($before,$this->fixture['invoices'][0]->fresh()->getRawOriginal());
        File::deleteDirectory($file['directory']);
    }
    public function test_unpaid_zero_or_undated_receipts_are_excluded_and_partial_payment_uses_actual_amount(): void
    {
        $seen=[];
        View::creator('billing.receipt-pdf',function($view)use(&$seen){$seen[]=$view->getData()['amount'];});
        $input=$this->input(['types'=>['receipt']]);$preview=$this->preview($input);
        $response=$this->postJson('/billing/guardian-print/pdf',$input+['token'=>$preview['token']])->assertOk();$response->streamedContent();
        $this->assertSame([40],$seen);
        foreach ([['paid_amount'=>0],['paid_amount'=>40,'paid_at'=>null]] as $changes) {
            $this->fixture['invoices'][0]->update($changes);
            $empty=$this->preview($input);$this->assertSame(0,$empty['ready']);
            $this->postJson('/billing/guardian-print/pdf',$input+['token'=>$empty['token']])->assertStatus(422);
        }
    }
    public function test_preview_and_download_refuse_foreign_children_and_ordinary_staff(): void
    {
        $other=Facility::create(['name'=>'架空別事業所','capacity_per_day'=>10]);
        $foreign=\App\Models\Child::create(['facility_id'=>$other->id,'name'=>'架空別児童','contract_status'=>'active']);
        $input=$this->input(['child_ids'=>[$foreign->id]]);
        $this->postJson('/billing/guardian-print/preview',$input)->assertForbidden();
        $this->postJson('/billing/guardian-print/pdf',$input+['token'=>str_repeat('0',64)])->assertForbidden();
        auth()->user()->staff->update(['role'=>'staff']);
        $this->get('/billing/guardian-print?month=2026-07')->assertForbidden();
        $this->postJson('/billing/guardian-print/preview',$this->input())->assertForbidden();
        $this->postJson('/billing/guardian-print/pdf',$this->input()+['token'=>str_repeat('0',64)])->assertForbidden();
    }
    public function test_tampered_or_outdated_preview_is_rejected_before_any_pdf_is_generated(): void
    {
        $input=$this->input(['types'=>['performance']]);$preview=$this->preview($input);
        $this->postJson('/billing/guardian-print/pdf',$input+['token'=>str_repeat('0',64)])->assertStatus(422);
        $this->fixture['children'][0]->update(['name'=>'架空変更後の氏名']);
        $this->postJson('/billing/guardian-print/pdf',$input+['token'=>$preview['token']])->assertStatus(422);
        Storage::disk('local')->assertMissing('guardian-print');
    }
    public function test_edits_during_generation_discard_the_pdf_and_cleanup(): void
    {
        $input=$this->input(['types'=>['performance']]);$preview=$this->preview($input);
        View::creator('billing.performance-record-pdf',function(){
            $this->fixture['children'][0]->update(['name'=>'作成途中に変更された架空氏名']);
        });
        $this->postJson('/billing/guardian-print/pdf',$input+['token'=>$preview['token']])->assertStatus(422);
        $this->assertSame([],File::directories(Storage::disk('local')->path('guardian-print')));
    }
    public function test_missing_invoice_and_unconfirmed_or_stale_billing_block_output(): void
    {
        $this->fixture['invoices'][0]->delete();
        $preview=$this->preview($this->input());$this->assertGreaterThan(0,$preview['blocked']);
        $this->fixture['period']->update(['status'=>'draft']);
        $draft=$this->preview($this->input(['types'=>['performance']]));$this->assertSame(2,$draft['blocked']);
        $this->fixture['period']->update(['status'=>'confirmed']);
        UsageRecord::where('child_id',$this->fixture['children'][0]->id)->first()->update(['check_out_time'=>'16:05']);
        $stale=$this->preview($this->input(['types'=>['performance']]));$this->assertGreaterThan(0,$stale['blocked']);
        $this->postJson('/billing/guardian-print/pdf',$this->input(['types'=>['performance']])+['token'=>$stale['token']])->assertStatus(422);
    }
    public function test_real_performance_dates_and_times_reach_the_printed_calendar_and_null_is_never_now(): void
    {
        $seen=null;View::creator('billing.performance-record-pdf',function($view)use(&$seen){$seen=$view->getData()['rows'];});
        app(PerformanceRecordPdfService::class)->generate($this->fixture['period']->billingDetails()->first());
        $this->assertNotNull($seen[0]['record']);$this->assertSame('15:05',$seen[0]['record']->start_time);
        $this->assertSame('17:05',$seen[0]['record']->end_time);$this->assertNull($seen[1]['record']);
    }
    public function test_invalid_month_empty_types_and_duplicate_children_are_rejected(): void
    {
        foreach ([['year_month'=>'2026-13'],['types'=>[]],['types'=>['unknown']],['child_ids'=>[]],
            ['child_ids'=>[$this->fixture['children'][0]->id,$this->fixture['children'][0]->id]]] as $changes) {
            $this->postJson('/billing/guardian-print/preview',$this->input($changes))->assertStatus(422);
        }
    }
}
