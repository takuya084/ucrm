<?php

namespace App\Services\Billing;

use App\Exceptions\BaseCodeResolutionException;
use App\Models\{BillingDetailLine, BillingPeriod, DailyServiceRecord, Facility, UsageRecord};
use App\Services\ChildServiceType;
use App\Services\TransportEvidence;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ExtensionSupportReview
{
    public function __construct(private BillingRules $rules, private BillingTimeAssessment $time, private ServiceCodeResolver $codes) {}

    public function forMonth(Facility $facility, string $month, ?int $child = null, ?BillingPeriod $period = null): Collection
    {
        $period ??= BillingPeriod::where('facility_id', $facility->id)->where('year_month', $month)->first();
        $details = $period?->billingDetails()->when($child !== null, fn ($query) => $query->where('child_id', $child))
            ->whereHas('child', fn ($query) => $query->where('facility_id', $facility->id))->with('child:id,name')
            ->get(['id', 'child_id', 'status'])->keyBy('id') ?? collect();
        $byChild = $details->keyBy('child_id');
        $claims = $details->isEmpty() ? collect() : DailyServiceRecord::whereIn('billing_detail_id', $details->keys())
            ->with('serviceCodeMaster')->get()->filter(fn ($row) => $row->is_extension || ServiceCodeResolver::isExtensionCode($row->serviceCodeMaster));
        $claimedByUsage = $claims->filter(fn ($row) => $row->usage_record_id !== null)->groupBy('usage_record_id');
        $today = now('Asia/Tokyo')->toDateString();
        $records = UsageRecord::withTrashed()->where('facility_id', $facility->id)->where('date', 'like', $month.'%')
            ->when($child !== null, fn ($query) => $query->where('child_id', $child))
            ->where(fn ($query) => $query->where('status', 'attended')->orWhereIn('id', $claimedByUsage->keys()))
            ->whereHas('child', fn ($query) => $query->where('facility_id', $facility->id))
            ->with(['child.recipientCertificates', 'child.supportPlans'])->get();
        $days = DB::table('child_school_days')->where('facility_id', $facility->id)->where('date', 'like', $month.'%')
            ->when($child !== null, fn ($query) => $query->where('child_id', $child))->get()
            ->keyBy(fn ($day) => $day->child_id.'|'.substr($day->date, 0, 10));
        $rules = [];
        $results = collect();
        $seen = [];
        foreach ($records as $record) {
            $date = $record->date->toDateString();
            $detail = $byChild->get($record->child_id);
            $daily = $claimedByUsage->get($record->id, collect())->where('billing_detail_id', $detail?->id);
            foreach ($daily as $line) $seen[$line->id] = true;
            if ($date > $today && $daily->isEmpty()) continue;
            $type = ChildServiceType::fromCertificates($record->child->recipientCertificates, $date)['type'];
            $day = $days->get($record->child_id.'|'.$date);
            $school = $type === 'houday' ? ($day ? (bool) $day->is_school_day : null) : ($type === 'jidou' ? false : null);
            if (!array_key_exists($date, $rules)) {
                try { $rules[$date] = $this->rules->forDate($facility->id, $date)->rules; }
                catch (ValidationException) { $rules[$date] = null; }
            }
            $row = $this->visit($facility, $month, $record, $type, $school, $rules[$date], $daily, $detail);
            if ($row !== null) $results->push($row);
        }
        foreach ($claims as $line) {
            if (isset($seen[$line->id])) continue;
            $detail = $details->get($line->billing_detail_id);
            $results->push(['child_id'=>$detail->child_id,'name'=>$detail->child?->name,'date'=>null,'usage_id'=>null,
                'status'=>'claim_without_actual','issues'=>['extension_claim_without_actual'],'historical'=>$this->historical($detail),
                'claimed_codes'=>[$line->service_code],'detail_id'=>$detail->id]);
        }
        foreach ($this->aggregateMismatches($details, $claims, $facility->id, $month) as $detail) {
            $results->push(['child_id' => $detail->child_id, 'name' => $detail->child?->name, 'date' => null, 'usage_id' => null,
                'status' => 'aggregate_mismatch', 'issues' => ['extension_aggregate_mismatch'], 'historical' => false, 'detail_id' => $detail->id]);
        }

        return $results->sortBy(['date', 'name', 'child_id'])->values();
    }

    public function aggregateMismatches(Collection $details, Collection $daily, int $facility, string $month): Collection
    {
        $drafts = $details->reject(fn ($detail) => $this->historical($detail));
        if ($drafts->isEmpty()) {
            return collect();
        }
        $byDetail = $daily->filter(fn ($line) => $line->is_extension || ServiceCodeResolver::isExtensionCode($line->serviceCodeMaster))
            ->groupBy('billing_detail_id');
        $aggregate = BillingDetailLine::whereIn('billing_detail_id', $drafts->pluck('id'))->with('serviceCodeMaster')->get()
            ->filter(fn ($line) => ServiceCodeResolver::isExtensionCode($line->serviceCodeMaster))->groupBy('billing_detail_id');

        return $drafts->filter(fn ($detail) => !DailyClaimAggregation::matches(
            $byDetail->get($detail->id, collect()), $aggregate->get($detail->id, collect()))
            && !TransportEvidence::paid($facility, $detail->child_id, $month));
    }

    private function visit(Facility $facility, string $month, UsageRecord $record, ?string $type, ?bool $school, ?array $rules, Collection $daily, $detail): ?array
    {
        $date = $record->date->toDateString();
        $context = $record->billing_context ?? [];
        $requested = (bool) ($context['extension_requested'] ?? false);
        $before = (int) ($context['before_minutes'] ?? 0);
        $after = (int) ($context['after_minutes'] ?? 0);
        $start = BillingTimeAssessment::minute($record->check_in_time);
        $end = BillingTimeAssessment::minute($record->check_out_time);
        $elapsed = $start !== null && $end !== null && $end > $start ? $end - $start : null;
        $limit = $school !== null && $rules ? BillingTimeAssessment::maximum($rules, $school) : null;
        $candidateLimit = $limit ?? ($rules ? min($rules['school_max_minutes'], $rules['holiday_max_minutes']) : null);
        $long = $elapsed !== null && $candidateLimit !== null && $elapsed > $candidateLimit;
        $attended = $record->status === 'attended' && !$record->trashed();
        if ((!$attended || (!$requested && $before === 0 && $after === 0 && !$long)) && $daily->isEmpty()) return null;

        $plan = $this->time->plan($record, $record->child->supportPlans);
        $schedule = $school === null ? null : $this->time->schedule($plan, $school);
        $extension = $schedule['extension_plan'] ?? [];
        $historical = $this->historical($detail);
        $expected = null;
        $issues = [];
        if ($daily->isNotEmpty() && (!$attended || !$record->billing_target || !$requested)) {
            $issues[] = 'extension_claim_without_actual';
        } elseif (!$type || $school === null || !$rules) {
            $issues[] = !$type ? 'certificate_service_type' : ($school === null ? 'school_day_time_unknown' : 'billing_time_unconfirmed');
        } elseif (($extension['model'] ?? 'standard') !== 'standard' && ($extension['enabled'] ?? false)) {
            $issues[] = 'extension_model_unsupported';
        } elseif (!$requested || !$record->billing_target) {
            $issues[] = $before > 0 || $after > 0 ? 'extension_charge_not_selected' : 'extension_record_review';
        } elseif ($record->billing_target) {
            try {
                $expected = $this->codes->resolveAdditions($record, $facility, $month)->first(fn ($code) => ServiceCodeResolver::isExtensionCode($code));
                if ($detail && ($daily->count() !== 1 || (int) $daily->first()?->service_code_master_id !== (int) $expected?->id
                    || (int) $daily->first()?->units !== (int) $expected?->unit_count)) $issues[] = 'extension_claim_mismatch';
                if (!$historical && !\App\Services\TransportEvidence::paid($facility->id, $record->child_id, $month)) {
                    $staffing = app(ExtensionStaffingReview::class)->forRecord($record, $type);
                    if (!$staffing['passes']) $issues[] = $staffing['current'] ? 'extension_staffing_actual_unmet' : 'extension_staffing_actual_missing';
                }
            } catch (BaseCodeResolutionException $e) {
                $issues[] = $e->issueCode ?? $e->reason;
            } catch (ValidationException) {
                $issues[] = 'billing_time_unconfirmed';
            }
        }

        return [
            'child_id'=>$record->child_id,'name'=>$record->child->name,'date'=>$date,'usage_id'=>$record->id,
            'status'=>$issues ? 'review' : ($detail ? 'matched' : 'uncalculated'),'issues'=>$issues,'historical'=>$historical,
            'service_type'=>$type,'school'=>$school,'base_limit'=>$limit,'elapsed'=>$elapsed,'requested'=>$requested,
            'billing_target'=>$record->billing_target,'plan_id'=>$plan?->id,'plan_start'=>$schedule['planned_start_time']??null,
            'plan_end'=>$schedule['planned_end_time']??null,'plan_minutes'=>$schedule['planned_duration_minutes']??null,
            'planned_before'=>$extension['before_minutes']??null,'planned_after'=>$extension['after_minutes']??null,
            'agreement_date'=>$plan?->guardian_agreement ? $plan->guardian_agreement_date?->toDateString() : null,
            'check_in'=>$record->check_in_time,'check_out'=>$record->check_out_time,'before'=>$before,'after'=>$after,
            'expected_code'=>$expected?->service_code,'claimed_codes'=>$daily->pluck('service_code')->values()->all(),'detail_id'=>$detail?->id,
        ];
    }

    private function historical($detail): bool
    {
        return in_array($detail?->status, ['confirmed', 'submitted', 'corrected'], true);
    }
}
