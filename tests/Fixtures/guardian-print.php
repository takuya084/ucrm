<?php
/** Synthetic fixture shared by PHP and isolated browser tests; never invoked by updates. */
function guardianPrintFixture(\App\Models\Facility $facility, int $count = 2): array
{
    $facility->update(['service_type' => 'houday', 'designated_date' => '2020-04-01']);
    $master = \App\Models\ServiceCodeMaster::create(['revision_date'=>'2026-01-01','service_type'=>'houday',
        'service_code'=>'999902','service_name'=>'架空の印刷確認用基本報酬','unit_count'=>100,'category'=>'base','valid_from'=>'2026-01-01']);
    $children=[];
    foreach (range(1,$count) as $index) {
        $child=\App\Models\Child::create(['facility_id'=>$facility->id,'name'=>sprintf('架空配布児童 %02d',$index),
            'name_kana'=>sprintf('アカクウ %02d',$index),'contract_status'=>'active']);
        $guardian=\App\Models\Guardian::create(['name'=>'架空配布保護者 '.$index]);
        $child->guardians()->attach($guardian->id,['is_primary'=>true]);
        $child->recipientCertificates()->create(['service_type'=>'houday','status'=>'active','valid_from'=>'2026-01-01',
            'valid_to'=>'2027-12-31','certificate_number'=>sprintf('%010d',$index),'copayment_rate'=>10,'copayment_cap_monthly'=>4600]);
        require_once __DIR__.'/nhif-claim-basis.php';nhifClaimBasisFixture($child,'2026-01-01');
        $child->supportPlans()->create(['plan_date'=>'2026-01-01','valid_from'=>'2026-01-01','planned_duration_minutes'=>120]);
        \App\Models\UsageRecord::create(['facility_id'=>$facility->id,'child_id'=>$child->id,'date'=>'2026-07-01','status'=>'attended',
            'is_school_day'=>true,'billing_target'=>true,'check_in_time'=>'15:05','check_out_time'=>'17:05',
            'pickup_done'=>true,'dropoff_done'=>true]);
        \Illuminate\Support\Facades\DB::table('child_school_days')->insert(['facility_id'=>$facility->id,'child_id'=>$child->id,
            'date'=>'2026-07-01','is_school_day'=>true,'created_at'=>now(),'updated_at'=>now()]);
        $children[]=$child;
    }
    $period=app(\App\Services\Billing\BillingCalculationService::class)->calculateMonthlyBilling($facility->id,'2026-07');
    $invoices=app(\App\Services\Billing\GuardianInvoicePdfService::class)->createInvoicesFromBillingPeriod($period);
    $period->update(['status'=>'confirmed']);
    $invoices[0]->update(['payment_status'=>'partial','paid_at'=>'2026-07-10','paid_amount'=>40,'payment_method'=>'cash']);
    return compact('period','children','invoices');
}
