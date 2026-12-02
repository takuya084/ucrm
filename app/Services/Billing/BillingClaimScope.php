<?php
namespace App\Services\Billing;
use App\Models\{BillingChildCase,BillingPeriod};
use Illuminate\Support\Facades\Schema;
/** A scoped model is passed through every generator, so totals and all three CSVs use the same children. */
final class BillingClaimScope {
 public static function cases(int $facility,string $month){return Schema::hasTable('billing_child_cases')?BillingChildCase::where('facility_id',$facility)->where('year_month',$month)->get()->keyBy('child_id'):collect();}
 public static function eligible(BillingPeriod $period):BillingPeriod {
  if($period->claimChildIds!==null)return $period;
  $held=self::cases($period->facility_id,$period->year_month)->where('on_hold',true)->keys();
  return self::select($period,$period->billingDetails()->whereNotIn('child_id',$held)->pluck('child_id')->map(fn($id)=>(int)$id)->all());
 }
 public static function select(BillingPeriod $period,array $ids):BillingPeriod {$copy=clone $period;$copy->claimChildIds=array_values(array_unique(array_map('intval',$ids)));$copy->unsetRelation('billingDetails');return $copy;}
 public static function locked(int $facility,string $month,int $child):bool {
  $period=BillingPeriod::where('facility_id',$facility)->where('year_month',$month)->first();
  if(!$period?->isLocked())return false;
  $case=self::cases($facility,$month)->get($child);
  // Only a recorded, unfinalized child may be added later. Legacy finalized periods remain protected.
  return !$case||$case->finalized_at!==null;
 }
}
