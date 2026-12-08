<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A new confirmation is appended each time the reviewer checks a basis. */
final class BillingReductionConfirmation extends Model
{
    protected $fillable = ['facility_id', 'child_id', 'actor_id', 'service_type', 'review_month', 'basis_hash', 'evidence'];
    protected $casts = ['evidence' => 'encrypted:array'];
}
