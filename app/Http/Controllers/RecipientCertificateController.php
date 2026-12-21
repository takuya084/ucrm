<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreRecipientCertificateRequest;
use App\Http\Requests\UpdateRecipientCertificateRequest;
use App\Models\Child;
use App\Models\ExternalFacility;
use App\Models\RecipientCertificate;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\AuditLog;

class RecipientCertificateController extends Controller
{
    /** 登録フォーム */
    public function create(Child $child)
    {
        abort_if($child->facility_id !== $this->facilityId(), 403);
        return Inertia::render('Children/Certificate/Create', [
            'billingReturnMonth'=>$this->billingReturnMonth(),'billingGuide'=>\App\Services\Billing\BillingGuide::all(),
            'child'              => $child->only('id', 'name'),
            'externalFacilities' => $this->externalFacilityOptions(),
            'decisionCodes'      => $this->decisionCodeOptions(),
        ]);
    }

    /** 登録処理 */
    public function store(StoreRecipientCertificateRequest $request, Child $child)
    {
        abort_if($child->facility_id !== $this->facilityId(), 403);
        $billingMonth=$this->billingReturnMonth();
        DB::transaction(function () use ($request, $child) {
            \App\Models\Facility::whereKey($child->facility_id)->lockForUpdate()->firstOrFail();
            Child::whereKey($child->id)->lockForUpdate()->firstOrFail();
            $data=$request->validated();$externalIds=$data['external_facility_ids']??[];unset($data['external_facility_ids']);
            if(!empty($data['cap_managing_external_facility_id']))$externalIds=array_values(array_unique([...$externalIds,(int)$data['cap_managing_external_facility_id']]));
            $this->assertNoOverlap($child,$data);
            $certificate=$child->recipientCertificates()->create($data);
            $certificate->externalFacilities()->sync($externalIds);
            AuditLog::record('recipient_certificate.parties_changed',$certificate,null,['external_facility_ids'=>$externalIds]);
        });

        return ($billingMonth?to_route('billing.workflow.index',['month'=>$billingMonth]+(request()->boolean('inspection')?['child_id'=>$child->id,'resume_stage'=>'submission']:[])):to_route('children.show',$child))
            ->with(['message' => '受給者証を登録しました。', 'status' => 'success']);
    }

    /** 編集フォーム */
    public function edit(Child $child, RecipientCertificate $certificate)
    {
        abort_if($child->facility_id !== $this->facilityId(), 403);
        abort_if($certificate->child_id !== $child->id, 404);

        return Inertia::render('Children/Certificate/Edit', [
            'billingReturnMonth'=>$this->billingReturnMonth(),'billingGuide'=>\App\Services\Billing\BillingGuide::all(),
            'child'               => $child->only('id', 'name'),
            // 日付は入力欄（type=date）の形式で渡す。日時の形式のままだと空欄になり、保存すると有効期間が消える
            'certificate'         => array_merge($certificate->toArray(), [
                'valid_from' => $certificate->valid_from?->format('Y-m-d'),
                'valid_to'   => $certificate->valid_to?->format('Y-m-d'),
                'issue_date' => $certificate->issue_date?->format('Y-m-d'),
            ]),
            'externalFacilities'  => $this->externalFacilityOptions(),
            'linkedExternalIds'   => $certificate->externalFacilities()->pluck('external_facilities.id'),
            'decisionCodes'       => $this->decisionCodeOptions(),
            'contracts'           => \App\Models\Contract::where('child_id', $child->id)->where('facility_id', $child->facility_id)
                ->where(fn ($q) => $q->where('recipient_certificate_id', $certificate->id)->orWhereNull('recipient_certificate_id'))
                ->orderBy('contract_start_date')->orderBy('id')
                ->get(['id', 'recipient_certificate_id', 'contracted_amount', 'contract_start_date', 'contract_end_date', 'first_service_date', 'record_number'])
                ->map(fn ($c) => ['id' => $c->id, 'contracted_amount' => $c->contracted_amount, 'record_number' => $c->record_number,
                    'contract_start_date' => $c->contract_start_date?->format('Y-m-d'), 'contract_end_date' => $c->contract_end_date?->format('Y-m-d'),
                    'first_service_date' => $c->first_service_date?->format('Y-m-d')]),
        ]);
    }

    /** 更新処理 */
    public function update(
        UpdateRecipientCertificateRequest $request,
        Child $child,
        RecipientCertificate $certificate
    ) {
        abort_if($child->facility_id !== $this->facilityId(), 403);
        abort_if($certificate->child_id !== $child->id, 404);
        $billingMonth=$this->billingReturnMonth();

        DB::transaction(function () use ($request,$child,$certificate) {
            \App\Models\Facility::whereKey($child->facility_id)->lockForUpdate()->firstOrFail();
            Child::whereKey($child->id)->lockForUpdate()->firstOrFail();
            $data=$request->validated();$externalIds=$data['external_facility_ids']??[];unset($data['external_facility_ids']);
            if(!empty($data['cap_managing_external_facility_id']))$externalIds=array_values(array_unique([...$externalIds,(int)$data['cap_managing_external_facility_id']]));
            $this->assertNoOverlap($child,$data,$certificate->id);
            $months=\App\Models\BillingDetail::where('child_id',$child->id)->where('recipient_certificate_id',$certificate->id)->whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$child->facility_id))->with('billingPeriod')->get()->pluck('billingPeriod.year_month')->unique();
            foreach($months as $month)app(\App\Services\Billing\BillingWorkflow::class)->upgradeValidEvidence($child->facility_id,$month);
            $before=$certificate->externalFacilities()->pluck('external_facilities.id')->all();
            $certificate->update($data);$certificate->externalFacilities()->sync($externalIds);
            if($before!==$externalIds)AuditLog::record('recipient_certificate.parties_changed',$certificate,['external_facility_ids'=>$before],['external_facility_ids'=>$externalIds]);
        });

        return ($billingMonth?to_route('billing.workflow.index',['month'=>$billingMonth]+(request()->boolean('inspection')?['child_id'=>$child->id,'resume_stage'=>'submission']:[])):to_route('children.show',$child))
            ->with(['message' => '受給者証を更新しました。', 'status' => 'success']);
    }

    /** 削除 */
    public function destroy(Child $child, RecipientCertificate $certificate)
    {
        abort_if($child->facility_id !== $this->facilityId(), 403);
        abort_if($certificate->child_id !== $child->id, 404);

        DB::transaction(function()use($child,$certificate){
            \App\Models\Facility::whereKey($child->facility_id)->lockForUpdate()->firstOrFail();
            Child::whereKey($child->id)->lockForUpdate()->firstOrFail();
            $locked=RecipientCertificate::whereKey($certificate->id)->where('child_id',$child->id)->lockForUpdate()->firstOrFail();
            if($locked->billingDetails()->exists())throw ValidationException::withMessages([
                'certificate'=>'この受給者証は請求明細で使用しているため削除できません。過去の請求・帳票を再出力する根拠として保持します。',
            ]);
            $locked->delete();
        });

        return to_route('children.show', $child)
            ->with(['message' => '受給者証を削除しました。', 'status' => 'success']);
    }

    /** Keep historical dates and status; a future renewal never expires the current certificate. */
    private function assertNoOverlap(Child $child,array $data,?int $except=null):void
    {
        if(($data['status']??null)!=='active')return;
        $from=$data['valid_from']??'0001-01-01';$to=$data['valid_to']??'9999-12-31';
        foreach($child->recipientCertificates()->where('id','!=',$except??0)->get() as $other){
            if(!\App\Services\RecipientCertificateSelection::eligible($other))continue;
            $otherFrom=$other->valid_from?->format('Y-m-d')??'0001-01-01';$otherTo=$other->valid_to?->format('Y-m-d')??'9999-12-31';
            if($from<=$otherTo&&$to>=$otherFrom)throw ValidationException::withMessages(['valid_from'=>'既存の受給者証と有効期間が重複しています。既存の証は変更していません。開始日・終了日を確認してください。']);
        }
    }

    /** 決定サービスコードの選択肢（仕様書の一覧。サービス種別ごと） */
    private function decisionCodeOptions(): array
    {
        return collect(config('nhif.decision_service_codes'))
            ->map(fn ($d, $code) => ['code' => (string) $code, 'service_type' => $d[0], 'name' => $d[1]])->values()->all();
    }

    /** 自施設の他社事業所一覧（選択肢用） */
    private function externalFacilityOptions()
    {
        return ExternalFacility::where('facility_id', $this->facilityId())
            ->orderBy('name_kana')->orderBy('name')
            ->get(['id', 'name', 'facility_number', 'service_type']);
    }
    private function billingReturnMonth():?string {return request()->validate(['billing_month'=>['nullable','date_format:Y-m']])['billing_month']??null;}
}
