<?php

namespace App\Services\Billing;

use App\Exceptions\BillingPeriodLockedException;
use App\Models\BillingDetail;
use App\Models\BillingDetailLine;
use App\Models\BillingPeriod;
use App\Models\Child;
use App\Models\DailyServiceRecord;
use App\Models\Facility;
use App\Models\RecipientCertificate;
use App\Models\UsageRecord;
use App\Models\AuditLog;
use App\Models\ClaimReturn;
use App\Models\GuardianInvoice;
use App\Services\TransportEvidence;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 月次請求計算のメインエンジン
 */
class BillingCalculationService
{
    public function __construct(
        private ServiceCodeResolver $codeResolver,
        private CopaymentCapService $capService,
        private BillingCompletenessGuard $completeness,
    ) {}

    /**
     * 月次請求を計算
     */
    public function calculateMonthlyBilling(int $facilityId, string $yearMonth, ?array $childIds=null): BillingPeriod
    {
        $facility = Facility::findOrFail($facilityId);

        // 確定済み・提出済みの期間は再計算で明細を破壊しない（過誤・返戻処理を経ること）
        $existing = BillingPeriod::where('facility_id', $facility->id)
            ->where('year_month', $yearMonth)
            ->first();

        if ($existing && $existing->isLocked() && $childIds===null) {
            throw new BillingPeriodLockedException(
                \App\Services\Billing\BillingGuide::text('php_f698159946', ['value1'=>$yearMonth, 'value2'=>$existing->status_label])
            );
        }

        return DB::transaction(function () use ($facility, $yearMonth, $childIds) {
            Facility::whereKey($facility->id)->lockForUpdate()->firstOrFail();
            $locked = BillingPeriod::where('facility_id', $facility->id)
                ->where('year_month', $yearMonth)->lockForUpdate()->first();
            if ($locked && $locked->isLocked() && $childIds===null) {
                throw new BillingPeriodLockedException(\App\Services\Billing\BillingGuide::text('php_fea51fc630', ['value1'=>$yearMonth]));
            }

            if($childIds!==null){
                $childIds=array_values(array_unique(array_map('intval',$childIds)));
                $cases=BillingClaimScope::cases($facility->id,$yearMonth);
                foreach($childIds as $id){
                    if(BillingClaimScope::locked($facility->id,$yearMonth,$id)||$cases->get($id)?->on_hold)
                        IssueCatalog::raise('calculation_child_locked');
                    if(!Child::where('facility_id',$facility->id)->whereKey($id)->exists())abort(403);
                }
            }
            $period=$locked??BillingPeriod::create(['facility_id'=>$facility->id,'year_month'=>$yearMonth,'status'=>'draft']);
            $originalStatus=$period->status;
            if(!$period->isLocked())$period->update(['status'=>'calculating']);
            if($childIds!==null)$period=BillingClaimScope::select($period,$childIds);

            // Keep detail IDs: invoices, payments, returns and correction requests refer to them.
            $previous = $period->billingDetails()->withCount(['dailyServiceRecords','billingDetailLines'])->lockForUpdate()->get();
            $beforeAudit=$previous->map(fn($row)=>$row->only(['id','child_id','total_amount','copayment_amount','copayment_cap_applied','daily_service_records_count','billing_detail_lines_count']))->all();
            $invoices = GuardianInvoice::whereIn('billing_detail_id', $previous->modelKeys())
                ->lockForUpdate()->get();

            // 対象の児童を取得（当月に請求対象の利用記録がある児童）
            $children = $this->getTargetChildren($facility->id, $yearMonth);
            $held=BillingClaimScope::cases($facility->id,$yearMonth)->where('on_hold',true)->keys()->all();
            $children=$children->reject(fn($c)=>in_array($c->id,$held,true));
            if($childIds!==null)$children=$children->whereIn('id',$childIds);
            else $period=BillingClaimScope::select($period,$children->pluck('id')->merge($previous->pluck('child_id'))->reject(fn($id)=>in_array($id,$held,true))->all());
            $previous=$previous->reject(fn($d)=>in_array($d->child_id,$held,true));

            $retained = [];
            foreach ($children as $child) {
                $detail = $this->calculateChildBilling($period, $child, $facility, $yearMonth);
                if ($detail) $retained[] = $detail->id;
            }

            foreach ($previous->whereNotIn('id', $retained) as $obsolete) {
                if ($invoices->contains('billing_detail_id', $obsolete->id)
                    || $obsolete->errorClaims()->exists()
                    || $obsolete->claimReturns()->exists()
                    || ClaimReturn::where('resubmitted_billing_detail_id', $obsolete->id)->exists()) {
                    IssueCatalog::raise('calculation_obsolete_referenced',['month'=>$yearMonth]);
                }
                $obsolete->dailyServiceRecords()->delete();
                $obsolete->delete();
            }
            foreach($previous as $before){
                $after=$period->billingDetails()->find($before->id);
                if($after)$this->restoreUnchangedCapResult($before,$after,$facility);
            }
            foreach ($invoices as $invoice) {
                $paid = (int) $invoice->paid_amount > 0 || $invoice->paid_at
                    || in_array($invoice->payment_status, ['paid', 'partial'], true);
                $detail = $period->billingDetails()->find($invoice->billing_detail_id);
                if ($paid && (!$detail || (int) $invoice->copayment_amount !== (int) $detail->copayment_cap_applied)) {
                    IssueCatalog::raise('paid_copayment_change',['month'=>$yearMonth,'before'=>(int)$invoice->copayment_amount,'after'=>$detail?(int)$detail->copayment_cap_applied:null,'paid'=>(int)$invoice->paid_amount]);
                }
            }

            $this->completeness->assertCalculation($period);
            $period->update(['status' => in_array($originalStatus,['confirmed','submitted','completed'],true)?$originalStatus:'draft']);
            AuditLog::record('billing.recalculated', $period,
                ['detail_ids' => $previous->modelKeys(),'details'=>$beforeAudit],
                ['detail_ids' => $retained,'details'=>$period->billingDetails()->withCount(['dailyServiceRecords','billingDetailLines'])->get()->map(fn($row)=>$row->only(['id','child_id','total_amount','copayment_amount','copayment_cap_applied','daily_service_records_count','billing_detail_lines_count']))->all()]);

            return $period->load('billingDetails.child', 'billingDetails.billingDetailLines');
        });
    }

    /** Preserve an existing allocation decision only while its financial source is unchanged. */
    private function restoreUnchangedCapResult(BillingDetail $before,BillingDetail $after,Facility $facility):void
    {
        if($before->cap_result_amount===null||!in_array((string)$before->cap_management_result_code,['1','2','3'],true)
            ||!preg_match('/^\d{10}$/D',(string)$before->cap_managing_facility_code))return;
        foreach(['recipient_certificate_id','service_type','total_days','total_units','unit_price_yen','total_amount','copayment_amount','copayment_cap'] as $field){
            if((string)$before->$field!==(string)$after->$field)return;
        }
        $certificate=$after->recipientCertificate;$amount=(int)$before->cap_result_amount;
        if(!$certificate||$certificate->child_id!==$after->child_id||!$certificate->is_cap_management_target||$certificate->is_free_of_charge
            ||(int)$after->copayment_cap<=0||$amount<0||$amount>min((int)$after->copayment_amount,(int)$after->copayment_cap))return;
        $code=(string)$before->cap_management_result_code;
        if($code==='2'&&$amount!==(int)$after->copayment_amount)return;
        if((string)$before->cap_managing_facility_code===(string)$facility->facility_code){
            $management=\App\Models\CopaymentCapManagement::where('managing_facility_id',$facility->id)
                ->where('child_id',$after->child_id)->where('year_month',$after->billingPeriod->year_month)->with('details')->lockForUpdate()->first();
            $own=$management?->details->firstWhere('facility_id',$facility->id);
            if(!$own||(int)$management->cap_amount!==(int)$after->copayment_cap
                ||(string)$management->management_result!==$code||(int)$own->total_amount!==(int)$after->total_amount
                ||(int)$own->copayment_amount!==(int)$after->copayment_amount||(int)$own->adjusted_amount!==$amount)return;
        }else{
            $manager=$certificate->externalFacilities()->where('external_facilities.facility_id',$facility->id)->get()
                ->contains(fn($party)=>(string)$party->facility_number===(string)$before->cap_managing_facility_code);
            if(!$manager||($code==='1'&&$amount!==0))return;
        }
        $values=$before->only(['cap_management_result_code','cap_managing_facility_code','cap_result_amount']);
        $values+=['copayment_cap_applied'=>$amount,'insurance_amount'=>(int)$after->total_amount-$amount];
        $after->update($values);
        AuditLog::record('billing.cap_result_preserved',$after,null,$values);
    }

    /**
     * 児童別の請求計算
     */
    private function calculateChildBilling(
        BillingPeriod $period,
        Child $child,
        Facility $facility,
        string $yearMonth
    ): ?BillingDetail {
        // 当月の請求対象利用記録を取得
        $usageRecords = UsageRecord::where('child_id', $child->id)
            ->where('facility_id', $facility->id)
            ->where('billing_target', true)
            ->where('date', 'like', $yearMonth . '%')
            ->whereIn('status', ['attended', 'absent_notice'])
            ->orderBy('date')
            ->get();

        if ($usageRecords->isEmpty()) {
            return null;
        }

        $info=\App\Services\ChildServiceType::forDate($facility->id,$child->id,$usageRecords->first()->date->format('Y-m-d'));
        if (!$info['type']) IssueCatalog::raise($info['reason_code'],['date'=>$usageRecords->first()->date->format('Y-m-d')]);
        $certificate=RecipientCertificate::findOrFail($info['certificate_id']);
        $serviceType=$info['type'];

        $existing = $period->billingDetails()->where('child_id', $child->id)->lockForUpdate()->get();
        if ($existing->count() > 1) {
            IssueCatalog::raise('service_details_ambiguous',['month'=>$yearMonth]);
        }
        $detail = $existing->first() ?? new BillingDetail();
        // These are derived calculation rows; original attendance and linked financial records stay intact.
        if ($detail->exists) {
            $detail->dailyServiceRecords()->delete();
            $detail->billingDetailLines()->delete();
        }
        $detail->fill([
            'billing_period_id'        => $period->id,
            'child_id'                 => $child->id,
            'recipient_certificate_id' => $certificate->id,
            'service_type'             => $serviceType,
            'total_days'               => 0,
            'total_units'              => 0,
            'unit_price_yen'           => $facility->area_unit_price,
            'total_amount'             => 0,
            'insurance_amount'         => 0,
            'copayment_amount'         => 0,
            'copayment_cap'            => $certificate->copayment_cap_monthly ?? 0,
            'copayment_cap_applied'    => 0,
            'status'                   => 'draft',
            'cap_management_result_code' => null,
            'cap_managing_facility_code' => null,
            'cap_result_amount' => null,
            'adjustment_note' => null,
            'adjusted_by' => null,
            'adjusted_at' => null,
        ])->save();

        // 日別サービス実績を生成（加算の月回数上限をカウントしながら適用）
        $totalDays = 0;
        $additionMonthlyCounts = [];
        $reductionReview = app(BillingReductionReview::class)->forMonth($facility->id, $yearMonth, $serviceType);
        $reductions = $reductionReview['affected'][$child->id] ?? [];
        $professional = app(ProfessionalSupportBilling::class)->assessMonth($facility->id, $yearMonth, $child->id)['charges'];
        foreach ($usageRecords as $record) {
            $this->processUsageRecord($record, $detail, $facility, $serviceType, $yearMonth, $additionMonthlyCounts, $professional[$record->id] ?? null, $reductions[$record->date->toDateString()] ?? null);
            if ($record->status === 'attended') {
                $totalDays++;
            }
        }

        // 明細行を集計（サービスコード別）
        $this->aggregateDetailLines($detail);
        app(BillingMonthlyReduction::class)->apply($detail, $reductionReview);

        // 処遇改善加算等の率ベース加算（基本+加算の合計単位数 × 加算率）
        $this->applyRateBasedAdditions($detail, $facility, $yearMonth);

        // 合計計算
        $totalUnits = $detail->billingDetailLines()->sum('total_units');
        $totalAmount = (int) floor($totalUnits * $facility->area_unit_price);
        $copaymentRate = $certificate->copayment_rate ?? 10;
        $copaymentAmount = (int) floor($totalAmount * $copaymentRate / 100);

        // 就学前児童発達支援の無償化対象は利用者負担なし
        if ($certificate->is_free_of_charge) {
            $copaymentAmount = 0;
        }

        $copaymentCap = $certificate->copayment_cap_monthly ?? 0;
        $copaymentCapApplied = $copaymentCap > 0 ? min($copaymentAmount, $copaymentCap) : $copaymentAmount;
        $insuranceAmount = $totalAmount - $copaymentCapApplied;

        $detail->update([
            'total_days'            => $totalDays,
            'total_units'           => $totalUnits,
            'total_amount'          => $totalAmount,
            'insurance_amount'      => $insuranceAmount,
            'copayment_amount'      => $copaymentAmount,
            'copayment_cap_applied' => $copaymentCapApplied,
        ]);

        return $detail;
    }

    /**
     * 利用記録に対するサービスコードの適用
     */
    private function processUsageRecord(
        UsageRecord $record,
        BillingDetail $detail,
        Facility $facility,
        string $serviceType,
        string $yearMonth,
        array &$additionMonthlyCounts,
        ?\App\Models\ServiceCodeMaster $professional,
        ?array $reduction
    ): void {
        // 基本サービスコードの特定（基本報酬は出席日のみ算定。欠席日への算定は過請求となる）
        $baseCode = $record->status === 'attended'
            ? $this->completeness->resolve($record, $facility, $serviceType, $yearMonth)
            : null;

        $snapshot=$record->status==='attended'?app(BillingTimeAssessment::class)->assess($record,$serviceType):null;
        if ($baseCode) {
            $baseCode = app(BillingReductionClaimCode::class)->replacement($baseCode, $record->date->toDateString(), $reduction) ?? $baseCode;
            DailyServiceRecord::create([
                'calculation_snapshot'  => $snapshot,
                'usage_record_id'       => $record->id,
                'billing_detail_id'     => $detail->id,
                'service_code_master_id' => $baseCode->id,
                'service_code'          => $baseCode->service_code,
                'units'                 => $baseCode->unit_count,
                'start_time'            => $record->check_in_time,
                'end_time'              => $record->check_out_time,
                'is_pickup'             => TransportEvidence::performed($record, 'pickup'),
                'is_dropoff'            => TransportEvidence::performed($record, 'dropoff'),
            ]);
        }

        // 加算コードの適用（月回数上限付きの加算は上限到達で算定しない。例: 欠席時対応加算(Ⅰ) 月4回）
        try {$additions = $this->codeResolver->limitedAdditions($record, $facility, $yearMonth,$additionMonthlyCounts);}
        catch(\App\Exceptions\BaseCodeResolutionException $e){IssueCatalog::raise($e->issueCode??$e->reason,$e->issueValues+['date'=>$record->date->format('Y-m-d')]);}
        if ($additions->contains(fn ($code) => ServiceCodeResolver::isExtensionCode($code))) {
            app(ExtensionStaffingReview::class)->assertRecord($record, $serviceType);
        }
        if ($professional) {
            $additions->push($professional);
        }
        foreach ($additions as $addition) {
            DailyServiceRecord::create([
                'calculation_snapshot'  => $snapshot,
                'usage_record_id'       => $record->id,
                'billing_detail_id'     => $detail->id,
                'service_code_master_id' => $addition->id,
                'service_code'          => $addition->service_code,
                'units'                 => $addition->unit_count,
                'start_time'            => $record->check_in_time,
                'end_time'              => $record->check_out_time,
                'is_pickup'             => isset($addition->conditions['requires_pickup']),
                'is_dropoff'            => isset($addition->conditions['requires_dropoff']),
                'is_extension'          => isset($addition->calculation_rule['extension_tier'])||isset($addition->conditions['extension_tier']),
            ]);
        }
    }

    /**
     * 日別サービス実績をサービスコード別に集計して明細行を作成
     */
    private function aggregateDetailLines(BillingDetail $detail): void
    {
        $grouped = DailyServiceRecord::where('billing_detail_id', $detail->id)
            ->selectRaw('service_code_master_id, service_code, COUNT(*) as count, SUM(units) as total_units')
            ->groupBy('service_code_master_id', 'service_code')
            ->get();

        foreach ($grouped as $row) {
            $master = \App\Models\ServiceCodeMaster::find($row->service_code_master_id);
            BillingDetailLine::create([
                'billing_detail_id'     => $detail->id,
                'service_code_master_id' => $row->service_code_master_id,
                'service_code'          => $row->service_code,
                'service_name'          => $master?->service_name ?? '',
                'count'                 => $row->count,
                'units_per_count'       => $master?->unit_count ?? 0,
                'total_units'           => $row->total_units,
            ]);
        }
    }

    /**
     * 率ベース加算（福祉・介護職員等処遇改善加算等）を明細行に追加
     *
     * 単位数 = 基本報酬+各加算の合計単位数 × 加算率（1単位未満四捨五入）
     * ※端数処理は告示・自治体の取扱いを確認のうえ運用すること
     */
    private function applyRateBasedAdditions(BillingDetail $detail, Facility $facility, string $yearMonth): void
    {
        $settings = \App\Models\TreatmentImprovementSetting::where('facility_id', $facility->id)
            ->where('effective_from', '<=', $yearMonth . '-01')
            ->where(function ($q) use ($yearMonth) {
                $q->whereNull('effective_to')->orWhere('effective_to', '>=', $yearMonth . '-01');
            })
            ->with('serviceCodeMaster')
            ->get();

        if ($settings->isEmpty()) {
            return;
        }

        $baseUnits = (int) $detail->billingDetailLines()->sum('total_units');
        if ($baseUnits <= 0) {
            return;
        }

        foreach ($settings as $setting) {
            $master = $setting->serviceCodeMaster;
            if (!$master || $master->service_type !== $detail->service_type || ProfessionalSupportBilling::currentCode($master)
                || ($yearMonth >= '2026-04' && ProfessionalSupportBilling::legacyCode($master))) {
                continue;
            }

            $units = (int) round($baseUnits * (float) $setting->rate / 100);
            if ($units <= 0) {
                continue;
            }

            BillingDetailLine::create([
                'billing_detail_id'      => $detail->id,
                'service_code_master_id' => $master->id,
                'service_code'           => $master->service_code,
                'service_name'           => $master->service_name,
                'count'                  => 1,
                'units_per_count'        => $units,
                'total_units'            => $units,
            ]);
        }
    }

    /**
     * 当月に請求対象の利用記録がある児童を取得
     */
    private function getTargetChildren(int $facilityId, string $yearMonth): Collection
    {
        return Child::where('facility_id', $facilityId)
            ->whereHas('usageRecords', function ($q) use ($yearMonth, $facilityId) {
                $q->where('facility_id', $facilityId)
                  ->where('billing_target', true)
                  ->where('date', 'like', $yearMonth . '%')
                  ->whereIn('status', ['attended', 'absent_notice']);
            })
            ->with('recipientCertificates')
            ->orderBy('name_kana')
            ->get();
    }
}
