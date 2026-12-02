<?php

namespace App\Services\Billing;

use App\Models\BillingDetail;
use App\Models\BillingPeriod;
use App\Models\GuardianInvoice;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 利用者向けPDF請求書生成
 */
class GuardianInvoicePdfService
{
    /**
     * 単一の請求書PDFを生成
     */
    public function generateInvoice(GuardianInvoice $invoice, ?string $directory = null): string
    {

        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertInvoice($invoice);
        $invoice->load([
            'billingDetail.billingDetailLines',
            'billingDetail.billingPeriod',
            'child',
            'guardian',
            'facility',
        ]);

        $pdf = RuntimePdf::loadView('billing.invoice-pdf', [
            'invoice'  => $invoice,
            'detail'   => $invoice->billingDetail,
            'child'    => $invoice->child,
            'guardian'  => $invoice->guardian,
            'facility' => $invoice->facility,
            'lines'    => $invoice->billingDetail->billingDetailLines,
        ]);

        $pdf->setPaper('A4', 'portrait');

        $filename = "invoice_{$invoice->facility_id}_{$invoice->year_month}_{$invoice->child_id}.pdf";
        $filePath = ($directory ?? 'invoices') . "/{$filename}";

        Storage::disk('local')->put($filePath, $pdf->output());

        if ($directory === null) $invoice->update(['pdf_path' => $filePath]);

        return $filePath;
    }

    /**
     * 月次一括PDF生成
     */
    public function generateBulkInvoices(BillingPeriod $period): array
    {

        app(\App\Services\Billing\BillingCompletenessGuard::class)->assertPeriod($period);
        $invoices = GuardianInvoice::where('facility_id', $period->facility_id)
            ->where('year_month', $period->year_month)
            ->get();

        $paths = [];
        foreach ($invoices as $invoice) {
            $paths[] = $this->generateInvoice($invoice);
        }

        return $paths;
    }

    /**
     * 請求明細からGuardianInvoiceレコードを生成
     */
    public function createInvoicesFromBillingPeriod(BillingPeriod $period): array
    {
        $period=BillingClaimScope::eligible($period);

        return DB::transaction(function () use ($period) {
            BillingPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
            app(\App\Services\Billing\BillingCompletenessGuard::class)->assertPeriod($period);
            $period->load('billingDetails.child.guardians');
            $invoices = [];

            foreach ($period->billingDetails as $detail) {
                $child = $detail->child;
                $guardian = $child->guardians()->wherePivot('is_primary', true)->first()
                    ?? $child->guardians()->first();
                if (!$guardian) continue;

                $invoice = GuardianInvoice::where('billing_detail_id', $detail->id)
                    ->where('child_id', $child->id)->lockForUpdate()->first();
                if ($invoice && (in_array($invoice->payment_status, ['paid', 'partial'], true)
                        || (int) $invoice->paid_amount > 0 || $invoice->paid_at)
                    && (int) $invoice->copayment_amount !== (int) $detail->copayment_cap_applied) {
                    throw ValidationException::withMessages(['billing' => $period->year_month
                        . '：入金記録のある請求書の負担額が変更されています。入金・訂正内容を確認してください。']);
                }
                if (!$invoice) {
                    $invoice = new GuardianInvoice([
                        'billing_detail_id' => $detail->id, 'child_id' => $child->id,
                        'other_charges' => 0, 'payment_status' => 'unpaid',
                        'due_date' => now()->addMonth()->startOfMonth()->addDays(14),
                    ]);
                }
                $invoice->fill([
                    'guardian_id' => $guardian->id, 'facility_id' => $period->facility_id,
                    'year_month' => $period->year_month,
                    'copayment_amount' => $detail->copayment_cap_applied,
                    'total_amount' => (int) $detail->copayment_cap_applied + (int) $invoice->other_charges,
                ])->save();
                $invoices[] = $invoice;
            }
            return $invoices;
        });
    }
}
