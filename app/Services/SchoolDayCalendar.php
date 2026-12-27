<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class SchoolDayCalendar
{
    public static function value(int $facilityId,int $childId,string $date): ?bool
    {
        $value=DB::table('child_school_days')->where('facility_id',$facilityId)->where('child_id',$childId)->where('date',$date)->value('is_school_day');
        return $value===null?null:(bool)$value;
    }

    public static function metadata(int $facilityId,int $childId,string $date): array
    {
        $type=ChildServiceType::forDate($facilityId,$childId,$date);$value=self::value($facilityId,$childId,$date);
        return self::describe($type, $value);
    }

    public static function forRecords(int $facilityId, $records): array
    {
        if ($records->isEmpty()) return [];
        $ids = $records->pluck('child_id')->unique();
        $certificates = \App\Models\RecipientCertificate::whereIn('child_id', $ids)
            ->whereHas('child', fn ($q) => $q->where('facility_id', $facilityId))
            ->get()->groupBy('child_id');
        $days = DB::table('child_school_days')->where('facility_id', $facilityId)
            ->whereIn('child_id', $ids)->whereBetween('date', [
                $records->min('date')->format('Y-m-d'), $records->max('date')->format('Y-m-d'),
            ])->get(['child_id', 'date', 'is_school_day'])->groupBy('child_id')
            ->map(fn ($days) => $days->pluck('is_school_day', 'date'));
        $result = [];
        foreach ($records as $record) {
            $id = $record->child_id;
            $date = $record->date->format('Y-m-d');
            $type = ChildServiceType::fromCertificates($certificates->get($id, collect()), $date);
            $value = $days->get($id)?->get($date);
            $result[$record->id] = self::describe($type, $value === null ? null : (bool) $value);
        }
        return $result;
    }

    private static function describe(array $type, ?bool $value): array
    {
        return ['service_type'=>$type['type'],'service_label'=>$type['label'],'service_reason'=>$type['reason'],
            'school_day_confirmed'=>$value!==null,'school_day_label'=>$type['type']==='jidou'?'対象外':($value===null?'未設定':($value?'学校日':'休業日'))];
    }
}
