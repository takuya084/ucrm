<?php
namespace Tests\Feature;
use App\Models\{Child,Facility,RecipientCertificate,SupportPlan};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class PrivacyRelationsTest extends TestCase
{
    use RefreshDatabase;
    public function test_guardian_line_contact_is_encrypted_in_the_database_and_audit_record(): void {
        $guardian=\App\Models\Guardian::create(['name'=>'連絡先テスト','line_id'=>'private-line-contact-ABC']);
        $pdo=\Illuminate\Support\Facades\DB::connection()->getPdo();
        $raw=$pdo->query('SELECT line_id FROM guardians WHERE id='.(int)$guardian->id)->fetchColumn();
        $this->assertStringStartsWith(\App\Privacy\Cipher::PREFIX,$raw);$this->assertSame('private-line-contact-ABC',$guardian->fresh()->line_id);
        $audit=$pdo->query('SELECT new_values FROM audit_logs ORDER BY id DESC LIMIT 1')->fetchColumn();
        $this->assertStringStartsWith(\App\Privacy\Cipher::PREFIX,$audit);$this->assertStringNotContainsString('private-line-contact-ABC',$audit);
    }
    public function test_latest_relations_use_logical_dates_for_lazy_and_eager_loading(): void {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-01','Asia/Tokyo'));
        $facility=Facility::create(['name'=>'非公開事業所','facility_code'=>'1310000001','service_type'=>'houday','area_unit_price'=>10,'capacity_per_day'=>10]);
        $child=Child::create(['facility_id'=>$facility->id,'name'=>'非公開児童','contract_status'=>'active']);
        $new=RecipientCertificate::create(['child_id'=>$child->id,'valid_from'=>'2026-10-01','status'=>'active']);
        RecipientCertificate::create(['child_id'=>$child->id,'valid_from'=>'2025-01-01','valid_to'=>'2026-09-30','status'=>'active']);
        $plan=SupportPlan::create(['child_id'=>$child->id,'plan_date'=>'2026-10-01']);
        SupportPlan::create(['child_id'=>$child->id,'plan_date'=>'2025-01-01']);
        $this->assertSame([$new->id],RecipientCertificate::whereBetween('valid_from',[\Carbon\Carbon::parse('2026-10-01'),\Carbon\Carbon::parse('2026-10-01')->endOfDay()])->pluck('id')->all());
        $this->assertSame([$new->id],RecipientCertificate::where('valid_from','>=',\Carbon\Carbon::parse('2026-10-01'))->pluck('id')->all());
        $this->assertSame($new->id,$child->fresh()->activeRecipientCertificate->id);
        $this->assertSame($plan->id,$child->fresh()->latestSupportPlan->id);
        $loaded=Child::with(['activeRecipientCertificate','latestSupportPlan'])->findOrFail($child->id);
        $this->assertSame($new->id,$loaded->activeRecipientCertificate->id);$this->assertSame($plan->id,$loaded->latestSupportPlan->id);
        // A future expired/pending entry must not hide the certificate valid today.
        RecipientCertificate::create(['child_id'=>$child->id,'valid_from'=>'2027-01-01','status'=>'expired']);
        $this->assertSame($new->id,$child->fresh()->activeRecipientCertificate->id);
        $this->assertSame($new->id,Child::with('activeRecipientCertificate')->findOrFail($child->id)->activeRecipientCertificate->id);
        $this->travelBack();
    }
}
