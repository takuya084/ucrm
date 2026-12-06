<?php
namespace App\Services\Billing;

use App\Models\AuditLog;
use App\Models\BillingChildCase;
use App\Models\BillingPeriod;
use App\Models\BillingWorkflowEvent;
use App\Models\CopaymentCapManagement;
use App\Models\Facility;
use App\Models\GuardianInvoiceCorrectionEvent;
use App\Models\RecipientCertificate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Billing scenes the signed-in user has handled, aggregated on request from existing records.
 *
 * Rules (handoff phase 6-2): only the user themselves may call this, no scores/ranks/rates/comparisons
 * and no counts of mistakes or undo operations. Scenes are aggregated from existing records; the only stored
 * value is the user's own tutorial checklist (users.billing_practice_checks), set by the user themselves.
 * Undo records, reversals and cancellations are therefore ignored.
 */
final class BillingExperience
{
    /** Correction record kinds that count as handling the correction (reversals and cancellations excluded). */
    private const CORRECTION_KINDS = ['opened', 'notified', 'payment', 'refund', 'closed'];

    public function forUser(int $userId): array
    {
        // Retired practice facilities keep the practice name as a prefix (BillingPracticeData::reset).
        $practiceFacilities = Facility::where('name', 'like', BillingPractice::FACILITY.'%')->pluck('id')->map(fn ($id) => (int) $id)->all();
        // scene => ['real' => [subject => true], 'practice' => [subject => true]]
        $found = array_fill_keys(BillingPractice::SCENES, ['real' => [], 'practice' => []]);
        $add = function (string $scene, ?int $facilityId, string $subject) use (&$found, $practiceFacilities) {
            $found[$scene][in_array((int) $facilityId, $practiceFacilities, true) ? 'practice' : 'real'][$subject] = true;
        };

        $this->caseScenes($userId, $add);
        $this->workflowScenes($userId, $add);
        $this->correctionScenes($userId, $add);
        $this->certificateScenes($userId, $add);

        $titles = BillingPractice::scenes();
        $experienced = [];
        foreach (BillingPractice::SCENES as $scene) {
            $count = count($found[$scene]['real']);
            if ($count > 0) $experienced[] = ['scene' => $scene, 'title' => $titles[$scene], 'count' => $count];
        }
        $checked = $this->checked($userId);
        $practice = [];
        foreach (BillingPractice::scenarios() as $key => $scenario) {
            $practice[] = $scenario + ['key' => $key, 'checked' => in_array($key, $checked, true),
                'practiced' => $scenario['scene'] !== null && count($found[$scenario['scene']]['practice']) > 0];
        }

        return ['experienced' => $experienced, 'practice' => $practice, 'all_checked' => collect($practice)->every(fn ($item) => $item['checked']),
            'practice_month' => $month = $this->practiceMonth($userId), 'practice_month_label' => $month ? Carbon::createFromFormat('!Y-m', $month, 'Asia/Tokyo')->format('Y年n月') : null];
    }

    /**
     * The practice month of the user's own practice facility, or null outside the practice environment.
     * BillingPracticeData creates the practice month's billing period first (guardian correction scenario).
     */
    private function practiceMonth(int $userId): ?string
    {
        $facility = User::find($userId)?->staff?->facility;
        if (!$facility || $facility->name !== BillingPractice::FACILITY) return null;

        return BillingPeriod::where('facility_id', $facility->id)->orderBy('id')->value('year_month');
    }

    /** Scenario keys the user marked as learned (their own setting on users.billing_practice_checks). */
    public function checked(int $userId): array
    {
        if (!Schema::hasColumn('users', 'billing_practice_checks')) return [];
        $stored = json_decode((string) User::whereKey($userId)->value('billing_practice_checks'), true);

        return array_values(array_intersect(array_keys(BillingPractice::scenarios()), is_array($stored) ? $stored : []));
    }

    /** Finalised, held and rejected child cases, from the audit log of the user's own updates. */
    private function caseScenes(int $userId, callable $add): void
    {
        $logs = AuditLog::where('user_id', $userId)->where('auditable_type', BillingChildCase::class)
            ->where('action', 'updated')->get(['auditable_id', 'facility_id', 'new_values', 'created_at']);
        if ($logs->isEmpty()) {
            return;
        }
        $cases = BillingChildCase::whereIn('id', $logs->pluck('auditable_id')->unique())->get(['id', 'facility_id', 'year_month'])->keyBy('id');
        foreach ($logs as $log) {
            $case = $cases->get($log->auditable_id);
            if (!$case) {
                continue;
            }
            $new = $log->new_values ?? [];
            $subject = 'case:'.$case->id;
            if (!empty($new['finalized_at'])) {
                // Finalised two or more months after the service month: handled as a late claim.
                $late = Carbon::parse($case->year_month.'-01')->addMonthsNoOverflow(2)->format('Y-m') <= $log->created_at->format('Y-m');
                $add($late ? 'late' : 'ordinary', $case->facility_id, $subject);
            }
            if (array_key_exists('on_hold', $new) && (bool) $new['on_hold']) {
                $add('late', $case->facility_id, $subject);
            }
            if (($new['receipt_status'] ?? null) === 'rejected') {
                $add('rejected', $case->facility_id, $subject);
            }
        }
    }

    /** Cap management results and acceptance results the user recorded (undo records excluded). */
    private function workflowScenes(int $userId, callable $add): void
    {
        if (!Schema::hasTable('billing_workflow_events')) {
            return;
        }
        $events = BillingWorkflowEvent::where('actor_id', $userId)
            ->where(fn ($q) => $q->where('event_key', 'like', 'result:%')->orWhere('event_key', 'like', 'result_sent:%')->orWhere('event_key', 'acceptance'))
            ->get(['facility_id', 'year_month', 'event_key', 'child_id', 'payload']);
        foreach ($events as $event) {
            $payload = $event->payload ?? [];
            $subject = $event->facility_id.':'.$event->year_month.':'.$event->child_id;
            if ($event->event_key === 'acceptance') {
                if (($payload['receipt_status'] ?? null) === 'rejected') {
                    $add('rejected', $event->facility_id, 'acceptance:'.$event->facility_id.':'.$event->year_month);
                }
                continue;
            }
            if (!($payload['done'] ?? false)) {
                continue;
            }
            if (str_starts_with($event->event_key, 'result_sent:')) {
                $add('cap_self', $event->facility_id, $subject);
                continue;
            }
            // A result recorded without this facility's own cap management record was received from another manager.
            $selfManaged = CopaymentCapManagement::where('managing_facility_id', $event->facility_id)->where('child_id', $event->child_id)
                ->where('year_month', $event->year_month)->exists();
            if (!$selfManaged) {
                $add('cap_other', $event->facility_id, $subject);
            }
        }
    }

    /** Guardian invoice corrections the user recorded. */
    private function correctionScenes(int $userId, callable $add): void
    {
        if (!Schema::hasTable('guardian_invoice_correction_events')) {
            return;
        }
        GuardianInvoiceCorrectionEvent::where('actor_id', $userId)->whereIn('kind', self::CORRECTION_KINDS)
            ->get(['facility_id', 'guardian_invoice_id'])
            ->each(fn ($e) => $add('guardian_correction', $e->facility_id, 'invoice:'.$e->guardian_invoice_id));
    }

    /** Certificate renewals (a new certificate for a child who already had one) and supply quantity fixes. */
    private function certificateScenes(int $userId, callable $add): void
    {
        $logs = AuditLog::where('user_id', $userId)->where('auditable_type', RecipientCertificate::class)
            ->whereIn('action', ['created', 'updated'])->get(['auditable_id', 'facility_id', 'action', 'new_values']);
        if ($logs->isEmpty()) {
            return;
        }
        $certificates = RecipientCertificate::whereIn('id', $logs->pluck('auditable_id')->unique())->get(['id', 'child_id'])->keyBy('id');
        foreach ($logs as $log) {
            $certificate = $certificates->get($log->auditable_id);
            if (!$certificate) {
                continue;
            }
            $subject = 'certificate:'.$certificate->id;
            if ($log->action === 'created') {
                $renewal = RecipientCertificate::where('child_id', $certificate->child_id)->where('id', '<', $certificate->id)->exists();
                if ($renewal) {
                    $add('certificate_renewal', $log->facility_id, $subject);
                }
            } elseif (array_key_exists('monthly_limit', $log->new_values ?? [])) {
                $add('quantity', $log->facility_id, $subject);
            }
        }
    }
}
