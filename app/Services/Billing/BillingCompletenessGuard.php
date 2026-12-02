<?php

namespace App\Services\Billing;

use App\Exceptions\BaseCodeResolutionException;
use App\Models\BillingDetail;
use App\Models\BillingPeriod;
use App\Models\Facility;
use App\Models\ServiceCodeMaster;
use App\Models\UsageRecord;
use Illuminate\Validation\ValidationException;

/** Read-only gate shared by calculation, confirmation and output (including legacy data). */
class BillingCompletenessGuard
{
    public function __construct(private ServiceCodeResolver $resolver) {}

    public function resolve(UsageRecord $record, Facility $facility, string $serviceType, string $month): ServiceCodeMaster
    {
        $date = $record->date->format('Y-m-d');
        $type=\App\Services\ChildServiceType::forDate($facility->id,$record->child_id,$date);
        if (!$type['type'] || $type['type']!==$serviceType) $this->fail($record,'certificate_service_type','受給者証のサービス種別が未設定・重複、または明細と不一致です。児童の記録で確認してください。');
        $schoolDay=\App\Services\SchoolDayCalendar::value($facility->id,$record->child_id,$date);
        if ($serviceType==='houday' && $schoolDay===null) $this->fail($record,'school_day_unconfirmed','学校日・休業日が未設定です。学校日・休業日設定で確認してください。');

        try {
            $assessment=app(BillingTimeAssessment::class)->assess($record,$serviceType);
            $rules=\App\Models\BillingRuleVersion::findOrFail($assessment['version_id'])->rules;
            return $this->resolver->resolveBaseCode($serviceType,$serviceType==='houday'?$schoolDay:($record->is_school_day??true),
                $record->check_in_time,$record->check_out_time,$date,$facility->capacity_per_day,$assessment['base_minutes'],$rules);
        } catch (BaseCodeResolutionException $e) {
            $this->fail($record, $e->reason, $e->getMessage());
        }
    }

    public function assertInvoice(\App\Models\GuardianInvoice $invoice): void
    {
        app(BillingWorkflow::class)->assertUpstream($invoice->facility_id,$invoice->year_month,$invoice->child_id);
        $detail = $invoice->billingDetail;
        if (!$detail || $detail->child_id !== $invoice->child_id
            || $detail->billingPeriod->facility_id !== $invoice->facility_id
            || $detail->billingPeriod->year_month !== $invoice->year_month) {
            throw ValidationException::withMessages(['billing' => $invoice->year_month . '：請求書の元明細を確認できないため出力できません。']);
        }
        $this->assertDetail($detail);
        if ((int) $invoice->copayment_amount !== (int) $detail->copayment_cap_applied
            || (int) $invoice->total_amount !== (int) $invoice->copayment_amount + (int) $invoice->other_charges) {
            throw ValidationException::withMessages(['billing' => $invoice->year_month . '：請求書の金額が元明細と一致しません。確認後に請求書を再生成してください。']);
        }
    }

    public function assertPeriod(BillingPeriod $period): void
    {
        app(BillingWorkflow::class)->assertUpstream($period->facility_id,$period->year_month,null,$period->claimChildIds);
        $this->assertCalculatedRecords($period);
    }

    /** Draft calculation precedes the list/result exchange; confirmation and output still require it. */
    public function assertCalculation(BillingPeriod $period): void
    {
        $workflow=app(BillingWorkflow::class);
        if(config('billing_workflow.required',true)||$workflow->adopted($period->facility_id,$period->year_month)){
            $state=$workflow->overview($period->facility_id,$period->year_month,false);
            $held=BillingClaimScope::cases($period->facility_id,$period->year_month)->where('on_hold',true)->keys()->all();
            foreach($state['actual_children'] as $row){
                if(in_array($row['child_id'],$held,true)||($period->claimChildIds!==null&&!in_array($row['child_id'],$period->claimChildIds,true)))continue;
                if(!$row['done'])throw ValidationException::withMessages(['billing'=>$row['name'].'：利用実績を確認して締めてから計算してください。']);
            }
        }
        $this->assertCalculatedRecords($period);
    }

    private function assertCalculatedRecords(BillingPeriod $period): void
    {
        // Detect a completely omitted child's detail as well as incomplete existing details.
        foreach ($this->attendances($period)->get() as $record) {
            if (!$period->billingDetails()->where('child_id', $record->child_id)->exists()) {
                $this->fail($record, 'billing_detail_missing', '請求対象の出席に対応する明細がありません。');
            }
        }
        foreach ($period->billingDetails()->get() as $detail) {
            $this->assertDetail($detail);
        }
    }

    public function assertDetail(BillingDetail $detail): void
    {
        $period = $detail->billingPeriod;
        $records = $this->attendances($period)->where('child_id', $detail->child_id)->get();
        $dailyBase = $detail->dailyServiceRecords()->whereHas('serviceCodeMaster', fn ($q) => $q->where('category', 'base'))->get();
        foreach ($records as $record) {
            $master = $this->resolve($record, $period->facility, $detail->service_type, $period->year_month);
            $daily = $dailyBase->where('usage_record_id', $record->id);
            if ($daily->count() !== 1 || (int) $daily->first()->service_code_master_id !== $master->id
                || (int) $daily->first()->units !== (int) $master->unit_count) {
                $this->fail($record, 'base_record_incomplete', '保存済み明細の基本報酬実績が不足または不一致です。条件を修正後、対象月の再計算が必要です。');
            }
            $sameCode = $dailyBase->where('service_code_master_id', $master->id);
            $lines = $detail->billingDetailLines()->where('service_code_master_id', $master->id)->get();
            if ($lines->count() !== 1 || (int) $lines->first()->count !== $sameCode->count()
                || (int) $lines->first()->total_units !== (int) $sameCode->sum('units')
                || (int) $detail->total_units !== (int) $detail->billingDetailLines()->sum('total_units')) {
                $this->fail($record, 'base_line_incomplete', '保存済み基本報酬明細・合計が日別実績と一致しません。対象月の再計算が必要です。');
            }
        }
        $counts=[];
        $all=UsageRecord::where('facility_id',$period->facility_id)->where('child_id',$detail->child_id)->where('billing_target',true)
            ->where('date','like',$period->year_month.'%')->whereIn('status',['attended','absent_notice'])->orderBy('date')->get();
        foreach($all as $record){
            try {$expected=$this->resolver->limitedAdditions($record,$period->facility,$period->year_month,$counts);}
            catch(BaseCodeResolutionException $e){$this->fail($record,$e->reason,$e->getMessage());}
            $actual=$detail->dailyServiceRecords()->where('usage_record_id',$record->id)->whereHas('serviceCodeMaster',fn($q)=>$q->where('category','addition'))->get();
            if($actual->pluck('service_code_master_id')->sort()->values()->all()!==$expected->pluck('id')->sort()->values()->all())$this->fail($record,'addition_record_stale','加算の保存済み明細が現在の条件と一致しません。再計算してください。');
            foreach($actual as $row)if((int)$row->units!==(int)$expected->firstWhere('id',$row->service_code_master_id)->unit_count)$this->fail($record,'addition_units_stale','加算単位が現在のマスターと一致しません。');
            if($record->status==='attended'){
                $snapshot=app(BillingTimeAssessment::class)->assess($record,$detail->service_type);
                foreach($detail->dailyServiceRecords()->where('usage_record_id',$record->id)->get() as $daily)
                    if($daily->calculation_snapshot!==null&&$daily->calculation_snapshot!==$snapshot)$this->fail($record,'billing_evidence_stale','算定ルール・計画・実績が計算時と変わっています。再計算してください。');
            }
        }
        if ($records->count() !== (int) $detail->total_days || $dailyBase->count() !== $records->count()) {
            throw ValidationException::withMessages(['billing' => $period->year_month . '：保存済み出席日数・基本報酬実績が現在の請求対象実績と一致しません。対象月の再計算が必要です。']);
        }
    }

    private function attendances(BillingPeriod $period)
    {
        return UsageRecord::where('facility_id', $period->facility_id)
            ->when($period->claimChildIds!==null,fn($q)=>$q->whereIn('child_id',$period->claimChildIds))->where('billing_target', true)
            ->where('status', 'attended')->where('date', 'like', $period->year_month . '%')->orderBy('date')->orderBy('id');
    }

    private function fail(UsageRecord $record, string $reason, string $message): never
    {
        throw ValidationException::withMessages(['billing' => $record->date->format('Y-m-d')
            . '（児童ID ' . $record->child_id . '） [' . $reason . '] ' . $message
            . ' 処理を中止しました。明細の保存・確定・請求書出力はできません。']);
    }
}
