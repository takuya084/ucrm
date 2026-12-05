<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
/** External facts and evidence only. The visible progress is derived, never manually selected. */
class BillingChildCase extends Model {
 use \App\Models\Concerns\Auditable;
 protected $guarded=[];
 protected $casts=['on_hold'=>'boolean','calculation_checks'=>'encrypted:array','last_error'=>'encrypted','hold_reason'=>'encrypted','closed_snapshot'=>'encrypted:array','closed_at'=>'datetime','held_at'=>'datetime',
 'finalized_at'=>'datetime','submitted_at'=>'datetime','receipt_date'=>'encrypted','grant_date'=>'encrypted','grant_amount'=>'encrypted','revision'=>'integer'];
 public function child(){return $this->belongsTo(Child::class);}
}
