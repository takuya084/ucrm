<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

class ProfessionalSupportMonth extends Model
{
    use Auditable;

    protected $fillable = ['facility_id', 'child_id', 'month', 'planned_days'];
}
