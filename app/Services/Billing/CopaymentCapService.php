<?php

namespace App\Services\Billing;

use App\Models\BillingDetail;
use App\Models\BillingPeriod;
use App\Models\AuditLog;
use App\Services\RecipientCertificateSelection;
use App\Models\CopaymentCapDetail;
use App\Models\CopaymentCapManagement;
use App\Models\Child;
use App\Models\ExternalFacility;
use App\Models\Facility;
use App\Models\GuardianInvoice;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

/**
 * 上限額管理・他事業所按分計算
 */
class CopaymentCapService
{
    // 第6 Ⅰ 2 (2) の障害児通所支援。旧登録値もこの区分に含める。
    private const PRIORITY_SERVICE_TYPES = [
        'child_development', 'after_school', 'home_visit', 'visit_support', 'jidou', 'houday',
    ];

    /**
     * 児童の月間上限管理を計算
     */
    public function calculateCap(Child $child, string $yearMonth, int $facilityId, ?int $managingOverride = null): ?CopaymentCapManagement
    {
        abort_unless($child->facility_id === $facilityId,403);
        abort_unless($managingOverride === null || $managingOverride === $facilityId,403);
        return DB::transaction(function()use($child,$yearMonth,$facilityId,$managingOverride){
        $this->lockMonth($facilityId,$yearMonth);
        $billed=BillingDetail::where('child_id',$child->id)->whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facilityId)->where('year_month',$yearMonth))->first();
        $serviceDate=$billed?null:\App\Models\UsageRecord::where('facility_id',$facilityId)->where('child_id',$child->id)->where('billing_target',true)->whereIn('status',['attended','absent_notice'])->where('date','like',$yearMonth.'%')->get(['date'])->map(fn($r)=>$r->date->format('Y-m-d'))->min();
        $certificate=RecipientCertificateSelection::forMonth($child->recipientCertificates()->get(),$yearMonth,$billed?->recipient_certificate_id,$serviceDate);

        if (!$certificate || !$certificate->is_cap_management_target || $certificate->is_free_of_charge) {
            return null;
        }

        $capAmount = $certificate->copayment_cap_monthly ?? 0;
        if ($capAmount <= 0) {
            return null;
        }

        $managingFacilityId = $managingOverride ?? $certificate->cap_managing_facility_id ?? $facilityId;


            $existing = CopaymentCapManagement::where([
                'child_id' => $child->id,
                'year_month' => $yearMonth,
                'managing_facility_id' => $managingFacilityId,
            ])->lockForUpdate()->first();

            // 確定済の場合は再計算しない
            if ($existing && $existing->status === 'confirmed') {
                return $existing->load('details');
            }

            $this->assertMonthUnlocked($facilityId,$yearMonth,$child->id);
            $management = CopaymentCapManagement::updateOrCreate(
                [
                    'child_id'              => $child->id,
                    'year_month'            => $yearMonth,
                    'managing_facility_id'  => $managingFacilityId,
                ],
                [
                    'cap_amount' => $capAmount,
                ]
            );

            // 既存の明細を金額情報を保持しながら再生成する準備
            $previousExternalAmounts = $management->details()
                ->where('billable_facility_type', ExternalFacility::class)
                ->get()
                ->keyBy('billable_facility_id');

            AuditLog::record('cap.calculation_rows_replaced',$management,
                ['detail_ids'=>$management->details()->pluck('id')->all()],['source_certificate_id'=>$certificate->id]);
            $management->details()->delete();

            // この児童の自社事業所の請求明細
            $billingDetails = BillingDetail::where('child_id', $child->id)
                ->whereHas('billingPeriod', function ($q) use ($yearMonth,$facilityId) {
                    $q->where('year_month', $yearMonth)->where('facility_id',$facilityId);
                })
                ->with('billingPeriod.facility')
                ->get();

            foreach ($billingDetails as $detail) {
                $facility = $detail->billingPeriod->facility;
                $copayment = $detail->copayment_amount;

                CopaymentCapDetail::create([
                    'copayment_cap_management_id' => $management->id,
                    'facility_id'                 => $facility->id,
                    'billable_facility_type'      => Facility::class,
                    'billable_facility_id'        => $facility->id,
                    'facility_name'               => $facility->name,
                    'total_amount'                => $detail->total_amount,
                    'copayment_amount'            => $copayment,
                    'adjusted_amount'             => $copayment,
                    'is_managing_facility'        => $facility->id === $managingFacilityId,
                ]);
            }

            // 受給者証に紐付く他社事業所の枠を作成（金額は手入力）
            foreach ($certificate->externalFacilities as $externalFacility) {
                $prev = $previousExternalAmounts->get($externalFacility->id);
                $copayment = $prev?->copayment_amount ?? 0;

                CopaymentCapDetail::create([
                    'copayment_cap_management_id' => $management->id,
                    'facility_id'                 => null,
                    'billable_facility_type'      => ExternalFacility::class,
                    'billable_facility_id'        => $externalFacility->id,
                    'facility_name'               => $externalFacility->name,
                    'total_amount'                => $prev?->total_amount ?? 0,
                    'copayment_amount'            => $copayment,
                    'adjusted_amount'             => $copayment,
                    'is_managing_facility'        => false,
                    'amounts_recorded'            => $prev ? $prev->amounts_recorded : false,
                ]);
            }

            $this->recomputeAllocation($management->fresh('details'));

            return $management->fresh('details');
        });
    }

    /**
     * 複数事業所間での上限額調整
     *
     * 既定は国保連の上限額管理事務の標準である「管理事業所優先充当方式」:
     *   1. 管理事業所が自事業所の利用者負担を上限額まで優先的に充当
     *   2. 残額を同順位の協力事業所の総費用額が多い順に充当
     * こども家庭庁「障害児通所給付費に係る通所給付決定事務等について」
     * 令和8年3月版 第6 Ⅲ 2 (2) オ
     * 自治体が按分方式を指定している場合は config(billing.cap_allocation_method)
     * を 'proportional' に設定する。
     */
    private function allocateAmongFacilities(
        CopaymentCapManagement $management,
        int $capAmount,
        int $totalCopayment,
        int $managingFacilityId
    ): void {
        $details = $management->details;

        if (config('billing.cap_allocation_method', 'priority') === 'proportional') {
            $this->allocateProportionally($details, $capAmount, $totalCopayment, $managingFacilityId);
        } else {
            $this->allocateByPriority($details, $capAmount, $managingFacilityId);
        }

        $management->update([
            'total_copayment'     => $totalCopayment,
            'adjusted_copayment'  => $capAmount,
            'management_result'   => '3',
            'status'              => in_array($management->status, ['sent','received','confirmed']) ? $management->status : 'created',
        ]);
    }

    /** 管理事業所優先充当方式（標準） */
    private function allocateByPriority($details, int $capAmount, int $managingFacilityId): void
    {
        $remaining = $capAmount;

        // 1. 管理事業所へ優先充当
        $managingDetail = $details->firstWhere('facility_id', $managingFacilityId);
        if ($managingDetail) {
            $adjusted = min($remaining, (int) $managingDetail->copayment_amount);
            $managingDetail->update(['adjusted_amount' => $adjusted]);
            $remaining -= $adjusted;
        }

        $partners = $details->reject(fn (CopaymentCapDetail $detail) => $detail->facility_id === $managingFacilityId)
            ->sortByDesc(fn (CopaymentCapDetail $detail) => (int) $detail->total_amount);
        foreach ($partners as $detail) {
            $adjusted = min($remaining, (int) $detail->copayment_amount);
            $detail->update(['adjusted_amount' => $adjusted]);
            $remaining -= $adjusted;
        }
    }

    /** 比例按分方式（自治体指定がある場合のみ） */
    private function allocateProportionally($details, int $capAmount, int $totalCopayment, int $managingFacilityId): void
    {
        $allocatedTotal = 0;

        foreach ($details as $detail) {
            if ($detail->facility_id === $managingFacilityId) {
                continue; // 管理事業所は最後に計算
            }

            // 按分: 上限額 × (当該事業所負担額 / 全事業所合計)
            $adjusted = (int) floor($capAmount * $detail->copayment_amount / $totalCopayment);
            $detail->update(['adjusted_amount' => $adjusted]);
            $allocatedTotal += $adjusted;
        }

        // 管理事業所は端数を引き受け
        $managingDetail = $details->firstWhere('facility_id', $managingFacilityId);
        if ($managingDetail) {
            $managingDetail->update(['adjusted_amount' => $capAmount - $allocatedTotal]);
        }
    }

    /**
     * 上限管理結果を自社の請求明細（billing_details）へ反映する。
     * 国保連明細書の「上限額管理事業所番号・管理結果・管理結果額」欄の元データ。
     * 確定済みの明細は変更しない。
     */
    public function syncBillingDetails(CopaymentCapManagement $management): void
    {
        $managingFacilityCode = Facility::find($management->managing_facility_id)?->facility_code;

        foreach ($management->details as $capDetail) {
            if ($capDetail->billable_facility_type !== Facility::class || !$capDetail->facility_id) {
                continue;
            }

            $billingDetail = BillingDetail::where('child_id', $management->child_id)
                ->where('status', 'draft')
                ->whereHas('billingPeriod', function ($q) use ($management, $capDetail) {
                    $q->where('year_month', $management->year_month)
                      ->where('facility_id', $capDetail->facility_id);
                })
                ->first();

            if (!$billingDetail) {
                continue;
            }

            $adjusted = (int) $capDetail->adjusted_amount;
            if ((int) $billingDetail->copayment_cap_applied !== $adjusted && GuardianInvoice::where('facility_id', $capDetail->facility_id)
                ->where('child_id', $management->child_id)->where('year_month', $management->year_month)
                ->get()->contains(fn ($invoice) => (int) $invoice->paid_amount > 0 || in_array($invoice->payment_status, ['paid', 'partial'], true))) {
                throw ValidationException::withMessages(['billing' => '入金記録のある請求の負担額は変更できません。訂正内容を確認してください。']);
            }
            $billingDetail->update([
                'cap_management_result_code' => $management->management_result,
                'cap_managing_facility_code' => $managingFacilityCode,
                'cap_result_amount'          => $adjusted,
                'copayment_cap_applied'      => $adjusted,
                'insurance_amount'           => $billingDetail->total_amount - $adjusted,
            ]);
        }
    }

    /**
     * 既存明細から合計と按分を再計算（他社金額更新後などに呼ぶ）
     */
    public function recomputeAllocation(CopaymentCapManagement $management): void
    {
        DB::transaction(function () use ($management) {
            $management=$this->lockMutable($management);
            $details = $management->load('details')->details;
            $capAmount = $management->cap_amount;
            $managingFacilityId = $management->managing_facility_id;
            $own = $details->firstWhere('facility_id', $managingFacilityId);
            $ownReachesCap = $own && (int) $own->copayment_amount >= $capAmount;
            $totalCopayment = (int) $details->sum('copayment_amount');
            if ($issue = $this->allocationIssue($management)) {
                $pending = ['status' => 'draft'];
                if ($issue !== 'cap_external_amounts_unrecorded') {
                    $pending['total_copayment'] = $totalCopayment;
                }
                $management->update($pending);
                return;
            }

            $management->update(['status' => in_array($management->status, ['sent', 'received', 'confirmed'], true) ? $management->status : 'created']);

            if ($ownReachesCap) {
                $this->allocateByPriority($details, $capAmount, $managingFacilityId);
                $management->update(['total_copayment' => $totalCopayment, 'adjusted_copayment' => $capAmount, 'management_result' => '1']);
                $this->syncBillingDetails($management->fresh('details'));
                return;
            }
            if ($totalCopayment <= $capAmount) {
                foreach ($details as $d) {
                    $d->update(['adjusted_amount' => $d->copayment_amount]);
                }
                $management->update([
                    'total_copayment'    => $totalCopayment,
                    'adjusted_copayment' => $totalCopayment,
                    'management_result'  => '2',
                ]);
                $this->syncBillingDetails($management->fresh('details'));
                return;
            }

            $this->allocateAmongFacilities($management, $capAmount, $totalCopayment, $managingFacilityId);
            $this->syncBillingDetails($management->fresh('details'));
        });
    }

    public function allocationIssue(CopaymentCapManagement $management): ?string
    {
        $management->loadMissing('details');
        $own = $management->details->firstWhere('facility_id', $management->managing_facility_id);
        $remaining = (int) $management->cap_amount - (int) $own?->copayment_amount;
        if ($remaining <= 0) {
            return null;
        }

        $partners = $management->details->reject(fn (CopaymentCapDetail $detail) => $detail->facility_id === $management->managing_facility_id);
        if ($partners->contains(fn (CopaymentCapDetail $detail) => !$detail->hasRecordedAmounts())) {
            return 'cap_external_amounts_unrecorded';
        }
        if (config('billing.cap_allocation_method', 'priority') === 'proportional' || $partners->sum('copayment_amount') <= $remaining) {
            return null;
        }

        $chargedPartners = $partners->filter(fn (CopaymentCapDetail $detail) => $detail->copayment_amount > 0);
        $chargedPartners->loadMissing('billableFacility');
        if ($chargedPartners->contains(fn (CopaymentCapDetail $detail) => !in_array($detail->billableFacility?->service_type, self::PRIORITY_SERVICE_TYPES, true))) {
            return 'cap_service_priority_unknown';
        }

        // The official rules do not resolve equal costs at the point where the remaining cap runs out.
        foreach ($chargedPartners->sortByDesc('total_amount')->groupBy('total_amount') as $sameCost) {
            if ($remaining <= 0) {
                break;
            }
            $groupCopayment = (int) $sameCost->sum('copayment_amount');
            if ($sameCost->count() > 1 && $groupCopayment > $remaining) {
                return 'cap_priority_tie';
            }
            $remaining -= $groupCopayment;
        }

        return null;
    }

    public function assertReadyForConfirmation(CopaymentCapManagement $management, array $waivedPartyIds = []): void
    {
        $management->loadMissing('details');
        foreach ($management->details as $detail) {
            if (!$detail->hasRecordedAmounts() && !in_array((int) $detail->billable_facility_id, $waivedPartyIds, true)) {
                IssueCatalog::raise('cap_external_amounts_unrecorded');
            }
        }
        if ($issue = $this->allocationIssue($management)) {
            IssueCatalog::raise($issue);
        }
    }

    public function hasUnresolvedPriorityTie(CopaymentCapManagement $management): bool
    {
        return $management->status !== 'confirmed'
            && $this->allocationIssue($management) === 'cap_priority_tie'
            && !BillingClaimScope::locked($management->managing_facility_id, $management->year_month, $management->child_id);
    }

    public function resultOutputChildIds(int $facilityId, string $month): ?array
    {
        $results = CopaymentCapManagement::where('managing_facility_id', $facilityId)
            ->where('year_month', $month)->with('details.billableFacility')->get();
        $eligible = $results->reject(fn (CopaymentCapManagement $result) => $this->hasUnresolvedPriorityTie($result));
        if ($eligible->count() === $results->count()) {
            return null;
        }
        if ($eligible->isEmpty()) {
            IssueCatalog::raise('cap_priority_tie');
        }

        return $eligible->pluck('child_id')->values()->all();
    }

    public function lockMonth(int $facilityId,string $month): void
    {
        Facility::whereKey($facilityId)->lockForUpdate()->firstOrFail();
        BillingPeriod::where('facility_id',$facilityId)->where('year_month',$month)->lockForUpdate()->first();
    }

    private function assertMonthUnlocked(int $facilityId,string $month,?int $child=null): void
    {
        $period=BillingPeriod::where('facility_id',$facilityId)->where('year_month',$month)->first();
        if($period?->isLocked()&&($child===null||BillingClaimScope::locked($facilityId,$month,$child)))throw ValidationException::withMessages(['billing'=>$month.'の請求は確定・提出済みのため、上限管理の内容は変更できません。正式な訂正手続を確認してください。']);
    }

    public function lockMutable(CopaymentCapManagement $management,bool $allowConfirmed=false): CopaymentCapManagement
    {
        $this->lockMonth($management->managing_facility_id,$management->year_month);
        $this->assertMonthUnlocked($management->managing_facility_id,$management->year_month,$management->child_id);
        $locked=CopaymentCapManagement::whereKey($management->id)->lockForUpdate()->firstOrFail();
        if(!$allowConfirmed&&$locked->status==='confirmed')throw ValidationException::withMessages(['billing'=>'上限管理結果票は確定済みです。請求が未確定の場合だけ、結果票の確定を戻してから修正してください。']);
        return $locked;
    }

    /**
     * 月次上限管理の一括計算
     */
    public function calculateMonthlyCapManagement(int $facilityId, string $yearMonth): array
    {
        return DB::transaction(function()use($facilityId,$yearMonth){
        $this->lockMonth($facilityId,$yearMonth);$this->assertMonthUnlocked($facilityId,$yearMonth);
        $results = [];

        $children=Child::where('facility_id',$facilityId)->whereHas('recipientCertificates')->get();

        foreach ($children as $child) {
            $result = $this->calculateCap($child, $yearMonth, $facilityId);
            if ($result) {
                $results[] = $result;
            }
        }

        return $results;
        });
    }
}
