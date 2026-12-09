<?php

namespace App\Services\Billing;

final class BillingMedicalCareBaseCode
{
    // MHLW service-code table, June 2026 revision (PDF sections 25 and 27).
    // Exact contiguous runs of the medical-care base codes, including their combined reductions.
    // The two-digit suffix is decimal. Prefix gaps and adjacent ordinary base codes are excluded.
    private const RANGES = [
        '61' => [
            ['CA00', 'CC15'], ['D001', 'D756'], ['DB89', 'DC99'], ['DE00', 'DG12'],
            ['E001', 'E756'], ['EB89', 'EC99'], ['EE00', 'EG12'], ['F001', 'F648'],
            ['HT76', 'HZ99'], ['J000', 'J887'], ['JD92', 'JH15'], ['JJ24', 'JM47'],
            ['JN56', 'JN99'], ['JP00', 'JP99'], ['JR00', 'KC23'], ['KK80', 'KN99'],
            ['KP00', 'KP99'], ['KR00', 'KR65'], ['KT28', 'KY13'], ['L060', 'LF71'],
            ['LL76', 'LN99'], ['LP00', 'LP99'], ['LS08', 'LV31'], ['LW40', 'MH99'],
            ['MJ00', 'MK07'], ['MT64', 'MY49'], ['N012', 'N497'], ['N744', 'ND91'],
            ['NG08', 'NH99'], ['NJ00', 'NN55'], ['NR72', 'NZ99'], ['P000', 'P143'],
            ['P468', 'PE39'], ['PJ00', 'PL15'], ['PL88', 'PN99'], ['PP00', 'PP03'],
            ['PP76', 'PP99'], ['PR00', 'PT99'], ['PV08', 'PY31'],
        ],
        '63' => [
            ['G301', 'G999'], ['H301', 'H573'], ['J683', 'J999'], ['K201', 'K855'],
            ['L365', 'L999'], ['M001', 'M999'], ['N001', 'N310'], ['P008', 'P655'],
        ],
    ];

    public static function matches(string $code, string $month, string $type): bool
    {
        $prefix = ['jidou' => '61', 'houday' => '63'][$type] ?? null;
        if (!BillingMonthlyReduction::covers($month) || !preg_match('/^(61|63)[A-Z0-9]{2}[0-9]{2}$/D', $code)
            || substr($code, 0, 2) !== $prefix) {
            return false;
        }

        $item = substr($code, 2);
        foreach (self::RANGES[$prefix] as [$first, $last]) {
            if (strcmp($item, $first) >= 0 && strcmp($item, $last) <= 0) {
                return true;
            }
        }

        return false;
    }
}
