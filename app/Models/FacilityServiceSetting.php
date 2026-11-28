<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FacilityServiceSetting extends Model
{
    use HasFactory, \App\Models\Concerns\Auditable;

    protected $fillable = [
        'calculation_rule',
        'facility_id',
        'service_code_master_id',
        'is_enabled',
        'effective_from',
        'effective_to',
    ];

    protected $casts = [
        'calculation_rule' => 'array',
        'is_enabled'     => 'boolean',
        'effective_from' => 'date',
        'effective_to'   => 'date',
    ];

    protected static function booted(): void {
        static::saved(function($setting){
            if(!$setting->wasRecentlyCreated&&!array_intersect(array_keys($setting->getChanges()),['is_enabled','effective_from','effective_to','calculation_rule']))return;
            \Illuminate\Support\Facades\DB::table('facility_service_setting_versions')->insert([
                'facility_service_setting_id'=>$setting->id,'effective_from'=>$setting->effective_from->format('Y-m-d'),
                'effective_to'=>$setting->effective_to?->format('Y-m-d'),'is_enabled'=>$setting->is_enabled,
                'calculation_rule'=>$setting->calculation_rule?json_encode($setting->calculation_rule,JSON_THROW_ON_ERROR):null,'created_at'=>now(),
            ]);
        });
    }

    public static function enabledForDate(int $facility,string $date): \Illuminate\Support\Collection {
        $date=strlen($date)===7?$date.'-01':$date;
        return static::where('facility_id',$facility)->get()->filter(function($setting)use($date){
            $v=\Illuminate\Support\Facades\DB::table('facility_service_setting_versions')->where('facility_service_setting_id',$setting->id)
                ->where('effective_from','<=',$date)->orderByDesc('effective_from')->orderByDesc('id')->first();
            if(!$v)return false;
            $setting->setAttribute('calculation_rule',$v->calculation_rule?json_decode($v->calculation_rule,true,512,JSON_THROW_ON_ERROR):null);
            return (bool)$v->is_enabled&&(!$v->effective_to||$v->effective_to>=$date);
        });
    }

    public function facility(): BelongsTo
    {
        return $this->belongsTo(Facility::class);
    }

    public function serviceCodeMaster(): BelongsTo
    {
        return $this->belongsTo(ServiceCodeMaster::class);
    }

    /**
     * 指定年月に有効な設定のみ
     */
    public function scopeActiveAt($query, string $yearMonth)
    {
        $date = strlen($yearMonth) === 7 ? $yearMonth . '-01' : $yearMonth;
        return $query->where('is_enabled', true)
            ->where('effective_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('effective_to')->orWhere('effective_to', '>=', $date);
            });
    }
}
