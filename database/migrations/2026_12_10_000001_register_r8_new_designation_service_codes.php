<?php

use App\Services\Billing\BillingMonthlyReduction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        foreach (BillingMonthlyReduction::newDesignationMasterRows() as $row) {
            $exists = DB::table('service_code_masters')->where([
                'service_code' => $row['service_code'], 'service_type' => $row['service_type'],
                'category' => 'subtraction', 'unit_type' => 'per_month', 'unit_count' => 0,
            ])->where('valid_from', '<=', $row['valid_from'])
                ->where(fn ($query) => $query->whereNull('valid_to')->orWhere('valid_to', '>=', $row['valid_to']))->exists();

            if (!$exists) {
                DB::table('service_code_masters')->insert($row + ['created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // Official master rows can be referenced by confirmed claims and must remain available.
    }
};
