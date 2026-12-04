<?php
namespace App\Services\Billing;

use App\Models\GuardianInvoice;

/** Display policy only. Does not change calculation, submission or payment rules. */
final class BillingBoardPresentation
{
    public const WAITING_STATES = ['unpaid', 'grant_wait', 'cap_wait', 'resubmission_wait', 'correction_wait'];

    public static function filter(array $row): string
    {
        if ($row['on_hold']) return 'held';
        if ($row['overpayment'] || $row['proxy_ready']) return 'attention';
        if (in_array($row['state'], ['complete', 'no_claim'], true)) return 'complete';
        return in_array($row['state'], self::WAITING_STATES, true) ? 'waiting' : 'attention';
    }

    public static function hasPayment(?GuardianInvoice $invoice): bool
    {
        return $invoice && ((int)$invoice->paid_amount > 0 || $invoice->paid_at
            || in_array($invoice->payment_status, ['partial', 'paid'], true));
    }

    public static function holdReason(bool $held, bool $finalized, ?GuardianInvoice $invoice): ?string
    {
        if ($held) return \App\Services\Billing\BillingGuide::text('php_f7a430e0d6');
        if ($finalized) return \App\Services\Billing\BillingGuide::text('php_cf650a04d3');
        if (self::hasPayment($invoice)) return \App\Services\Billing\BillingGuide::text('php_a068a95e07');
        return null;
    }
}
