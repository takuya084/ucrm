<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class BillingRuleVersion extends Model {
 use \App\Models\Concerns\Auditable;
 protected $fillable=['facility_id','effective_from','schema_version','rules','created_by'];
 protected $casts=['effective_from'=>'date:Y-m-d','rules'=>'array','schema_version'=>'integer'];
 protected static function booted(): void {
  static::updating(fn()=>throw new \LogicException('算定ルールは上書きできません。新しい適用開始日で追加してください。'));
  static::deleting(fn()=>throw new \LogicException('適用済みの算定ルールは削除できません。'));
 }
}
