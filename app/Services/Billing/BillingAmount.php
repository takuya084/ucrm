<?php

namespace App\Services\Billing;

final class BillingAmount
{
    public static function fromUnits(int $units, string $unitPrice): int
    {
        $hundredthsOfYen = (int) round((float) $unitPrice * 100);
        $remainder = ($units % 100) * $hundredthsOfYen;

        // Split the multiplication to keep the result in range and round down in integer arithmetic.
        return intdiv($units, 100) * $hundredthsOfYen
            + intdiv($remainder, 100) - (int) ($remainder % 100 < 0);
    }
}
