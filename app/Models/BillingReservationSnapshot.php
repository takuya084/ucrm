<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class BillingReservationSnapshot extends Model
{
    protected $fillable = ['facility_id', 'year_month', 'evidence'];

    protected $casts = ['evidence' => 'encrypted:array'];

    protected $hidden = ['evidence'];
}
