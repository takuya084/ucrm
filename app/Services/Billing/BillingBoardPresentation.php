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
        if ($held) return 'すでに月遅れとして保留しています。';
        if ($finalized) return '確定済みのため、訂正手続を確認してください。';
        if (self::hasPayment($invoice)) return '入金記録があります。請求書・入金記録を確認してください。';
        return null;
    }
}
