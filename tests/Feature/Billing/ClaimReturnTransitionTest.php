<?php

namespace Tests\Feature\Billing;

use App\Models\AuditLog;
use App\Models\Child;
use App\Models\ClaimReturn;
use App\Models\Facility;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ClaimReturnTransitionTest extends TestCase
{
    use RefreshDatabase;

    public function test_return_records_actual_dates_in_order_and_retains_audit_history(): void
    {
        $this->travelTo(Carbon::parse('2026-12-07 12:00', 'Asia/Tokyo'));
        $facility = Facility::create(['name' => '架空事業所', 'facility_code' => '1234567890', 'billing_type' => 'free']);
        $staff = User::factory()->create();
        Staff::create(['facility_id' => $facility->id, 'user_id' => $staff->id, 'name' => '架空担当', 'role' => 'admin', 'is_active' => true]);
        $child = Child::create(['facility_id' => $facility->id, 'name' => '架空児童', 'contract_status' => 'active']);
        $record = ClaimReturn::create(['facility_id' => $facility->id, 'child_id' => $child->id,
            'year_month' => '2026-10', 'status' => 'returned', 'received_at' => '2026-11-20']);
        $url = route('billing.returns.transition', $record);
        $this->actingAs($staff)->post($url, ['action' => 'mark_resolved', 'date' => '2026-12-05'])->assertSessionHasErrors('action');
        $this->post($url, ['action' => 'start_resubmit'])->assertSessionHasNoErrors();
        $this->post($url, ['action' => 'mark_resubmitted'])->assertSessionHasErrors('date');
        $this->post($url, ['action' => 'mark_resubmitted', 'date' => '2026-11-19'])->assertSessionHasErrors('date');
        $this->post($url, ['action' => 'mark_resubmitted', 'date' => '2026-12-08'])->assertSessionHasErrors('date');
        $send = ['action' => 'mark_resubmitted', 'date' => '2026-12-01'];
        $this->post($url, $send)->assertSessionHasNoErrors();
        $this->post($url, $send)->assertSessionHasNoErrors();
        $this->post($url, ['action' => 'mark_resolved', 'date' => '2026-11-30'])->assertSessionHasErrors('date');
        $this->post($url, ['action' => 'mark_resolved', 'date' => '2026-12-05'])->assertSessionHasNoErrors();
        $this->get(route('billing.returns.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('returns.data.0.resubmission_date', '2026-12-01')
            ->where('returns.data.0.resolution_date', '2026-12-05'));
        $revert = ['action' => 'revert', 'expected_status' => 'resolved'];
        $this->post($url, $revert)->assertSessionHasNoErrors();
        $this->post($url, $revert)->assertSessionHasErrors('action');
        $this->assertSame('resubmitted', $record->fresh()->status);
        $this->assertSame('2026-12-01', $record->fresh()->resubmitted_at->toDateString());
        $this->assertSame(4, AuditLog::where('action', 'claim_return.status_changed')->where('auditable_id', $record->id)->count());

        $other = Facility::create(['name' => '架空別施設', 'facility_code' => '1234567891', 'billing_type' => 'free']);
        $otherStaff = User::factory()->create();
        Staff::create(['facility_id' => $other->id, 'user_id' => $otherStaff->id, 'name' => '別担当', 'role' => 'admin', 'is_active' => true]);
        $this->actingAs($otherStaff)->post($url, ['action' => 'mark_resolved', 'date' => '2026-12-06'])->assertForbidden();
        $this->assertSame('resubmitted', $record->fresh()->status);
    }
}
