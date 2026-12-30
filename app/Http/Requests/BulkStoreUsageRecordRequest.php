<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkStoreUsageRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // 自施設に在籍する児童のみ受け付ける（他施設児童の出欠改変を防止）
        $facilityId = $this->user()?->staff?->facility_id;

        return [
            'date'                    => ['required', 'date'],
            'revision' => ['required', 'string', 'size:64'],
            'records' => ['present', 'array', 'required_without:removed_ids'],
            'removed_ids' => ['sometimes', 'array'],
            'removed_ids.*' => ['integer', 'distinct', 'min:1'],
            'records.*.child_id'      => [
                'required', 'integer', 'distinct',
                Rule::exists('children', 'id')
                    ->where('facility_id', $facilityId)
                    ->whereNull('deleted_at'),
            ],
            'records.*.status'        => ['required', 'in:attended,absent,absent_notice,cancel'],
            'records.*.absent_reason' => ['nullable', 'string', 'max:200'],
            'records.*.pickup_done'   => ['boolean'],
            'records.*.dropoff_done'  => ['boolean'],
            'records.*.transport_review' => ['array:pickup,dropoff'],
            'records.*.transport_review.*' => ['in:auto,performed,none'],
            'records.*.billing_target'=> ['boolean'],
            'records.*.memo'          => ['nullable', 'string', 'max:200'],
            'records.*.billing_context' => ['nullable','array:shortening_reason,actual_support_minutes,extension_requested,before_minutes,after_minutes,before_children,after_children,before_staff,after_staff,before_qualified,after_qualified,before_nurses,after_nurses,extension_shortening_reason,opening_minutes,transport_excluded,requirements_confirmed,extension_confirmed'],
            'records.*.billing_context.actual_support_minutes'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.shortening_reason'=>['nullable','in:none,user,school,traffic,facility'],
            'records.*.billing_context.extension_shortening_reason'=>['nullable','in:none,user,facility'],
            'records.*.billing_context.extension_requested'=>['nullable','boolean'],
            'records.*.billing_context.transport_excluded'=>['nullable','boolean'],
            'records.*.billing_context.requirements_confirmed'=>['nullable','boolean'],
            'records.*.billing_context.extension_confirmed'=>['nullable','boolean'],
            'records.*.billing_context.before_minutes'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.after_minutes'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.opening_minutes'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.before_children'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.after_children'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.before_staff'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.after_staff'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.before_qualified'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.after_qualified'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.before_nurses'=>['nullable','integer','min:0','max:1440'],
            'records.*.billing_context.after_nurses'=>['nullable','integer','min:0','max:1440'],
            'records.*.check_in_time' => ['nullable', 'date_format:H:i,H:i:s'],
            'records.*.check_out_time'=> ['nullable', 'date_format:H:i,H:i:s'],
        ];
    }

    public function messages(): array
    {
        return ['revision.required' => '画面の更新があります。入力内容を控えてから、このページを再読み込みしてください。'];
    }

    public function attributes(): array
    {
        return [
            'date'    => '日付',
            'records' => '出席記録',
        ];
    }
}
