<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\{AuditLog, BillingMonthlyReductionResolution, BillingPeriod, BillingReductionConfirmation, BillingReductionEvidence, BusinessContinuityPlan, Child, Facility, PreventionCommittee, SelfEvaluation};
use App\Services\Billing\{BillingClaimScope, BillingMonthlyReduction, BillingMonth, BillingReductionReview, BillingReductionRules};
use App\Services\TransportEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\{Rule, ValidationException};
use Inertia\Inertia;

final class BillingReductionController extends Controller
{
    public function index(Request $request, BillingReductionReview $service, BillingMonthlyReduction $monthly)
    {
        $facility = $this->facilityId();
        $month = BillingMonth::resolve($request, true);
        $type = $request->validate(['service_type' => ['nullable', 'in:jidou,houday'], 'child_id' => ['nullable', 'integer']])['service_type'] ?? 'houday';
        $period = BillingPeriod::where('facility_id', $facility)->where('year_month', $month)->first();
        $review = $service->forMonth($facility, $month, $type);
        $children = Child::where('facility_id', $facility)->whereIn('id', array_filter(array_column($review['findings'], 'scope_id')))
            ->orderBy('name_kana')->get(['id', 'name']);
        $selected = $children->firstWhere('id', $request->integer('child_id'));
        abort_if($request->filled('child_id') && !$selected, 404);
        $openMonthly = [];
        $monthlyResults = [];
        if ($period && BillingMonthlyReduction::covers($month)) {
            $details = $period->billingDetails()->where('service_type', $type)
                ->whereIn('child_id', array_keys($review['affected']))
                ->whereNotIn('status', ['confirmed', 'submitted', 'corrected'])->get();
            foreach ($details as $detail) {
                if (TransportEvidence::paid($facility, $detail->child_id, $month)) {
                    continue;
                }
                $result = $monthly->assess($detail, $review);
                $monthlyResults[$detail->child_id] = $result;
                if (in_array($result['state'], ['ambiguous', 'base', 'code'], true)) {
                    $openMonthly[$detail->child_id] = $result['state'];
                }
            }
        }
        $status = null;
        if ($selected) {
            $history = BillingReductionConfirmation::where([
                'facility_id' => $facility, 'review_month' => $month, 'service_type' => $type, 'child_id' => $selected->id,
            ])->latest('id')->get();
            $basis = $service->basis($facility, $month, $selected->id, $type, $review);
            $unknowns = $service->unknowns($review, $selected->id);
            $detail = $period?->billingDetails()->where('child_id', $selected->id)->where('service_type', $type)->first();
            $calculation = $monthlyResults[$selected->id] ?? null;
            $journal = $detail ? $monthly->history($detail)->limit(20)->get()->map(fn ($entry) => $entry->evidence + [
                'id' => $entry->id, 'at' => $entry->created_at->copy()->timezone('Asia/Tokyo')->format('Y-m-d H:i'),
                'current' => ($calculation['state'] ?? null) === 'manual' && $entry->id === $calculation['revision'],
            ])->all() : [];
            $status = [
                'basis' => $basis, 'unknowns' => $unknowns,
                'decision' => $detail ? $service->decision($detail, $review, $calculation) : null,
                'monthly' => $calculation ? $this->monthlyDisplay($calculation) : null, 'monthly_history' => $journal,
                'valid' => $history->isNotEmpty() && hash_equals($history->first()->basis_hash, $basis),
                'editable' => !BillingClaimScope::locked($facility, $month, $selected->id) && !TransportEvidence::paid($facility, $selected->id, $month),
                'history' => $history->map(fn ($entry) => $entry->evidence
                    + ['id' => $entry->id, 'at' => $entry->created_at->copy()->timezone('Asia/Tokyo')->format('Y-m-d H:i')]),
            ];
        }
        $end = Carbon::parse($month.'-01')->endOfMonth();
        $since = $end->copy()->subYear()->startOfDay();
        $evidence = [
            'bcp' => BusinessContinuityPlan::where('facility_id', $facility)->whereDate('established_at', '<=', $end)->pluck('established_at', 'type'),
            'committees' => PreventionCommittee::where('facility_id', $facility)->whereBetween('held_at', [$since, $end])
                ->selectRaw('type, category, COUNT(*) AS total')->groupBy('type', 'category')->get(),
            'evaluation' => SelfEvaluation::where('facility_id', $facility)->whereDate('published_at', '<=', $end)
                ->latest('published_at')->first(['published_at', 'published_url']),
        ];

        return Inertia::render('Billing/ReductionReview', [
            'month' => $month, 'serviceType' => $type, 'labels' => BillingReductionRules::LABELS, 'children' => $children,
            'review' => $review, 'impact' => $service->impact($period, $review, $type), 'evidence' => $evidence,
            'editable' => BillingReductionRules::covers($month) && !$period?->isLocked(),
            'selected' => $selected?->id, 'status' => $status,
            'monthlyOpen' => $children->filter(fn ($child) => isset($openMonthly[$child->id]))
                ->map(fn ($child) => ['id' => $child->id, 'name' => $child->name, 'state' => $openMonthly[$child->id]])->values(),
            'monthlyCopy' => \App\Services\Billing\BillingGuide::all()['ui']['monthly_reduction'],
            'scopeEditable' => BillingReductionRules::covers($month) && (!$period?->isLocked() || !$this->scopeExists($facility, $month)),
        ]);
    }

    public function scope(Request $request)
    {
        $data = $request->validate($this->context() + [
            'designation' => ['required', 'in:standard,center,severe,medical,multi_functional,other,unknown'],
            'units' => ['nullable', 'integer', 'min:1', 'max:100', 'required_if:designation,standard'],
            'capacity' => ['required_if:designation,standard', 'nullable', 'integer', 'min:1', 'max:999'],
            'open_days' => ['required_if:designation,standard', 'nullable', 'integer', 'min:0', 'max:31'],
            'complete' => ['required', 'boolean'],
            'reference' => ['required', 'string', 'max:500'],
        ]);
        $month = Carbon::parse($data['month'].'-01', 'Asia/Tokyo');
        if (($data['open_days'] ?? 0) > $month->daysInMonth
            || ($data['complete'] && !$month->endOfMonth()->lt(now('Asia/Tokyo')))) {
            throw ValidationException::withMessages(['open_days' => '対象月の日数を超えない開所日数を入力し、月終了後に利用実績の照合完了を記録してください。']);
        }

        $fact = collect($data)->except(['month', 'service_type'])->all();
        foreach (['units', 'capacity', 'open_days'] as $field) {
            $fact[$field] = isset($fact[$field]) ? (int) $fact[$field] : null;
        }
        return $this->write($data, 'scope', 0, $fact);
    }

    public function finding(Request $request)
    {
        $data = $request->validate($this->context() + [
            'kind' => ['required', Rule::in(array_diff(array_keys(BillingReductionRules::LABELS), ['capacity']))],
            'child_id' => ['nullable', 'integer', 'required_if:kind,plan', 'prohibited_unless:kind,plan'],
            'state' => ['required', 'in:unknown,compliant,deficient'],
            'first_month' => ['nullable', 'date_format:Y-m', 'required_if:state,deficient', 'before_or_equal:month'],
            'resolved_month' => ['nullable', 'date_format:Y-m', 'after_or_equal:first_month', 'before_or_equal:month'],
            'staff_kind' => ['nullable', 'in:count,assignment'],
            'required_fte' => ['nullable', 'integer', 'min:1', 'max:999999'],
            'actual_fte' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'staff_exception' => ['nullable', 'in:unknown,standard,granted'],
            'reference' => ['required', 'string', 'max:500'],
        ]);
        if ($data['kind'] === 'staff' && $data['state'] === 'deficient'
            && (empty($data['staff_kind']) || ($data['staff_kind'] === 'count'
                && (!isset($data['actual_fte'], $data['required_fte']) || $data['actual_fte'] >= $data['required_fte'])))) {
            throw ValidationException::withMessages(['staff_kind' => '不足した要件か、欠如発生月の必要数と実績数を確認してください。']);
        }

        $fact = collect($data)->except(['month', 'service_type', 'child_id', 'kind'])->all();
        return $this->write($data, $data['kind'], (int) ($data['child_id'] ?? 0), $fact);
    }

    public function confirm(Request $request, BillingReductionReview $service)
    {
        $data = $request->validate($this->context() + [
            'child_id' => ['required', 'integer'],
            'basis' => ['required', 'string', 'size:64'],
            'result' => ['required', 'in:no_additional_reduction'],
            'reason' => ['required', 'string', 'min:12', 'max:1000', 'not_regex:/^(確認済み|確認した|問題なし)[。！\s]*$/u'],
            'reference' => ['required', 'string', 'min:5', 'max:500', 'not_regex:/^(なし|確認済み|不要)[。！\s]*$/u'],
        ]);
        $facility = $this->facilityId();
        $month = $data['month'];
        $type = $data['service_type'];
        $child = (int) $data['child_id'];
        DB::transaction(function () use ($request, $service, $data, $facility, $month, $type, $child) {
            Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
            Child::where('facility_id', $facility)->findOrFail($child);
            abort_if(BillingClaimScope::locked($facility, $month, $child) || TransportEvidence::paid($facility, $child, $month), 423);
            $usage = \App\Models\UsageRecord::where('facility_id', $facility)->where('child_id', $child)
                ->where('date', 'like', $month.'%')->where('status', 'attended')->where('billing_target', true)->exists();
            abort_unless($usage, 404);
            $review = $service->forMonth($facility, $month, $type);
            $unknowns = $service->unknowns($review, $child);
            if (!$unknowns || !hash_equals($service->basis($facility, $month, $child, $type, $review), $data['basis'])) {
                throw ValidationException::withMessages(['basis' => '判定根拠が変わりました。画面を更新して内容を確認してください。']);
            }

            BillingReductionConfirmation::create([
                'facility_id' => $facility, 'review_month' => $month, 'child_id' => $child, 'service_type' => $type,
                'actor_id' => $request->user()->id, 'basis_hash' => $data['basis'],
                'evidence' => [
                    'result' => $data['result'], 'reason' => $data['reason'], 'reference' => $data['reference'],
                    'reviewer' => $request->user()->name, 'unknowns' => $unknowns,
                ],
            ]);
        });

        return to_route('billing.reductions.index', ['month' => $month, 'service_type' => $type, 'child_id' => $child])
            ->with(['message' => '減算判定の確認根拠を記録しました。', 'status' => 'success']);
    }

    public function monthlyResolution(Request $request, BillingReductionReview $service, BillingMonthlyReduction $monthly)
    {
        $data = $request->validate($this->context() + [
            'child_id' => ['required', 'integer'], 'basis' => ['required', 'string', 'size:64'],
            'revision' => ['required', 'integer', 'min:0'],
            'answer_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Tokyo')->toDateString()],
            'authority' => ['required', 'in:designated_authority,nhif'],
            'answered_by' => ['required', 'string', 'min:3', 'max:200'],
            'reference' => ['required', 'string', 'min:5', 'max:500'],
            'reason' => ['required', 'string', 'min:12', 'max:1000', 'not_regex:/^(確認済み|確認した|問題なし)[。！\s]*$/u'],
            'amounts' => ['required', 'array', 'min:1', 'max:4'],
            'amounts.*' => ['required', 'integer', 'min:0'],
            'zero_line_actions' => ['sometimes', 'array', 'max:4'],
            'zero_line_actions.*' => ['required', \Illuminate\Validation\Rule::in(BillingMonthlyReduction::ZERO_LINE_ACTIONS)],
        ]);
        $facility = $this->facilityId();
        $month = $data['month'];
        $type = $data['service_type'];
        $child = (int) $data['child_id'];
        DB::transaction(function () use ($request, $service, $monthly, $data, $facility, $month, $type, $child) {
            Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
            Child::where('facility_id', $facility)->findOrFail($child);
            abort_if(BillingClaimScope::locked($facility, $month, $child) || TransportEvidence::paid($facility, $child, $month), 423);
            $period = BillingPeriod::where('facility_id', $facility)->where('year_month', $month)->firstOrFail();
            $detail = $period->billingDetails()->where('child_id', $child)->where('service_type', $type)->firstOrFail();
            $review = $service->forMonth($facility, $month, $type);
            $plan = $monthly->assess($detail, $review);
            if (!in_array($plan['state'], ['ambiguous', 'manual'], true) || !hash_equals($plan['basis'], $data['basis'])
                || $plan['revision'] !== (int) $data['revision']) {
                throw ValidationException::withMessages(['monthly_basis' => \App\Services\Billing\BillingGuide::text('monthly_reduction.stale')]);
            }

            $amounts = array_map('intval', $data['amounts']);
            if (array_diff_key($plan['codes'], $amounts) || array_diff_key($amounts, $plan['codes']) || array_sum($amounts) > $plan['base_units']) {
                throw ValidationException::withMessages(['amounts' => \App\Services\Billing\BillingGuide::text('monthly_reduction.invalid_units')]);
            }
            $zeroActions = $data['zero_line_actions'] ?? [];
            $zeroAmounts = array_filter($amounts, fn (int $amount) => $amount === 0);
            if (array_diff_key($zeroAmounts, $zeroActions) || array_diff_key($zeroActions, $zeroAmounts)) {
                throw ValidationException::withMessages(['zero_line_actions' => \App\Services\Billing\BillingGuide::text('monthly_reduction.invalid_zero_line_actions')]);
            }

            $entry = BillingMonthlyReductionResolution::create([
                'facility_id' => $facility, 'year_month' => $month, 'child_id' => $child, 'service_type' => $type,
                'actor_id' => $request->user()->id, 'basis_hash' => $plan['basis'],
                'evidence' => array_intersect_key($data, array_flip(['authority', 'answered_by', 'answer_date', 'reference', 'reason'])) + [
                    'amounts' => $amounts, 'zero_line_actions' => $zeroActions,
                    'reviewer' => $request->user()->name, 'base_units' => $plan['base_units'],
                    'candidates' => $plan['candidates'],
                ],
            ]);
            AuditLog::record('billing.monthly_reduction_resolved', $entry, null, ['child_id' => $child, 'month' => $month]);
        }, 3);

        return to_route('billing.reductions.index', ['month' => $month, 'service_type' => $type, 'child_id' => $child])
            ->with(['message' => \App\Services\Billing\BillingGuide::text('monthly_reduction.saved'), 'status' => 'success']);
    }

    private function monthlyDisplay(array $calculation): array
    {
        if (isset($calculation['codes'])) {
            $calculation['codes'] = array_map(fn ($code) => array_diff_key($code, ['ids' => true]), $calculation['codes']);
            $calculation['days'] = array_map(fn ($day) => array_intersect_key($day, array_flip(['date', 'code', 'units'])), $calculation['days']);
            $calculation['rows'] = array_map(fn ($row) => array_diff_key($row, ['id' => true]), $calculation['rows']);
        }
        return $calculation;
    }

    private function write(array $data, string $kind, int $child, array $fact)
    {
        $facility = $this->facilityId();
        $month = $data['month'];
        abort_unless(BillingReductionRules::covers($month), 422);
        DB::transaction(function () use ($data, $kind, $child, $fact, $facility, $month) {
            Facility::whereKey($facility)->lockForUpdate()->firstOrFail();
            if ($child) {
                Child::where('facility_id', $facility)->findOrFail($child);
                abort_if(BillingClaimScope::locked($facility, $month, $child) || TransportEvidence::paid($facility, $child, $month), 423);
            } else {
                $locked = BillingPeriod::where('facility_id', $facility)->where('year_month', $month)->first()?->isLocked();
                // A finalized prior month can receive its first scope confirmation
                // for later rolling assessments, without rewriting its claims.
                abort_if($locked && ($kind !== 'scope' || $this->scopeExists($facility, $month)), 423);
            }
            $key = ['facility_id' => $facility, 'service_type' => $data['service_type'], 'kind' => $kind, 'scope_id' => $child];
            $prior = BillingReductionEvidence::where($key)->where('review_month', '<=', $month)->latest('review_month')->first();
            if (($prior?->evidence['state'] ?? null) === 'deficient' && ($fact['state'] ?? null) !== 'deficient') {
                $old = BillingReductionRules::period($kind, $prior->evidence, $month);
                if ($old['end'] === null || $old['end'] >= $month) {
                    throw ValidationException::withMessages(['state' => '継続中の不足が記録されています。解消月を不足の記録に追記してください。']);
                }
            }
            BillingReductionEvidence::updateOrCreate($key + ['review_month' => $month], ['evidence' => $fact]);
        });

        return to_route('billing.reductions.index', ['month' => $month, 'service_type' => $data['service_type']])
            ->with(['message' => '減算判定の根拠を保存しました。', 'status' => 'success']);
    }

    private function scopeExists(int $facility, string $month): bool
    {
        return BillingReductionEvidence::where(['facility_id' => $facility, 'review_month' => $month, 'kind' => 'scope'])->exists();
    }

    private function context(): array
    {
        return ['month' => ['required', 'date_format:Y-m'], 'service_type' => ['required', 'in:jidou,houday']];
    }
}
