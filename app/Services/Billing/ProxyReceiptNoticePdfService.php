<?php

namespace App\Services\Billing;

use App\Models\BillingDetail;
use App\Models\BillingPeriod;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * 法定代理受領額通知書PDFを生成
 * （児童福祉法第21条の5の7第11項: 代理受領した給付費の額を保護者に通知する義務）
 */
class ProxyReceiptNoticePdfService
{
    /**
     * 単一児童分の通知書PDFを生成
     */
    public function generate(BillingDetail $detail, ?string $directory = null): string
    {

        app(BillingWorkflow::class)->assertUpstream($detail->billingPeriod->facility_id,$detail->billingPeriod->year_month,$detail->child_id);
        if (!app(BillingWorkflow::class)->canNotifyGrant($detail->billingPeriod->facility_id,$detail->billingPeriod->year_month,$detail->child_id)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['billing'=>'国保連からの実際の入金を確認してから代理受領通知書を発行してください。']);
        }
        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertDetail($detail);
        $detail->load([
            'child.guardians',
            'billingPeriod.facility',
            'recipientCertificate',
        ]);

        $yearMonth = $detail->billingPeriod->year_month;
        [$y, $m]   = explode('-', $yearMonth);

        // 主連絡先の保護者（未設定なら先頭）
        $guardian = $detail->child->guardians->firstWhere('pivot.is_primary', true)
            ?? $detail->child->guardians->first();

        $pdf = RuntimePdf::loadView('billing.proxy-receipt-notice-pdf', [
            'detail'         => $detail,
            'child'          => $detail->child,
            'guardian'       => $guardian,
            'facility'       => $detail->billingPeriod->facility,
            'certificate'    => $detail->recipientCertificate,
            'yearMonthLabel' => sprintf('%d年%d月', (int) $y, (int) $m),
        ])->setPaper('A4', 'portrait');

        $ym       = str_replace('-', '', $yearMonth);
        $filename = "proxy_receipt_{$detail->billing_period_id}_{$detail->child_id}_{$ym}.pdf";
        $path     = ($directory ?? 'proxy-receipts') . "/{$filename}";
        Storage::disk('local')->put($path, $pdf->output());

        return $path;
    }

    /**
     * 請求期間全員分をZIPにまとめる
     */
    public function generateBundle(BillingPeriod $period): string
    {

        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertPeriod($period);
        $period->load('billingDetails.child');

        $zipPath = "proxy-receipts/proxy_receipts_{$period->facility_id}_" . str_replace('-', '', $period->year_month) . '.zip';
        $zipAbs  = Storage::disk('local')->path($zipPath);
        if (!is_dir(dirname($zipAbs))) {
            mkdir(dirname($zipAbs), 0775, true);
        }

        $zip = new ZipArchive();
        $zip->open($zipAbs, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($period->billingDetails as $detail) {
            $pdfPath   = $this->generate($detail);
            $absPath   = Storage::disk('local')->path($pdfPath);
            $childName = preg_replace('/[\/\\\\:*?"<>|]/u', '_', $detail->child->name ?? "child_{$detail->child_id}");
            $zip->addFile($absPath, "{$childName}.pdf");
        }

        $zip->close();

        return $zipPath;
    }
}
