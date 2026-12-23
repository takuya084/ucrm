<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Child;
use App\Models\CopaymentCapDetail;
use App\Models\CopaymentCapManagement;
use App\Models\ExternalFacility;
use App\Services\Billing\BeneficiaryPaymentListPdfService;
use App\Services\Billing\BillingGuide;
use App\Services\Billing\CopaymentCapPdfService;
use App\Services\Billing\CopaymentCapService;
use App\Services\Billing\NhifCsvExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class CopaymentCapController extends Controller
{
    public function __construct(
        private CopaymentCapService $capService,
        private NhifCsvExportService $csvExportService,
        private CopaymentCapPdfService $pdfService,
        private BeneficiaryPaymentListPdfService $paymentListPdfService,
    ) {}

    /**
     * 上限管理一覧
     */
    public function index(Request $request)
    {
        $facilityId = $this->facilityId();
        $yearMonth  = \App\Services\Billing\BillingMonth::resolve($request, true);

        $serviceDates=\App\Services\RecipientCertificateSelection::serviceDatesForMonth($facilityId,$yearMonth);
        $bills=\App\Models\BillingDetail::whereHas('billingPeriod',fn($q)=>$q->where('facility_id',$facilityId)->where('year_month',$yearMonth))->get()->keyBy('child_id');
        $children=Child::where('facility_id',$facilityId)->with('recipientCertificates')->orderBy('name_kana')->orderBy('name')->get()
            ->filter(fn($child)=>\App\Services\RecipientCertificateSelection::forMonth($child->recipientCertificates,$yearMonth,$bills->get($child->id)?->recipient_certificate_id,$serviceDates->get($child->id))?->is_cap_management_target)->values();

        $managementsByChild = CopaymentCapManagement::where('managing_facility_id', $facilityId)
            ->where('year_month', $yearMonth)
            ->with('details')
            ->get()
            ->keyBy('child_id');

        $rows = $children->map(function ($child) use ($managementsByChild,$yearMonth,$bills,$serviceDates) {
            $m = $managementsByChild->get($child->id);
            $cert = \App\Services\RecipientCertificateSelection::forMonth($child->recipientCertificates,$yearMonth,$bills->get($child->id)?->recipient_certificate_id,$serviceDates->get($child->id));
            return [
                'child_id'         => $child->id,
                'child_name'       => $child->name,
                'child_name_kana'  => $child->name_kana,
                'contract_status'  => $m?->contract_status ?? 'contracted',
                'form_type'        => $m?->form_type ?? 'paper',
                'status'           => $m?->status ?? 'draft',
                'actual_confirmed_at' => $m?->actual_confirmed_at,
                'sent_at'          => $m?->sent_at,
                'received_at'      => $m?->received_at,
                'confirmed_at'     => $m?->confirmed_at,
                'result_amount'    => $m?->status === 'draft' ? null : $m?->adjusted_copayment,
                'management_result' => $m?->status === 'draft' ? null : $m?->management_result,
                'remarks'          => $m?->remarks,
                'management_id'    => $m?->id,
                'related_count'    => $m ? $m->details->count() : 0,
                'cap_amount'       => $cert?->copayment_cap_monthly,
            ];
        });

        return Inertia::render('Billing/CapManagement/Index', [
            'rows'      => $rows,
            'yearMonth' => $yearMonth,
            'csvGuide'  => [
                'creationType' => BillingGuide::text('cap_csv_creation_type'),
                'resubmissionCheck' => BillingGuide::text('cap_csv_resubmission_check'),
            ],
            'labels'    => [
                'status'          => CopaymentCapManagement::STATUS_LABELS,
                'formType'        => CopaymentCapManagement::FORM_TYPE_LABELS,
                'contractStatus'  => CopaymentCapManagement::CONTRACT_STATUS_LABELS,
                'result'          => CopaymentCapManagement::RESULT_LABELS,
            ],
        ]);
    }

    /**
     * 上限管理詳細
     */
    public function show(CopaymentCapManagement $copaymentCapManagement)
    {
        abort_if($copaymentCapManagement->managing_facility_id !== $this->facilityId(), 403);

        $copaymentCapManagement->load(['child', 'details.billableFacility']);

        $revision = app(\App\Services\Billing\Nhif\CapResultRevision::class);
        $plan = collect($this->csvExportService->capResultPlanSafe($copaymentCapManagement))->first();

        return Inertia::render('Billing/CapManagement/Show', [
            'management' => $copaymentCapManagement,
            // 国保連とのやりとり（作成・送付・受付・審査）と、次に結果票を作るときの作成区分
            'nhif' => [
                'events' => $revision->events($copaymentCapManagement)->map(fn ($e) => [
                    'id' => $e->id, 'kind' => $e->kind, 'date' => $e->occurred_on->toDateString(), 'reason' => $e->reason,
                    'category' => $e->payload['category'] ?? null, 'export_id' => $e->billing_export_id, 'recorded_at' => $e->created_at?->toDateTimeString(),
                ])->values(),
                'next' => $plan ? ['category' => $plan['category'], 'state' => $plan['state'], 'issue' => $plan['issue'] ? \App\Services\Billing\IssueCatalog::describe($plan['issue'], ['month' => $copaymentCapManagement->year_month], ['child_id' => $copaymentCapManagement->child_id, 'month' => $copaymentCapManagement->year_month]) : null] : null,
                'kinds' => \App\Models\NhifCapResultEvent::MANUAL_KINDS,
            ],
            'billingGuide' => BillingGuide::all(),
            'unrecordedDetailIds' => $copaymentCapManagement->details->filter(
                fn (CopaymentCapDetail $detail) => !$detail->hasRecordedAmounts()
                    && ($copaymentCapManagement->status !== 'confirmed' || $detail->amounts_recorded === false)
            )->values()->modelKeys(),
            'labels'     => [
                'status'         => CopaymentCapManagement::STATUS_LABELS,
                'formType'       => CopaymentCapManagement::FORM_TYPE_LABELS,
                'contractStatus' => CopaymentCapManagement::CONTRACT_STATUS_LABELS,
                'result'         => CopaymentCapManagement::RESULT_LABELS,
            ],
        ]);
    }

    /**
     * 他社事業所の利用者負担額を更新し、按分再計算
     */
    public function updateExternalDetail(
        Request $request,
        CopaymentCapManagement $copaymentCapManagement,
        CopaymentCapDetail $copaymentCapDetail,
    ) {
        $detail = $copaymentCapDetail;
        abort_if($copaymentCapManagement->managing_facility_id !== $this->facilityId(), 403);
        abort_if($detail->copayment_cap_management_id !== $copaymentCapManagement->id, 404);
        abort_unless($detail->billable_facility_type === ExternalFacility::class, 422, '他社事業所の明細ではありません。');

        $data = $request->validate([
            'total_amount'     => ['required', 'integer', 'min:0'],
            'copayment_amount' => ['required', 'integer', 'min:0', 'lte:total_amount'],
        ]);

        DB::transaction(function () use ($copaymentCapManagement, $detail, $data) {
            $management=$this->capService->lockMutable($copaymentCapManagement);
            $detail=$management->details()->whereKey($detail->id)->lockForUpdate()->firstOrFail();
            $detail->update([
                'total_amount'     => $data['total_amount'],
                'copayment_amount' => $data['copayment_amount'],
                'adjusted_amount'  => $data['copayment_amount'],
                'amounts_recorded' => true,
            ]);

            $this->capService->recomputeAllocation($management->fresh('details'));
        });

        return back()->with(['message' => '他社事業所の金額を更新しました。', 'status' => 'success']);
    }

    /**
     * 上限管理を計算
     */
    public function calculate(Request $request)
    {
        $request->validate([
            'year_month' => 'required|date_format:Y-m',
        ]);

        $facilityId = $this->facilityId();
        $results = $this->capService->calculateMonthlyCapManagement($facilityId, $request->year_month);

        session()->flash('message', count($results) . '件の上限管理を計算しました。');
        session()->flash('status', 'success');

        return to_route('billing.cap-management.index', ['month' => $request->year_month]);
    }

    /**
     * 上限管理結果票CSV出力
     */
    public function export(Request $request)
    {
        $request->validate([
            'year_month' => 'required|date_format:Y-m',
        ]);

        $facilityId = $this->facilityId();
        $childIds = $this->capService->resultOutputChildIds($facilityId, $request->year_month);
        $path = $this->csvExportService->generateCapManagementCsv($facilityId, $request->year_month, $childIds);
        if ($path === null) {
            \App\Services\Billing\IssueCatalog::raise('nhif_cap_result_not_needed', ['month' => $request->year_month]);
        }
        $revision = app(\App\Services\Billing\Nhif\CapResultRevision::class);
        foreach ($this->csvExportService->capGenerated as $item) {
            $revision->recordGenerated($item['management'], $item['category'], $item['content'], $item['sha256'], null, auth()->id());
        }

        return Storage::disk('local')->download($path);
    }

    /**
     * 利用者負担上限額管理結果票PDF（1名）
     */
    public function pdf(CopaymentCapManagement $copaymentCapManagement)
    {
        abort_if($copaymentCapManagement->managing_facility_id !== $this->facilityId(), 403);

        $path = $this->pdfService->generate($copaymentCapManagement);

        return Storage::disk('local')->download($path);
    }

    /**
     * 利用者負担上限額管理結果票PDF（対象月一括ZIP）
     */
    public function pdfBundle(Request $request)
    {
        $request->validate([
            'year_month' => 'required|date_format:Y-m',
        ]);

        $facilityId = $this->facilityId();
        $path = $this->pdfService->generateBundle($facilityId, $request->year_month);

        return Storage::disk('local')->download($path);
    }

    /**
     * 利用者負担額一覧表PDF
     */
    public function paymentListPdf(Request $request)
    {
        $request->validate([
            'year_month' => 'required|date_format:Y-m',
            'child_id'=>['nullable','integer',\Illuminate\Validation\Rule::exists('children','id')->where('facility_id',$this->facilityId())],
        ]);

        $facilityId = $this->facilityId();
        $path = $this->paymentListPdfService->generate($facilityId, $request->year_month,$request->filled('child_id')?(int)$request->child_id:null);

        return Storage::disk('local')->download($path);
    }

    /**
     * ワークフロー状態の遷移
     */
    public function transition(Request $request, CopaymentCapManagement $copaymentCapManagement)
    {
        abort_if($copaymentCapManagement->managing_facility_id !== $this->facilityId(), 403);

        $data = $request->validate([
            'action' => ['required', 'in:send,receive,confirm,revert,confirm_actual'],
        ]);

        DB::transaction(function()use($copaymentCapManagement,$data){
            $m=$this->capService->lockMutable($copaymentCapManagement,$data['action']==='revert');
            if (in_array($data['action'], ['send', 'confirm'], true)) {
                $this->capService->assertReadyForConfirmation($m);
                $this->capService->recomputeAllocation($m);
                $m->refresh();
            }
            $now=now();
            $updates=match($data['action']){
                'send'=>['status'=>'sent','sent_at'=>$now],
                'receive'=>['status'=>'received','received_at'=>$now],
                'confirm'=>['status'=>'confirmed','confirmed_at'=>$now],
                'confirm_actual'=>['actual_confirmed_at'=>$now],
                'revert'=>$this->revertStatus($m),
            };
            if($updates)$m->update($updates);
        });

        return back()->with(['message' => '状態を更新しました。', 'status' => 'success']);
    }

    /**
     * 上限額管理結果票の国保連とのやりとりを記録する（追記のみ。誤りは新しい出来事として追記）
     */
    public function recordNhifEvent(Request $request, CopaymentCapManagement $copaymentCapManagement)
    {
        abort_if($copaymentCapManagement->managing_facility_id !== $this->facilityId(), 403);

        $data = $request->validate([
            'kind' => ['required', \Illuminate\Validation\Rule::in(\App\Models\NhifCapResultEvent::MANUAL_KINDS)],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'reason' => [\Illuminate\Validation\Rule::requiredIf(in_array($request->input('kind'), ['revision_requested', 'cancel_requested', 'returned'], true)), 'nullable', 'string', 'max:500'],
        ], [], ['kind' => BillingGuide::text('cap_nhif_kind'), 'date' => BillingGuide::text('cap_nhif_date'), 'reason' => BillingGuide::text('cap_nhif_reason')]);

        DB::transaction(function () use ($copaymentCapManagement, $data) {
            $locked = CopaymentCapManagement::whereKey($copaymentCapManagement->id)->lockForUpdate()->sole();
            app(\App\Services\Billing\Nhif\CapResultRevision::class)->record($locked, $data['kind'], $data['date'], $data['reason'] ?? null, auth()->id());
        });

        return back()->with(['message' => BillingGuide::text('cap_nhif_recorded'), 'status' => 'success']);
    }

    private function revertStatus(CopaymentCapManagement $m): array
    {
        return match ($m->status) {
            'confirmed' => ['status' => 'received', 'confirmed_at' => null],
            'received'  => ['status' => 'sent',     'received_at' => null],
            'sent'      => ['status' => 'created',  'sent_at' => null],
            default     => [],
        };
    }

    /**
     * 備考・様式・契約状況の更新
     */
    public function updateAttributes(Request $request, CopaymentCapManagement $copaymentCapManagement)
    {
        abort_if($copaymentCapManagement->managing_facility_id !== $this->facilityId(), 403);

        $data = $request->validate([
            'form_type'       => ['nullable', 'in:paper,electronic'],
            'contract_status' => ['nullable', 'in:contracted,pending,terminated'],
            'remarks'         => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function()use($copaymentCapManagement,$data){
            $management=$this->capService->lockMutable($copaymentCapManagement);
            $management->update(array_filter($data,fn($v)=>$v!==null));
        });

        return back()->with(['message' => '属性を更新しました。', 'status' => 'success']);
    }
}
