<?php

namespace Tests\Feature\Billing;

use App\Models\Child;
use App\Models\Contract;
use App\Models\Facility;
use App\Models\RecipientCertificate;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 受給者証の支給決定の区分と事業者記入欄（契約内容）の入力。施設の分離と仕様上の制約を確認する。 */
class NhifContractEntryTest extends TestCase
{
    use RefreshDatabase;

    private Facility $facility;
    private Child $child;
    private RecipientCertificate $certificate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->facility = Facility::create(['name' => '架空事業所', 'facility_code' => '1310000001', 'service_type' => 'houday', 'capacity_per_day' => 10, 'area_unit_price' => 10]);
        $user = User::factory()->create();
        Staff::create(['facility_id' => $this->facility->id, 'user_id' => $user->id, 'name' => '架空担当', 'role' => 'leader', 'is_active' => true]);
        $this->actingAs($user);
        $this->child = Child::create(['facility_id' => $this->facility->id, 'name' => '架空児童', 'contract_status' => 'active']);
        $this->certificate = $this->child->recipientCertificates()->create(['status' => 'active', 'valid_from' => '2026-04-01', 'monthly_limit' => 15, 'service_type' => 'houday']);
    }

    private function contractUrl(?Contract $contract = null): string
    {
        $params = ['child' => $this->child->id, 'certificate' => $this->certificate->id];
        return $contract ? route('children.certificates.contracts.update', $params + ['contract' => $contract->id]) : route('children.certificates.contracts.store', $params);
    }

    public function test_事業者記入欄の契約を登録し修正できる(): void
    {
        $this->post($this->contractUrl(), ['contracted_amount' => 12, 'contract_start_date' => '2026-04-01', 'record_number' => 2])->assertRedirect()->assertSessionHasNoErrors();
        $contract = Contract::sole();
        $this->assertSame([$this->child->id, $this->facility->id, $this->certificate->id, 12, '2026-04-01', '2'],
            [$contract->child_id, $contract->facility_id, $contract->recipient_certificate_id, $contract->contracted_amount, $contract->contract_start_date->format('Y-m-d'), $contract->record_number]);

        $this->patch($this->contractUrl($contract), ['contracted_amount' => 10, 'contract_start_date' => '2026-04-01', 'contract_end_date' => '2026-06-30', 'record_number' => 2, 'first_service_date' => '2026-04-03'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([10, '2026-06-30', '2026-04-03'], [$contract->fresh()->contracted_amount, $contract->fresh()->contract_end_date->format('Y-m-d'), $contract->fresh()->first_service_date->format('Y-m-d')]);
        $this->assertDatabaseHas('audit_logs', ['auditable_type' => Contract::class, 'auditable_id' => $contract->id]);

        $this->get(route('children.certificates.edit', ['child' => $this->child->id, 'certificate' => $this->certificate->id]))
            ->assertOk()->assertInertia(fn ($page) => $page->where('contracts.0.contracted_amount', 10)->where('contracts.0.first_service_date', '2026-04-03'));
    }

    public function test_支給量を超える契約と必須項目の欠けた契約は登録できない(): void
    {
        $this->post($this->contractUrl(), ['contracted_amount' => 16, 'contract_start_date' => '2026-04-01', 'record_number' => 1])->assertSessionHasErrors('contracted_amount');
        $this->post($this->contractUrl(), ['contracted_amount' => 10, 'contract_start_date' => '2026-04-01'])->assertSessionHasErrors('record_number');
        $this->post($this->contractUrl(), ['contracted_amount' => 10, 'contract_start_date' => '2026-04-10', 'contract_end_date' => '2026-04-01', 'record_number' => 1])->assertSessionHasErrors('contract_end_date');
        $this->assertDatabaseCount('contracts', 0);
    }

    public function test_他事業所の児童と別の児童の受給者証には登録できない(): void
    {
        $other = Facility::create(['name' => '他事業所', 'facility_code' => '1310000002', 'service_type' => 'houday', 'capacity_per_day' => 10, 'area_unit_price' => 10]);
        $foreign = Child::create(['facility_id' => $other->id, 'name' => '他児童', 'contract_status' => 'active']);
        $foreignCert = $foreign->recipientCertificates()->create(['status' => 'active', 'valid_from' => '2026-04-01', 'monthly_limit' => 23, 'service_type' => 'houday']);
        $data = ['contracted_amount' => 10, 'contract_start_date' => '2026-04-01', 'record_number' => 1];

        $this->post(route('children.certificates.contracts.store', ['child' => $foreign->id, 'certificate' => $foreignCert->id]), $data)->assertForbidden();
        $this->post(route('children.certificates.contracts.store', ['child' => $this->child->id, 'certificate' => $foreignCert->id]), $data)->assertNotFound();
        $foreignContract = Contract::create($data + ['child_id' => $foreign->id, 'facility_id' => $other->id]);
        $this->patch($this->contractUrl($foreignContract), $data)->assertNotFound();
        $this->assertSame(1, Contract::count());
    }

    public function test_決定サービスコードは仕様書の一覧でサービス種別に合うものだけ登録できる(): void
    {
        $base = ['monthly_limit' => 15, 'status' => 'active', 'valid_from' => '2026-04-01', 'service_type' => 'houday'];
        $url = route('children.certificates.update', ['child' => $this->child->id, 'certificate' => $this->certificate->id]);

        $this->patch($url, $base + ['decision_service_code' => '611000'])->assertSessionHasErrors('decision_service_code');
        $this->patch($url, $base + ['decision_service_code' => '639000'])->assertSessionHasErrors('decision_service_code');
        $this->patch($url, $base + ['decision_service_code' => '632000'])->assertSessionHasNoErrors();
        $this->assertSame('632000', $this->certificate->fresh()->decision_service_code);

        $this->get(route('children.certificates.create', ['child' => $this->child->id]))->assertOk()
            ->assertInertia(fn ($page) => $page->where('decisionCodes', fn ($codes) => collect($codes)->pluck('code')->contains('61C000') && collect($codes)->firstWhere('code', '638000')['service_type'] === 'houday'));
    }

    public function test_受給者証の編集画面は日付を入力欄の形式で渡し保存しても有効期間を消さない(): void
    {
        $this->certificate->update(['valid_to' => '2027-03-31', 'issue_date' => '2026-03-20']);
        $page = $this->get(route('children.certificates.edit', ['child' => $this->child->id, 'certificate' => $this->certificate->id]))->assertOk();
        $page->assertInertia(fn ($p) => $p->where('certificate.valid_from', '2026-04-01')->where('certificate.valid_to', '2027-03-31')->where('certificate.issue_date', '2026-03-20'));

        // 画面が受け取った値のまま、支給決定の区分だけを選んで保存する
        $props = $page->viewData('page')['props']['certificate'];
        $this->patch(route('children.certificates.update', ['child' => $this->child->id, 'certificate' => $this->certificate->id]),
            ['monthly_limit' => 15, 'status' => 'active', 'service_type' => 'houday', 'decision_service_code' => '631000',
             'valid_from' => $props['valid_from'], 'valid_to' => $props['valid_to'], 'issue_date' => $props['issue_date']])->assertSessionHasNoErrors();
        $fresh = $this->certificate->fresh();
        $this->assertSame(['2026-04-01', '2027-03-31', '2026-03-20'], [$fresh->valid_from?->format('Y-m-d'), $fresh->valid_to?->format('Y-m-d'), $fresh->issue_date?->format('Y-m-d')]);
    }

    public function test_画面の選択肢の決定サービスコードは文字列で選んだ値のまま保存できる(): void
    {
        $page = $this->get(route('children.certificates.edit', ['child' => $this->child->id, 'certificate' => $this->certificate->id]))->assertOk();
        $codes = collect($page->viewData('page')['props']['decisionCodes']);
        $this->assertTrue($codes->every(fn ($c) => is_string($c['code'])), '631000 などの数字だけのコードも文字列で渡す（数値になると保存時に「文字列」の検証で止まる）');

        // 画面（JSON）から送られる値のまま保存する
        $this->patchJson(route('children.certificates.update', ['child' => $this->child->id, 'certificate' => $this->certificate->id]),
            ['monthly_limit' => 15, 'status' => 'active', 'service_type' => 'houday', 'valid_from' => '2026-04-01', 'decision_service_code' => $codes->firstWhere('code', '631000')['code'] ?? null])
            ->assertSessionHasNoErrors();
        $this->assertSame('631000', $this->certificate->fresh()->decision_service_code);
    }
}
