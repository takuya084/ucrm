<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;

class ProfessionalSupportSession extends Model
{
    use Auditable;

    protected $fillable = ['usage_record_id', 'professional_support_plan_id', 'support_record_id', 'staff_id', 'claim_choice', 'evidence'];

    protected $casts = ['evidence' => 'encrypted:array'];

    public function supportRecord()
    {
        return $this->belongsTo(SupportRecord::class);
    }

    public function plan()
    {
        return $this->belongsTo(ProfessionalSupportPlan::class, 'professional_support_plan_id');
    }
}
