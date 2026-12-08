<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

class ProfessionalSupportPlan extends Model
{
    use Auditable;

    protected $fillable = ['support_plan_id', 'staff_id', 'valid_from', 'valid_to', 'explained_on', 'consented_on', 'evidence'];

    protected $casts = ['evidence' => 'encrypted:array'];

    public function supportPlan()
    {
        return $this->belongsTo(SupportPlan::class);
    }
}
