<?php
namespace App\Services\Billing;
use App\Models\BillingRuleVersion;
use Illuminate\Validation\ValidationException;
class BillingRules {
 public function forDate(int $facilityId,string $date): BillingRuleVersion {
  $rule=BillingRuleVersion::where(fn($q)=>$q->whereNull('facility_id')->orWhere('facility_id',$facilityId))
   ->where('effective_from','<=',$date)->orderByDesc('effective_from')->orderByDesc('facility_id')->first();
  if(!$rule||$rule->schema_version!==1)throw ValidationException::withMessages(['billing'=>'対象日に対応する算定ルールがありません。']);
  $this->validate($rule->rules);return $rule;
 }
 public function validate(array $rules): void {
  $keys=array_keys(config('billing_rules.defaults'));
  if(array_diff($keys,array_keys($rules))||array_diff(array_keys($rules),$keys))throw ValidationException::withMessages(['billing'=>'算定ルールの項目を確認してください。']);
  foreach($rules as $v)if(!is_int($v)||$v<1||$v>1440)throw ValidationException::withMessages(['billing'=>'算定ルールは1〜1440の整数で指定してください。']);
  if(!($rules['minimum_base_minutes']<=$rules['category_one_max']&&$rules['category_one_max']<$rules['category_two_max']&&$rules['category_two_max']<=$rules['school_max_minutes']&&$rules['school_max_minutes']<=$rules['holiday_max_minutes']&&$rules['extension_short_minimum']<$rules['extension_plan_minimum']&&$rules['extension_plan_minimum']<$rules['extension_long_minimum']))throw ValidationException::withMessages(['billing'=>'時間区分・基準時間の大小関係が不正です。']);
 }
}
