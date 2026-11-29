<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class BillingWorkflowEvent extends Model
{
 use \App\Models\Concerns\Auditable;
 protected $guarded=[];
 protected $casts=['payload'=>'array'];
 protected static function booted():void {
  static::updating(fn()=>throw new \LogicException('Workflow history is append-only.'));
  static::deleting(fn()=>throw new \LogicException('Workflow history is append-only.'));
 }
}
