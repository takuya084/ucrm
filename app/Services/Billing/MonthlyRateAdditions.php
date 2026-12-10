<?php

namespace App\Services\Billing;

use App\Models\BillingDetail;
use App\Models\TreatmentImprovementSetting;
use Illuminate\Support\Collection;

final class MonthlyRateAdditions
{
    public function apply(BillingDetail $detail): void
    {
        $baseUnits = (int) $detail->billingDetailLines()->sum('total_units');
        $detail->billingDetailLines()->createMany($this->expected($detail, $this->settings($detail), $baseUnits));
    }

    public function matches(BillingDetail $detail): bool
    {
        $settings = $this->settings($detail);
        $lines = $detail->billingDetailLines()->with('serviceCodeMaster')->get();
        $configuredIds = $settings->pluck('service_code_master_id');
        $dailyIds = $detail->dailyServiceRecords()->pluck('service_code_master_id');
        [$actual, $base] = $lines->partition(fn ($line) => !empty($line->serviceCodeMaster?->conditions['rate_based'])
            || ($configuredIds->contains($line->service_code_master_id) && !$dailyIds->contains($line->service_code_master_id)));
        $expected = $this->expected($detail, $settings, (int) $base->sum('total_units'));
        $saved = $actual->map(fn ($line) => [
            'service_code_master_id' => (int) $line->service_code_master_id,
            'service_code' => $line->service_code,
            'count' => (int) $line->count,
            'units_per_count' => (int) $line->units_per_count,
            'total_units' => (int) $line->total_units,
        ]);
        $calculated = $expected->map(function (array $line) {
            unset($line['service_name']);
            return $line;
        });

        return $saved->sort()->values()->all() === $calculated->sort()->values()->all();
    }

    private function settings(BillingDetail $detail): Collection
    {
        return TreatmentImprovementSetting::where('facility_id', $detail->billingPeriod->facility_id)
            ->with('serviceCodeMaster')->get();
    }

    private function expected(BillingDetail $detail, Collection $settings, int $baseUnits): Collection
    {
        $month = $detail->billingPeriod->year_month;
        $firstDay = $month.'-01';
        $lines = collect();
        if ($baseUnits <= 0) {
            return $lines;
        }

        foreach ($settings as $setting) {
            $master = $setting->serviceCodeMaster;
            if ($setting->effective_from->toDateString() > $firstDay
                || ($setting->effective_to && $setting->effective_to->toDateString() < $firstDay)
                || !$master || $master->service_type !== $detail->service_type || ProfessionalSupportBilling::currentCode($master)
                || ($month >= '2026-04' && ProfessionalSupportBilling::legacyCode($master))) {
                continue;
            }

            $units = (int) round($baseUnits * (float) $setting->rate / 100);
            if ($units > 0) {
                $lines->push([
                    'service_code_master_id' => $master->id,
                    'service_code' => $master->service_code,
                    'count' => 1,
                    'units_per_count' => $units,
                    'total_units' => $units,
                    'service_name' => $master->service_name,
                ]);
            }
        }

        return $lines;
    }
}
