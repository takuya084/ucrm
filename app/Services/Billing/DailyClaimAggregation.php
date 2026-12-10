<?php

namespace App\Services\Billing;

use Illuminate\Support\Collection;

final class DailyClaimAggregation
{
    public static function matches(Collection $daily, Collection $aggregate): bool
    {
        $summaries = $daily->groupBy('service_code_master_id');
        $linesByMaster = $aggregate->groupBy('service_code_master_id');

        return $aggregate->count() === $summaries->count() && !$summaries->contains(function ($records, $masterId) use ($linesByMaster) {
            $lines = $linesByMaster->get($masterId, collect());
            $line = $lines->first();
            $code = $records->first()->serviceCodeMaster;

            return $lines->count() !== 1 || !$code || $line->service_code !== $code->service_code
                || $records->contains(fn ($record) => $record->service_code !== $line->service_code)
                || (int) $line->units_per_count !== (int) $code->unit_count
                || (int) $line->count !== $records->count()
                || (int) $line->total_units !== (int) $records->sum('units');
        });
    }
}
