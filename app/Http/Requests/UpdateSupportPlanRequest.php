<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSupportPlanRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'previous_plan_id'        => ['nullable', 'integer', 'exists:support_plans,id'],
            'plan_date'               => ['required', 'date'],
            'valid_from'              => ['nullable', 'date'],
            'valid_to'                => ['nullable', 'date', 'after_or_equal:valid_from'],
            'long_term_goal'          => ['nullable', 'string', 'max:2000'],
            'short_term_goal'         => ['nullable', 'string', 'max:2000'],
            'support_policy'          => ['nullable', 'string', 'max:2000'],
            'program_content'         => ['nullable', 'string', 'max:3000'],
            'guardian_agreement'      => ['boolean'],
            'guardian_agreement_date' => ['nullable', 'date'],
            'planned_start_time'      => ['nullable', 'date_format:H:i'],
            'planned_end_time'        => ['nullable', 'date_format:H:i', 'after:planned_start_time'],
            'planned_duration_minutes'=> ['nullable', 'integer', 'min:0', 'max:720'],
            'extension_plan'=>['nullable','array:enabled,before_minutes,after_minutes,reason,band,model,school_day,holiday'],
            'extension_plan.school_day'=>['nullable','array:enabled,start_time,end_time,minutes,before_minutes,after_minutes'],
            'extension_plan.school_day.enabled'=>['nullable','boolean'],
            'extension_plan.school_day.start_time'=>['nullable','date_format:H:i'],
            'extension_plan.school_day.end_time'=>['nullable','date_format:H:i','after:extension_plan.school_day.start_time'],
            'extension_plan.school_day.minutes'=>['nullable','integer','min:0','max:720'],
            'extension_plan.school_day.before_minutes'=>['nullable','integer','min:0','max:720'],
            'extension_plan.school_day.after_minutes'=>['nullable','integer','min:0','max:720'],
            'extension_plan.holiday'=>['nullable','array:enabled,start_time,end_time,minutes,before_minutes,after_minutes'],
            'extension_plan.holiday.enabled'=>['nullable','boolean'],
            'extension_plan.holiday.start_time'=>['nullable','date_format:H:i'],
            'extension_plan.holiday.end_time'=>['nullable','date_format:H:i','after:extension_plan.holiday.start_time'],
            'extension_plan.holiday.minutes'=>['nullable','integer','min:0','max:720'],
            'extension_plan.holiday.before_minutes'=>['nullable','integer','min:0','max:720'],
            'extension_plan.holiday.after_minutes'=>['nullable','integer','min:0','max:720'],
            'extension_plan.enabled'=>['nullable','boolean'],
            'extension_plan.before_minutes'=>['nullable','integer','min:0','max:720'],
            'extension_plan.after_minutes'=>['nullable','integer','min:0','max:720'],
            'extension_plan.reason'=>['nullable','string','max:1000'],
            'extension_plan.band'=>['nullable','in:ordinary,medical'],
            'extension_plan.model'=>['nullable','in:standard,other'],
            'five_domains'            => ['nullable', 'array'],
        ];
    }
}
