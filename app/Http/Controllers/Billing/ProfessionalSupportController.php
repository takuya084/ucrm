<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\{BillingPeriod, Child, Facility, ProfessionalSupportMonth, ProfessionalSupportPlan, ProfessionalSupportSession, Staff, StaffQualification, SupportRecord, UsageRecord};
use App\Services\Billing\{BillingClaimScope, BillingMonth, ProfessionalSupportBilling};
use App\Services\TransportEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\{Rule, ValidationException};
use Inertia\Inertia;

final class ProfessionalSupportController extends Controller
{
    public function index(Request $request, ProfessionalSupportBilling $billing)
    {
        $facility = $this->facilityId();
        $month = BillingMonth::resolve($request, true);
        $childId = $request->validate(['child_id' => ['nullable', 'integer']])['child_id'] ?? null;
        $children = Child::where('facility_id', $facility)->orderBy('name_kana')->get(['id', 'name']);
        $child = $childId ? $children->firstWhere('id', (int) $childId) : null;
        abort_if($childId && !$child, 404);
        $data = null;
        if ($child) {
            $review = $billing->assessMonth($facility, $month, $child->id);
            $period = BillingPeriod::where('facility_id', $facility)->where('year_month', $month)->first();
            $detail = $period?->billingDetails()->where('child_id', $child->id)->first();
            $editable = $this->editable($facility, $month, $child->id);
            $usage = UsageRecord::where('facility_id', $facility)->where('child_id', $child->id)
                ->where('date', 'like', $month.'%')->orderBy('date')->get(['id', 'date', 'status']);
            $records = SupportRecord::where('child_id', $child->id)->whereIn('usage_record_id', $usage->pluck('id'))
                ->get(['id', 'usage_record_id'])->groupBy('usage_record_id');
            $sessions = ProfessionalSupportSession::whereIn('usage_record_id', $usage->pluck('id'))->get()->keyBy('usage_record_id');
            $supportPlans = $child->supportPlans()->orderByDesc('plan_date')->get(['id', 'plan_date']);
            $plans = ProfessionalSupportPlan::whereIn('support_plan_id', $supportPlans->pluck('id'))->orderByDesc('valid_from')->get();
            $data = [
                'editable' => $editable,
                'plannedDays' => ProfessionalSupportMonth::where(['facility_id' => $facility, 'child_id' => $child->id, 'month' => $month])->value('planned_days'),
                'attendanceDays' => $usage->where('status', 'attended')->count(),
                'limits' => $review['limits'],
                'issues' => $review['issues'],
                'differences' => $editable && $detail ? $billing->differences($detail, $review['charges']) : [],
                'usage' => $usage->map(fn ($row) => [
                    'id' => $row->id, 'date' => $row->date->toDateString(), 'status' => $row->status,
                    'records' => $records->get($row->id, collect())->pluck('id'),
                    'session' => $sessions->get($row->id),
                    'expected' => isset($review['charges'][$row->id]),
                ]),
                'staff' => Staff::where('facility_id', $facility)->whereHas('qualifications', fn ($q) => $q->whereIn('qualification', ProfessionalSupportBilling::QUALIFICATIONS))
                    ->with('qualifications')->orderBy('name')->get(['id', 'name'])->map(fn ($staff) => [
                        'id' => $staff->id, 'name' => $staff->name, 'qualifications' => $staff->qualifications->pluck('qualification'),
                    ]),
                'supportPlans' => $supportPlans,
                'plans' => $plans,
            ];
        }

        return Inertia::render('Billing/ProfessionalSupport', [
            'month' => $month, 'children' => $children, 'childId' => $child?->id, 'data' => $data,
            'qualifications' => collect(StaffQualification::TYPES)->only(ProfessionalSupportBilling::QUALIFICATIONS)->map(fn ($type) => $type['name']),
            'domains' => ProfessionalSupportBilling::DOMAINS,
        ]);
    }

    public function plan(Request $request)
    {
        $values = $request->validate([
            ...$this->contextRules(), ...$this->qualificationRules(),
            'support_plan_id' => ['required', 'integer'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
            'authored_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'explained_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:authored_on', 'before_or_equal:today'],
            'consented_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:explained_on', 'before_or_equal:today'],
            'domains' => ['required', 'array', 'min:1', 'max:5'],
            'domains.*' => ['distinct', Rule::in(array_keys(ProfessionalSupportBilling::DOMAINS))],
            'content' => ['required', 'string', 'max:3000'],
        ]);
        return $this->save($values, function (Child $child) use ($values) {
            $plan = $child->supportPlans()->findOrFail($values['support_plan_id']);
            abort_unless($values['valid_from'] <= $values['month'].'-'.Carbon::parse($values['month'].'-01')->daysInMonth
                && $values['valid_to'] >= $values['month'].'-01', 422, '選択した利用月に有効な期間を入力してください。');
            $this->assertQualification($child->facility_id, $values);
            ProfessionalSupportPlan::create(collect($values)->only(['support_plan_id', 'staff_id', 'valid_from', 'valid_to', 'explained_on', 'consented_on'])->all()
                + ['evidence' => collect($values)->only(['qualification', 'qualification_reference', 'five_years_verified', 'authored_on', 'domains', 'content'])->all()]);
        });
    }

    public function session(Request $request)
    {
        $values = $request->validate([
            ...$this->contextRules(), ...$this->qualificationRules(),
            'usage_record_id' => ['required', 'integer'],
            'support_record_id' => ['required', 'integer'],
            'professional_support_plan_id' => ['required', 'integer'],
            'start' => ['required', 'date_format:H:i'],
            'end' => ['required', 'date_format:H:i', 'after:start'],
            'content' => ['required', 'string', 'max:3000'],
            'delivery' => ['required', 'in:individual,small_group,combined_groups'],
            'group_verified' => ['required', 'boolean'],
            'claim_choice' => ['required', 'in:auto,include,exclude'],
        ]);
        return $this->save($values, function (Child $child) use ($values) {
            $usage = UsageRecord::where('facility_id', $child->facility_id)->where('child_id', $child->id)
                ->where('date', 'like', $values['month'].'%')->findOrFail($values['usage_record_id']);
            abort_unless($usage->status === 'attended' && $usage->date->toDateString() <= now('Asia/Tokyo')->toDateString(), 422);
            SupportRecord::where('child_id', $child->id)->where('usage_record_id', $usage->id)
                ->whereDate('date', $usage->date->toDateString())->findOrFail($values['support_record_id']);
            ProfessionalSupportPlan::whereHas('supportPlan', fn ($q) => $q->where('child_id', $child->id))
                ->findOrFail($values['professional_support_plan_id']);
            $this->assertQualification($child->facility_id, $values);
            ProfessionalSupportSession::updateOrCreate(['usage_record_id' => $usage->id],
                collect($values)->only(['professional_support_plan_id', 'support_record_id', 'staff_id', 'claim_choice'])->all()
                + ['evidence' => collect($values)->only(['qualification', 'qualification_reference', 'five_years_verified', 'start', 'end', 'content', 'delivery', 'group_verified'])->all()]);
        });
    }

    public function month(Request $request)
    {
        $values = $request->validate($this->contextRules() + ['planned_days' => ['required', 'integer', 'min:0', 'max:31']]);
        return $this->save($values, function (Child $child) use ($values) {
            abort_if($values['planned_days'] > Carbon::parse($values['month'].'-01')->daysInMonth, 422);
            ProfessionalSupportMonth::updateOrCreate(
                ['facility_id' => $child->facility_id, 'child_id' => $child->id, 'month' => $values['month']],
                ['planned_days' => $values['planned_days']]);
        });
    }

    private function contextRules(): array
    {
        return ['month' => ['required', 'date_format:Y-m'], 'child_id' => ['required', 'integer']];
    }

    private function qualificationRules(): array
    {
        return [
            'staff_id' => ['required', 'integer'],
            'qualification' => ['required', Rule::in(ProfessionalSupportBilling::QUALIFICATIONS)],
            'qualification_reference' => ['required', 'string', 'max:250'],
            'five_years_verified' => ['required', 'boolean'],
        ];
    }

    private function assertQualification(int $facility, array $values): void
    {
        if (!ProfessionalSupportBilling::qualifies($facility, $values['staff_id'], $values)) {
            throw ValidationException::withMessages(['qualification' => '職員資格の登録と実施・作成時点の資格根拠を確認してください。保育士・児童指導員は資格取得・任用後の児童福祉事業での実務経験が5年以上必要です。']);
        }
    }

    private function editable(int $facility, string $month, int $child): bool
    {
        return ProfessionalSupportBilling::covers($month) && !BillingClaimScope::locked($facility, $month, $child)
            && !TransportEvidence::paid($facility, $child, $month);
    }

    private function save(array $values, callable $write)
    {
        $facility = $this->facilityId();
        DB::transaction(function () use ($facility, $values, $write) {
            Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
            $child = Child::where('facility_id', $facility)->findOrFail($values['child_id']);
            abort_unless($this->editable($facility, $values['month'], $child->id), 423);
            $write($child);
        });
        return to_route('billing.professional-support.index', ['month' => $values['month'], 'child_id' => $values['child_id']])
            ->with(['message' => '専門的支援の確認資料を保存しました。', 'status' => 'success']);
    }
}
