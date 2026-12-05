<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
/** Corrections are new evidence; the original invoice and cash records are never overwritten. */
final class GuardianInvoiceCorrectionEvent extends Model {
 use \App\Models\Concerns\Auditable;
 public const UPDATED_AT=null;
 protected $guarded=[];
 protected $casts=['payload'=>'encrypted:array','created_at'=>'datetime'];
 protected static function booted():void {
  static::updating(fn()=>throw new \LogicException('Invoice correction history is append-only.'));
  static::deleting(fn()=>throw new \LogicException('Invoice correction history is append-only.'));
 }
}
