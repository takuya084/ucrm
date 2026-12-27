<?php

namespace App\Services\Billing;

use App\Exceptions\BaseCodeResolutionException;
use App\Models\BillingDetail;
use App\Models\BillingPeriod;
use App\Models\Facility;
use App\Models\ServiceCodeMaster;
use App\Models\TreatmentImprovementSetting;
use App\Models\UsageRecord;
use App\Services\TransportEvidence;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Read-only gate shared by calculation, confirmation and output (including legacy data). */
class BillingCompletenessGuard
{
    public function __construct(private ServiceCodeResolver $resolver) {}

    public function resolve(UsageRecord $record, Facility $facility, string $serviceType, string $month): ServiceCodeMaster
    {
        $date = $record->date->format('Y-m-d');
        $type=\App\Services\ChildServiceType::forDate($facility->id,$record->child_id,$date);
        if (!$type['type'] || $type['type']!==$serviceType) $this->fail($record,'certificate_service_type');
        $schoolDay=\App\Services\SchoolDayCalendar::value($facility->id,$record->child_id,$date);
        if ($serviceType==='houday' && $schoolDay===null) $this->fail($record,'school_day_unconfirmed');

        try {
            $assessment=app(BillingTimeAssessment::class)->assess($record,$serviceType);
            $rules=\App\Models\BillingRuleVersion::findOrFail($assessment['version_id'])->rules;
            return $this->resolver->resolveBaseCode($serviceType,$serviceType==='houday'?$schoolDay:($record->is_school_day??true),
                $record->check_in_time,$record->check_out_time,$date,$facility->capacity_per_day,$assessment['base_minutes'],$rules);
        } catch (BaseCodeResolutionException $e) {
            IssueCatalog::raise($e->issueCode??$e->reason,$e->issueValues+['date'=>$date]);
        }
    }

    public function assertInvoice(\App\Models\GuardianInvoice $invoice): void
    {
        app(BillingWorkflow::class)->assertUpstream($invoice->facility_id,$invoice->year_month,$invoice->child_id);
        $detail = $invoice->billingDetail;
        if (!$detail || $detail->child_id !== $invoice->child_id
            || $detail->billingPeriod->facility_id !== $invoice->facility_id
            || $detail->billingPeriod->year_month !== $invoice->year_month) {
            IssueCatalog::raise('invoice_detail_missing',['month'=>$invoice->year_month]);
        }
        $this->assertDetail($detail);
        if ((int) $invoice->copayment_amount !== (int) $detail->copayment_cap_applied
            || (int) $invoice->total_amount !== (int) $invoice->copayment_amount + (int) $invoice->other_charges) {
            IssueCatalog::raise('invoice_amount_mismatch',['month'=>$invoice->year_month]);
        }
    }

    public function assertPeriod(BillingPeriod $period, bool $requireGuardianReview = true, bool $requireReductionReview = true): void
    {
        if ($requireGuardianReview) {
            app(PerformanceGuardianConfirmation::class)->assertClaimsReady($period);
        }
        app(BillingWorkflow::class)->assertUpstream($period->facility_id,$period->year_month,null,$period->claimChildIds);
        $this->assertCalculatedRecords($period);
        if ($requireReductionReview) {
            $review = app(BillingReductionReview::class);
            $assessments = [];
            foreach ($period->billingDetails()->get() as $detail) {
                if (in_array($detail->status, ['confirmed', 'submitted', 'corrected'], true)) {
                    continue;
                }
                $type = $detail->service_type;
                $assessments[$type] ??= $review->forMonth($period->facility_id, $period->year_month, $type);
                $decision = $review->decision($detail, $assessments[$type]);
                if ($decision['blocking']) {
                    IssueCatalog::raise($decision['blocking'], ['date' => array_key_first($decision['missing']) ?? $period->year_month]);
                }
            }
        }
    }

    /** Draft calculation precedes the list/result exchange; confirmation and output still require it. */
    public function assertCalculation(BillingPeriod $period): void
    {
        $workflow=app(BillingWorkflow::class);
        if(config('billing_workflow.required',true)){
            $actualChildren = $workflow->actualChildren($period->facility_id, $period->year_month);
            $held=BillingClaimScope::cases($period->facility_id,$period->year_month)->where('on_hold',true)->keys()->all();
            foreach($actualChildren as $row){
                if(in_array($row['child_id'],$held,true)||($period->claimChildIds!==null&&!in_array($row['child_id'],$period->claimChildIds,true)))continue;
                if(!$row['done'])IssueCatalog::raise('actual_not_closed',['value1'=>$row['name']]);
            }
        }
        $this->assertCalculatedRecords($period);
    }

    private function assertCalculatedRecords(BillingPeriod $period): void
    {
        $details = $period->billingDetails()->get();
        $childIds = $details->pluck('child_id')->all();
        $missingAttendance = $this->attendances($period)->whereIntegerNotInRaw('child_id', $childIds)->first();
        if ($missingAttendance) {
            $this->fail($missingAttendance, 'billing_detail_missing');
        }
        $this->assertAbsenceDetails($period, $childIds);
        foreach ($details as $detail) {
            $this->assertDetail($detail);
        }
    }

    private function assertAbsenceDetails(BillingPeriod $period, array $childIds): void
    {
        $records = $this->claimRecords($period)->where('status', 'absent_notice')
            ->whereIntegerNotInRaw('child_id', $childIds)->get()->groupBy('child_id');
        foreach ($records as $childId => $absences) {
            if (($period->isLocked() && BillingClaimScope::locked($period->facility_id, $period->year_month, $childId))
                || TransportEvidence::paid($period->facility_id, $childId, $period->year_month)) {
                continue;
            }
            $counts = [];
            foreach ($absences as $record) {
                $additions = $this->resolver->limitedAdditions($record, $period->facility, $period->year_month, $counts);
                if ($additions->contains(fn ($code) => !empty($code->conditions['absent_with_notice']))) {
                    $this->fail($record, 'absence_detail_missing');
                }
            }
        }
    }

    public function assertDetail(BillingDetail $detail): void
    {
        $period = $detail->billingPeriod;
        $records = $this->attendances($period)->where('child_id', $detail->child_id)->get();
        $dailyBase = $this->baseDailyRecords($detail);
        foreach ($records as $record) {
            $master = $this->resolve($record, $period->facility, $detail->service_type, $period->year_month);
            $daily = $dailyBase->where('usage_record_id', $record->id);
            // A mapped variant is still linked to the same ordinary time/capacity
            // code. The current reduction decision is checked only for new claims.
            $master = app(BillingReductionClaimCode::class)->archived($master, $daily->first());
            if ($daily->count() !== 1 || (int) $daily->first()->service_code_master_id !== $master->id
                || (int) $daily->first()->units !== (int) $master->unit_count) {
                $this->fail($record, 'base_record_incomplete');
            }
            $sameCode = $dailyBase->where('service_code_master_id', $master->id);
            $lines = $detail->billingDetailLines()->where('service_code_master_id', $master->id)->get();
            if ($lines->count() !== 1 || (int) $lines->first()->count !== $sameCode->count()
                || (int) $lines->first()->total_units !== (int) $sameCode->sum('units')
                || (int) $detail->total_units !== (int) $detail->billingDetailLines()->sum('total_units')) {
                $this->fail($record, 'base_line_incomplete');
            }
        }
        $this->assertBaseAggregation($detail, $dailyBase);
        $professional = app(ProfessionalSupportBilling::class);
        $historical = in_array($detail->status, ['confirmed', 'submitted', 'corrected'], true);
        if (!$historical) {
            $review = $professional->assessMonth($period->facility_id, $period->year_month, $detail->child_id);
            $differences = $professional->differences($detail, $review['charges']);
            if ($differences && !TransportEvidence::paid($period->facility_id, $detail->child_id, $period->year_month)) {
                IssueCatalog::raise('professional_support_claim_mismatch', ['date' => array_key_first($differences)]);
            }
        }
        $counts=[];
        $additions = $detail->dailyServiceRecords()->whereHas('serviceCodeMaster', fn ($query) => $query->where('category', 'addition'))
            ->with(['serviceCodeMaster', 'usageRecord'])->get()
            ->reject(fn ($row) => ProfessionalSupportBilling::currentCode($row->serviceCodeMaster)
                || ($period->year_month >= '2026-04' && ProfessionalSupportBilling::legacyCode($row->serviceCodeMaster)))
            ->groupBy('usage_record_id');
        $dailyAdditions = $additions->flatten(1);
        foreach ($dailyAdditions as $daily) {
            $direction = TransportEvidence::additionDirection($daily->serviceCodeMaster);
            $usage = $daily->usageRecord;
            if (!$historical && ($daily->is_extension || ServiceCodeResolver::isExtensionCode($daily->serviceCodeMaster))
                && !TransportEvidence::paid($period->facility_id, $detail->child_id, $period->year_month)
                && (!$usage || $usage->facility_id !== $period->facility_id || $usage->child_id !== $detail->child_id
                    || $usage->date->format('Y-m') !== $period->year_month || !$usage->billing_target || $usage->status !== 'attended'
                    || !($usage->billing_context['extension_requested'] ?? false))) {
                IssueCatalog::raise('extension_claim_without_actual', ['date'=>$usage?->date->toDateString() ?? $period->year_month]);
            }
            if ($direction !== null && (!$usage || $usage->facility_id !== $period->facility_id || $usage->child_id !== $detail->child_id
                || $usage->date->format('Y-m') !== $period->year_month || !$usage->billing_target || !TransportEvidence::performed($usage, $direction))) {
                IssueCatalog::raise('transport_claim_without_actual', [
                    'date' => $usage?->date->toDateString() ?? $period->year_month,
                    'direction' => $direction === 'pickup' ? '迎え' : '送り',
                ]);
            }
        }
        $all=UsageRecord::where('facility_id',$period->facility_id)->where('child_id',$detail->child_id)->where('billing_target',true)
            ->where('date','like',$period->year_month.'%')->whereIn('status',['attended','absent_notice'])->orderBy('date')->get();
        foreach($all as $record){
            try {$expected=$this->resolver->limitedAdditions($record,$period->facility,$period->year_month,$counts);}
            catch(BaseCodeResolutionException $e){IssueCatalog::raise($e->issueCode??$e->reason,$e->issueValues+['date'=>$record->date->format('Y-m-d')]);}
            if (!$historical && $expected->contains(fn ($code) => ServiceCodeResolver::isExtensionCode($code))) {
                app(ExtensionStaffingReview::class)->assertRecord($record, $detail->service_type);
            }
            $actual=$additions->get($record->id,collect());
            if($actual->pluck('service_code_master_id')->sort()->values()->all()!==$expected->pluck('id')->sort()->values()->all())$this->fail($record,'addition_record_stale');
            foreach($actual as $row)if((int)$row->units!==(int)$expected->firstWhere('id',$row->service_code_master_id)->unit_count)$this->fail($record,'addition_units_stale');
            if($record->status==='attended'){
                $snapshot=app(BillingTimeAssessment::class)->assess($record,$detail->service_type);
                foreach($detail->dailyServiceRecords()->where('usage_record_id',$record->id)->get() as $daily)
                    if($daily->calculation_snapshot!==null&&$daily->calculation_snapshot!==$snapshot)$this->fail($record,'billing_evidence_stale');
            }
        }
        if ($records->count() !== (int) $detail->total_days || $dailyBase->count() !== $records->count()) {
            IssueCatalog::raise('attendance_count_mismatch',['month'=>$period->year_month]);
        }
        if (!$historical && app(ExtensionSupportReview::class)
            ->aggregateMismatches(collect([$detail]), $dailyAdditions, $period->facility_id, $period->year_month)->isNotEmpty()) {
            IssueCatalog::raise('extension_aggregate_mismatch', ['date' => $period->year_month]);
        }
        if (!$historical) {
            $transport = app(TransportBillingReconciliation::class)
                ->aggregateMismatches(collect([$detail]), $dailyAdditions, $period->facility_id, $period->year_month)->first();
            if ($transport) {
                IssueCatalog::raise('transport_aggregate_mismatch', ['date' => $period->year_month,
                    'direction' => BillingGuide::text('preflight.directions.'.$transport['direction'])]);
            }
            $this->assertAbsenceAggregation($detail, $dailyAdditions, $all->pluck('id'));
        }
        $this->assertOtherDailyAdditions($detail, $dailyAdditions);
        $this->assertRateAdditions($detail);
        $this->assertClaimAmounts($detail);
    }

    public function assertOtherDailyAdditions(BillingDetail $detail, ?Collection $dailyAdditions = null): void
    {
        if (in_array($detail->status, ['confirmed', 'submitted', 'corrected'], true)) {
            return;
        }

        $period = $detail->billingPeriod;
        $dailyAdditions ??= $detail->dailyServiceRecords()
            ->whereHas('serviceCodeMaster', fn ($query) => $query->where('category', 'addition'))
            ->with(['serviceCodeMaster', 'usageRecord'])->get();
        $isOtherDaily = fn ($row) => $this->isOtherDailyAddition($row->serviceCodeMaster, $period->year_month);
        $daily = $dailyAdditions->filter($isOtherDaily);
        $lines = $detail->billingDetailLines()
            ->whereHas('serviceCodeMaster', fn ($query) => $query->where('category', 'addition'))
            ->with('serviceCodeMaster')->get()->filter($isOtherDaily);
        $dailyIds = $daily->pluck('service_code_master_id');
        if ($lines->contains(fn ($line) => !$dailyIds->contains($line->service_code_master_id))) {
            $rateIds = TreatmentImprovementSetting::where('facility_id', $period->facility_id)->pluck('service_code_master_id');
            $lines = $lines->reject(fn ($line) => $rateIds->contains($line->service_code_master_id)
                && !$dailyIds->contains($line->service_code_master_id));
        }

        $unlinked = $daily->contains(function ($line) use ($detail, $period) {
            $usage = $line->usageRecord;
            return !$usage || $usage->facility_id !== $period->facility_id || $usage->child_id !== $detail->child_id
                || $usage->date->format('Y-m') !== $period->year_month || !$usage->billing_target || $usage->status !== 'attended';
        });
        if (($unlinked || !DailyClaimAggregation::matches($daily, $lines))
            && !TransportEvidence::paid($period->facility_id, $detail->child_id, $period->year_month)) {
            IssueCatalog::raise('daily_addition_aggregate_mismatch', ['date' => $period->year_month]);
        }
    }

    private function isOtherDailyAddition(ServiceCodeMaster $master, string $month): bool
    {
        return empty($master->conditions['rate_based']) && empty($master->conditions['absent_with_notice'])
            && TransportEvidence::additionDirection($master) === null && !ServiceCodeResolver::isExtensionCode($master)
            && !ProfessionalSupportBilling::currentCode($master)
            && !($month >= '2026-04' && ProfessionalSupportBilling::legacyCode($master));
    }

    public function assertClaimAmounts(BillingDetail $detail): void
    {
        if (in_array($detail->status, ['confirmed', 'submitted', 'corrected'], true)) {
            return;
        }

        $units = (int) $detail->billingDetailLines()->sum('total_units');
        $total = BillingAmount::fromUnits($units, $detail->unit_price_yen);
        $copayment = (int) $detail->copayment_cap_applied;
        if ($units === (int) $detail->total_units && $total === (int) $detail->total_amount
            && $copayment >= 0 && $copayment <= $total
            && (int) $detail->insurance_amount === $total - $copayment
            && ($detail->cap_result_amount === null || (int) $detail->cap_result_amount === $copayment)) {
            return;
        }

        $period = $detail->billingPeriod;
        if (!TransportEvidence::paid($period->facility_id, $detail->child_id, $period->year_month)) {
            IssueCatalog::raise('claim_amounts_mismatch', ['date' => $period->year_month]);
        }
    }

    public function assertRateAdditions(BillingDetail $detail): void
    {
        if (in_array($detail->status, ['confirmed', 'submitted', 'corrected'], true)) {
            return;
        }
        $period = $detail->billingPeriod;
        if (!app(MonthlyRateAdditions::class)->matches($detail)
            && !TransportEvidence::paid($period->facility_id, $detail->child_id, $period->year_month)) {
            IssueCatalog::raise('rate_addition_aggregate_mismatch', ['date' => $period->year_month]);
        }
    }

    public function assertBaseAggregation(BillingDetail $detail, ?Collection $dailyBase = null): void
    {
        if (in_array($detail->status, ['confirmed', 'submitted', 'corrected'], true)) {
            return;
        }
        $lines = $detail->billingDetailLines()->whereHas('serviceCodeMaster', fn ($query) => $query->where('category', 'base'))->get();
        if (!DailyClaimAggregation::matches($dailyBase ?? $this->baseDailyRecords($detail), $lines)) {
            $period = $detail->billingPeriod;
            if (!TransportEvidence::paid($period->facility_id, $detail->child_id, $period->year_month)) {
                IssueCatalog::raise('base_aggregate_mismatch', ['date' => $period->year_month]);
            }
        }
    }

    private function baseDailyRecords(BillingDetail $detail): Collection
    {
        return $detail->dailyServiceRecords()->whereHas('serviceCodeMaster', fn ($query) => $query->where('category', 'base'))
            ->with('serviceCodeMaster')->get();
    }

    private function attendances(BillingPeriod $period)
    {
        return $this->claimRecords($period)->where('status', 'attended');
    }

    private function claimRecords(BillingPeriod $period)
    {
        return UsageRecord::where('facility_id', $period->facility_id)
            ->when($period->claimChildIds!==null,fn($q)=>$q->whereIn('child_id',$period->claimChildIds))->where('billing_target', true)
            ->where('date', 'like', $period->year_month . '%')->orderBy('date')->orderBy('id');
    }

    private function fail(UsageRecord $record, string $reason): never
    {
        IssueCatalog::raise($reason,['date'=>$record->date->format('Y-m-d')]);
    }

    private function assertAbsenceAggregation(BillingDetail $detail, Collection $dailyAdditions, Collection $usageIds): void
    {
        $isAbsence = fn ($line) => !empty($line->serviceCodeMaster?->conditions['absent_with_notice']);
        $daily = $dailyAdditions->filter($isAbsence);
        $lines = $detail->billingDetailLines()->with('serviceCodeMaster')->get();
        $aggregate = $lines->filter($isAbsence);
        if ($daily->isEmpty() && $aggregate->isEmpty()) {
            return;
        }
        $period = $detail->billingPeriod;
        if ((!DailyClaimAggregation::matches($daily, $aggregate)
            || $daily->contains(fn ($line) => !$usageIds->contains($line->usage_record_id))
            || (int) $detail->total_units !== (int) $lines->sum('total_units'))
            && !TransportEvidence::paid($period->facility_id, $detail->child_id, $period->year_month)) {
            IssueCatalog::raise('absence_aggregation_mismatch', ['date' => $period->year_month]);
        }
    }
}
