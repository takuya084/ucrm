<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BillingExport;
use App\Models\BillingPeriod;
use App\Services\Billing\Nhif\OfficialForms;
use App\Services\Billing\RuntimePdf;
use Illuminate\Http\Request;

/**
 * 国の様式による帳票（請求書・明細書・実績記録票・上限額管理結果票）の表示・印刷・PDF。
 * 確定済み（提出用データを作成済み）は提出用ファイルから、未確定は下書きとして表示する。
 */
class NhifOfficialFormController extends Controller
{
    public function __construct(private OfficialForms $forms) {}

    public function show(Request $request, BillingPeriod $billingPeriod)
    {
        [$forms, $subject] = $this->resolve($request, $billingPeriod);
        AuditLog::record('viewed', $subject);

        return response()->view($forms['status'] === 'blocked' ? 'billing.nhif-official-forms-blocked' : 'billing.nhif-official-forms', [
            'forms' => $forms,
            'pdf' => false,
            'pdfUrl' => route('billing.official-forms.pdf', array_filter(['billingPeriod' => $billingPeriod->id, 'export' => $forms['export']['id'] ?? null,'inspection'=>$forms['status']==='draft'?1:null])),
        ]);
    }

    public function pdf(Request $request, BillingPeriod $billingPeriod)
    {
        [$forms, $subject] = $this->resolve($request, $billingPeriod);
        abort_if($forms['status'] === 'blocked', 422, $forms['issue']['what'] ?? '');
        AuditLog::record('exported', $subject);

        $suffix = $forms['status'] === 'confirmed' ? 'export'.$forms['export']['id'] : (empty($forms['issues'])?'draft':'partial-draft');
        return RuntimePdf::loadView('billing.nhif-official-forms', ['forms' => $forms, 'pdf' => true, 'pdfUrl' => null])
            ->setPaper('a4', 'portrait')
            ->download("nhif-forms-{$billingPeriod->year_month}-{$suffix}.pdf");
    }

    /** 提出用データを指定すればそのファイルから、なければ最新の提出用データ、まだなければ下書き */
    private function resolve(Request $request, BillingPeriod $period): array
    {
        abort_if($period->facility_id !== $this->facilityId(), 403);
        if ($request->boolean('inspection') && !$request->filled('export') && !$period->isLocked()) {
            return [$this->forms->draft($period),$period];
        }
        $exports = BillingExport::where('facility_id', $this->facilityId())->where('billing_period_id', $period->id)->where('kind', 'bundle');
        $export = $request->filled('export')
            ? (clone $exports)->findOrFail((int) $request->query('export'))
            : (clone $exports)->latest('id')->first();

        return $export ? [$this->forms->fromExport($export), $export] : [$this->forms->draft($period), $period];
    }
}
