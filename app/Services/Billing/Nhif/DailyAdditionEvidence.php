<?php

namespace App\Services\Billing\Nhif;

use App\Models\{ServiceCodeMaster, SupportRecord, UsageRecord};
use Illuminate\Support\Facades\{Crypt, DB};

/** Read-only until the staff review process is approved. Never infer eligibility from an attendance flag. */
final class DailyAdditionEvidence
{
    public static function verified(ServiceCodeMaster $code, UsageRecord $usage): bool
    {
        if ($code->service_type !== 'houday' || $code->service_code !== '635705'
            || $usage->status !== 'attended' || !$usage->billing_target
            || $usage->date->format('Y-m') < '2026-06' || $usage->date->format('Y-m') > '2027-03') return false;
        $record = SupportRecord::where('usage_record_id',$usage->id)->where('child_id',$usage->child_id)
            ->whereDate('date',$usage->date)->whereHas('staff',fn ($q)=>$q->where('facility_id',$usage->facility_id))->first();
        if (!$record) return false;
        $review = DB::table('nhif_daily_reviews')->where('support_record_id',$record->id)
            ->where('service_code_master_id',$code->id)->first();
        if (!$review || !\App\Models\Staff::where('facility_id',$usage->facility_id)->where('user_id',$review->reviewer_id)
            ->where('is_active',true)->where('role','admin')->exists()) return false;
        $proof = json_decode(Crypt::decryptString($review->evidence),true,flags:JSON_THROW_ON_ERROR);
        return ($proof['basis']??null) === self::basis($record,$usage,$code)
            && ($proof['eligibility_checked']??false) === true && ($proof['specialist_checked']??false) === true
            && ($proof['communication_support_full_session']??false) === true && filled($proof['reference']??null);
    }

    public static function basis(SupportRecord $record, UsageRecord $usage, ServiceCodeMaster $code): string
    {
        return hash('sha256', json_encode([$record->getRawOriginal(),$usage->getRawOriginal(),
            $code->id,$code->service_code,$code->unit_count],JSON_THROW_ON_ERROR));
    }
}
