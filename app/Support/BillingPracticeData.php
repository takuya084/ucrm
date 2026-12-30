<?php

namespace App\Support;

use App\Models\{BillingChildCase, Child, ExternalFacility, Facility, Guardian, MonthlyShift, RecipientCertificate, School, ServiceCodeMaster, ShiftEntry, Staff, UsageRecord, User};
use App\Services\Billing\{BillingCalculationService, BillingPractice, GuardianInvoicePdfService};
use Carbon\Carbon;
use Illuminate\Support\Facades\{DB, Hash};
use RuntimeException;

/**
 * Billing practice scenarios (handoff phase 6-1) for the offline demo environment only.
 *
 * - Refuses to run anywhere except the guarded manual demo (same guard as ShiftDemoData) or tests.
 * - Creates fictitious inputs (children, certificates, attendance, shifts). Every billing step is left
 *   for the learner on the billing board, except the starting state of two scenarios: a held previous-month
 *   case (late) and an issued, paid, not yet final invoice (guardian correction).
 * - Never creates service codes: the demo's existing master must already be loaded.
 */
final class BillingPracticeData
{
    public const EMAIL = 'billing-practice-admin@example.invalid';

    public function create(string $month, string $password): array
    {
        $this->guard();
        $this->assertMonth($month, $password);
        if (User::where('email', self::EMAIL)->exists() || Facility::where('name', BillingPractice::FACILITY)->exists()) throw new RuntimeException('demo_already_exists_no_overwrite');
        if (!ServiceCodeMaster::where('service_type', 'houday')->where('category', 'base')->exists()) throw new RuntimeException('service_code_master_missing');

        return DB::transaction(function () use ($month, $password) {
            $first = Carbon::parse($month.'-01');
            $previous = $first->copy()->subMonthNoOverflow();
            $facility = Facility::create(['name' => BillingPractice::FACILITY, 'capacity_per_day' => 10, 'billing_type' => 'free',
                'service_type' => 'houday', 'designated_date' => '2020-04-01', 'is_active' => true]);
            $facility->update(['facility_code' => '9900000001', 'area_category_code' => '01']);

            $staff = [];
            foreach ([['admin', '練習用 事務担当'], ['leader', '練習用 児発管'], ['staff', '練習用 指導員']] as $i => [$role, $name]) {
                $user = User::create(['name' => '【練習】'.$name, 'email' => $i === 0 ? self::EMAIL : 'billing-practice-'.$role.'@example.invalid',
                    'password' => Hash::make($i === 0 ? $password : bin2hex(random_bytes(24)))]);
                $user->forceFill(['email_verified_at' => now()])->save();
                $staff[$role] = Staff::create(['facility_id' => $facility->id, 'user_id' => $user->id, 'name' => $user->name, 'role' => $role, 'is_active' => true]);
            }
            $school = School::create(['facility_id' => $facility->id, 'name' => '【練習】架空小学校', 'school_type' => 'elementary']);
            $partner = ExternalFacility::create(['facility_id' => $facility->id, 'name' => '練習用 連携先事業所', 'facility_number' => '9900000002', 'service_type' => 'after_school']);

            $weekdays = fn (Carbon $start, int $count, int $fromDay = 1, int $toDay = 31) => collect(range($fromDay, min($toDay, $start->daysInMonth)))
                ->map(fn ($d) => $start->copy()->day($d))->reject(fn ($d) => $d->isWeekend())->take($count)->values();

            // [scenario, number of children, attendance dates, certificate overrides]
            $plans = [
                ['ordinary', 2, $weekdays($first, 4), []],
                ['cap_other', 1, $weekdays($first, 4), ['is_cap_management_target' => true, 'cap_managing_external_facility_id' => $partner->id]],
                ['cap_self', 1, $weekdays($first, 4), ['is_cap_management_target' => true, 'cap_managing_facility_id' => $facility->id]],
                ['late', 1, $weekdays($previous, 4), []],
                ['rejected', 1, $weekdays($first, 4), []],
                ['guardian_correction', 1, $weekdays($first, 12), ['copayment_cap_monthly' => 9300]],
                ['certificate_renewal', 1, $weekdays($first, 4), ['valid_to' => $previous->copy()->endOfMonth()->toDateString()]],
                ['quantity', 1, $weekdays($first, 6), ['monthly_limit' => 5]],
            ];
            $scenarios = BillingPractice::scenarios();
            $created = [];
            $serial = 0;
            $shiftDates = [];
            foreach ($plans as [$key, $count, $dates, $certificate]) {
                foreach (range(1, $count) as $n) {
                    $serial++;
                    $child = Child::create(['facility_id' => $facility->id, 'school_id' => $school->id,
                        'name' => sprintf('%s %02d', $scenarios[$key]['child'], $n), 'name_kana' => sprintf('レンシュウ %02d', $serial),
                        'birthdate' => '2017-04-02', 'contract_status' => 'active', 'contract_start_date' => $previous->toDateString()]);
                    $guardian = Guardian::create(['name' => sprintf('【練習】保護者 %02d', $serial)]);
                    $child->guardians()->attach($guardian->id, ['is_primary' => true]);
                    $cert = RecipientCertificate::create($certificate + ['child_id' => $child->id, 'service_type' => 'houday', 'status' => 'active',
                        'valid_from' => $previous->toDateString(), 'valid_to' => $first->copy()->addYear()->endOfMonth()->toDateString(),
                        'certificate_number' => sprintf('99%08d', $serial), 'municipality_code' => '999999', 'monthly_limit' => 15,
                        'copayment_rate' => 10, 'copayment_cap_monthly' => 4600]);
                    if ($key === 'cap_other' || $key === 'cap_self') $cert->externalFacilities()->attach($partner->id);
                    // 練習用の受給者証・事業者記入欄（架空）。決定サービスコードは放デイ基本決定、契約支給量は証の支給量と同じ
                    $cert->update(['decision_service_code' => '631000']);
                    \App\Models\Contract::create(['child_id' => $child->id, 'facility_id' => $facility->id,
                        'contracted_amount' => (int) $cert->monthly_limit, 'contract_start_date' => $previous->toDateString(), 'record_number' => '1']);
                    $child->supportPlans()->create(['plan_date' => $previous->toDateString(), 'valid_from' => $previous->toDateString(), 'planned_duration_minutes' => 120]);
                    foreach ($dates as $date) {
                        UsageRecord::create(['facility_id' => $facility->id, 'child_id' => $child->id, 'date' => $date->toDateString(), 'status' => 'attended',
                            'is_school_day' => true, 'billing_target' => true, 'check_in_time' => '15:00', 'check_out_time' => '17:00',
                            'pickup_done' => true, 'dropoff_done' => true]);
                        DB::table('child_school_days')->insert(['facility_id' => $facility->id, 'child_id' => $child->id,
                            'date' => $date->toDateString(), 'is_school_day' => true, 'created_at' => now(), 'updated_at' => now()]);
                        $shiftDates[$date->toDateString()] = $date;
                    }
                    if ($key === 'late') {
                        BillingChildCase::create(['facility_id' => $facility->id, 'child_id' => $child->id, 'year_month' => $previous->format('Y-m'),
                            'revision' => 1, 'on_hold' => true, 'hold_reason' => '受給者証の原本の確認待ち（練習用）', 'held_at' => now()]);
                    }
                    $created[] = ['scenario' => $key, 'child_id' => $child->id];
                }
            }
            // Ordinary staffing on every attendance date so the practice focuses on the scenario itself.
            $shifts = [];
            foreach ($shiftDates as $day => $date) {
                $shift = $shifts[$date->format('Y-m')] ??= MonthlyShift::create(['facility_id' => $facility->id, 'year' => $date->year, 'month' => $date->month]);
                foreach (['leader', 'staff'] as $role) {
                    ShiftEntry::create(['monthly_shift_id' => $shift->id, 'staff_id' => $staff[$role]->id, 'date' => $day, 'work_type' => '日勤']);
                }
            }

            // "Paid before the amount is final" (the condition handled by the guardian correction path, as in the
            // phase 3 browser scenario): calculate and issue the invoice through the real services, then mark the
            // fictitious payment the scenario describes. Nothing here is finalised or submitted.
            $correction = collect($created)->firstWhere('scenario', 'guardian_correction');
            $required = config('billing_workflow.required');
            config(['billing_workflow.required' => false]); // In-process only, for this synthetic setup.
            try {
                $period = app(BillingCalculationService::class)->calculateMonthlyBilling($facility->id, $month, [$correction['child_id']]);
                $invoices = app(GuardianInvoicePdfService::class)->createInvoicesFromBillingPeriod($period);
            } finally {
                config(['billing_workflow.required' => $required]);
            }
            foreach ($invoices as $invoice) {
                $invoice->update(['paid_amount' => (int) $invoice->total_amount, 'paid_at' => now('Asia/Tokyo')->toDateString(), 'payment_status' => 'paid', 'payment_method' => 'cash']);
            }

            return ['facility_id' => $facility->id, 'email' => self::EMAIL, 'month' => $month, 'children' => $created];
        });
    }

    /**
     * Start the practice over: the current practice facility and its accounts are retired (kept, never deleted),
     * then a fresh set is created with the same login e-mail and a new password.
     *
     * - Nothing is deleted or rewritten except the retired facility's name/active flag and the retired accounts'
     *   e-mail/password, so the old practice records stay intact and unreachable (they can no longer sign in).
     * - The retired facility keeps the practice name as a prefix, so its records still count as practice only.
     */
    public function reset(string $month, string $password): array
    {
        $this->guard();
        $this->assertMonth($month, $password);
        $current = Facility::where('name', BillingPractice::FACILITY)->first();
        if (!$current) throw new RuntimeException('demo_not_found');

        return DB::transaction(function () use ($current, $month, $password) {
            $stamp = now('Asia/Tokyo');
            $current->update(['name' => BillingPractice::FACILITY.'（終了 '.$stamp->format('Y-m-d H:i:s').'）', 'is_active' => false]);
            $userIds = Staff::where('facility_id', $current->id)->pluck('user_id');
            foreach (User::whereIn('id', $userIds)->where('email', 'like', 'billing-practice-%@example.invalid')->get() as $user) {
                $user->forceFill(['email' => 'retired-'.$stamp->format('YmdHis').'-'.$user->id.'-'.$user->email,
                    'password' => Hash::make(bin2hex(random_bytes(24))), 'remember_token' => null])->save();
            }

            // Sign the retired accounts out as well (a changed password does not end an open database session).
            if (config('session.driver') === 'database') DB::table(config('session.table', 'sessions'))->whereIn('user_id', $userIds)->delete();

            return $this->create($month, $password) + ['retired_facility_id' => $current->id];
        });
    }

    /**
     * The practice month must already be over: the board offers closing the attendance only after the last day of
     * the month, so practice data for the current (or a future) month would stop the tutorial at its first step.
     */
    private function assertMonth(string $month, string $password): void
    {
        if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $month) || strlen($password) < 20) throw new RuntimeException('invalid_demo_parameters');
        if ($month >= now('Asia/Tokyo')->format('Y-m')) throw new RuntimeException('practice_month_not_ended');
    }

    /** Same guard as ShiftDemoData: only the offline manual demo (or tests) may create or reset practice data. */
    private function guard(): void
    {
        if (!app()->environment('testing') && !(PHP_SAPI === 'cli' && getenv('MANUAL_DEMO') === '1'
            && getenv('DEMO_APP') === 'u' && @file_get_contents('/opt/manual-demo-marker') === 'local-manual-demo-v1'
            && !is_file(base_path('.env')) && !is_file(base_path('bootstrap/cache/config.php')))) {
            throw new RuntimeException('manual_demo_only');
        }
    }
}
