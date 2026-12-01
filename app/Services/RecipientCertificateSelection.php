<?php
namespace App\Services;

use App\Models\RecipientCertificate;
use Illuminate\Support\Collection;
use Carbon\Carbon;
use App\Models\UsageRecord;

/** Date selection shared by attendance, billing, cap management and workflow. */
final class RecipientCertificateSelection
{
    public static function eligible(RecipientCertificate $certificate): bool
    {
        return $certificate->status === 'active'
            || ($certificate->status === 'expired' && $certificate->valid_to !== null);
    }

    public static function onDate(Collection $certificates, string $date): Collection
    {
        return $certificates->filter(fn ($c) => self::eligible($c)
            && (!$c->valid_from || $c->valid_from->format('Y-m-d') <= $date)
            && (!$c->valid_to || $c->valid_to->format('Y-m-d') >= $date));
    }

    public static function forMonth(Collection $certificates, string $month, ?int $billedCertificateId = null, ?string $serviceDate = null): ?RecipientCertificate
    {
        // The invoice engine's certificate is the historical source for this month.
        if ($billedCertificateId !== null) {
            return $certificates->firstWhere('id', $billedCertificateId);
        }
        if ($serviceDate !== null) {
            if(!str_starts_with($serviceDate,$month.'-'))return null;
            $onDate=self::onDate($certificates,$serviceDate);
            return $onDate->count()===1?$onDate->first():null;
        }
        $end = Carbon::createFromFormat('!Y-m', $month)->endOfMonth()->format('Y-m-d');
        $candidates = $certificates->filter(fn ($c) => self::eligible($c)
            && (!$c->valid_from || $c->valid_from->format('Y-m-d') <= $end)
            && (!$c->valid_to || $c->valid_to->format('Y-m-d') >= $month.'-01'));
        if($candidates->isEmpty())return null;
        // Pre-calculation preview follows the first covered service day, never a future max(date).
        $first=$candidates->map(fn($c)=>max($month.'-01',$c->valid_from?->format('Y-m-d')??$month.'-01'))->min();
        $onDate=self::onDate($candidates,$first);
        return $onDate->count()===1?$onDate->first():null;
    }
    public static function current(Collection $certificates, ?string $date = null): ?RecipientCertificate
    {
        $valid=self::onDate($certificates,$date??now('Asia/Tokyo')->toDateString());
        return $valid->count()===1?$valid->first():null;
    }

    /** One earliest actual service date per child, with a single facility-scoped read. */
    public static function serviceDatesForMonth(int $facilityId,string $month): Collection
    {
        return UsageRecord::where('facility_id',$facilityId)->where('date','like',$month.'%')
            ->where('billing_target',true)->whereIn('status',['attended','absent_notice'])->get(['child_id','date'])
            ->groupBy('child_id')->map(fn($rows)=>$rows->map(fn($row)=>$row->date->format('Y-m-d'))->min());
    }

    /** Suppress an old due date if an active renewal continues it or has already become valid today. */
    public static function expiring(Collection $certificates,string $today,int $days=30): Collection
    {
        $deadline=Carbon::parse($today)->addDays($days)->toDateString();
        $groups=$certificates->where('status','active')->groupBy('child_id');
        return $groups->map(function($rows)use($deadline,$today){
            return $rows->filter(function($old)use($rows,$deadline,$today){
                if(!$old->valid_to||$old->valid_to->format('Y-m-d')>$deadline)return false;
                $end=$old->valid_to->format('Y-m-d');$next=$old->valid_to->copy()->addDay()->format('Y-m-d');
                return !$rows->contains(fn($renewal)=>$renewal->id!==$old->id&&$renewal->valid_from
                    &&$renewal->valid_from->format('Y-m-d')>($old->valid_from?->format('Y-m-d')??'0001-01-01')
                    &&($renewal->valid_from->format('Y-m-d')<=$next
                        ||($end<$today&&$renewal->valid_from->format('Y-m-d')<=$today&&(!$renewal->valid_to||$renewal->valid_to->format('Y-m-d')>=$today)))
                    &&(!$renewal->valid_to||$renewal->valid_to->format('Y-m-d')>$end));
            })->sortByDesc(fn($c)=>$c->valid_to->format('Y-m-d'))->first();
        })->filter()->sortBy(fn($c)=>$c->valid_to->format('Y-m-d'))->values();
    }

}
