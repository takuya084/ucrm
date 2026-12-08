<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\{BillingMonth, InterofficeBillingReview};
use Illuminate\Http\Request;
use Illuminate\Validation\{Rule, ValidationException};
use Inertia\Inertia;

final class InterofficeBillingController extends Controller
{
    public function index(Request $request, InterofficeBillingReview $review)
    {
        $month = BillingMonth::resolve($request, true);
        $focus = $request->integer('child_id') ?: null;
        $rows = $review->forMonth($this->facilityId(), $month, focus: $focus);

        return Inertia::render('Billing/InterofficeReview', [
            'month' => $month, 'monthLabel' => BillingMonth::label($month), 'focus' => $focus,
            'children' => $rows->map(fn ($row) => array_intersect_key($row, array_flip(['id', 'name', 'count'])))->values(),
            'review' => $rows->get($focus), 'services' => InterofficeBillingReview::SERVICES,
            'contactStates' => InterofficeBillingReview::CONTACT_STATES,
        ]);
    }

    public function usage(Request $request, InterofficeBillingReview $review)
    {
        $today = now('Asia/Tokyo')->toDateString();
        $input = $request->validate($this->scopeRules() + [
            'status' => ['required', 'in:partial,complete'],
            'zero_confirmed' => ['sometimes', 'boolean'],
            'visits' => ['present', 'array', 'max:155'],
            'visits.*' => ['required', 'array:date,type,start,end'],
            'visits.*.date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'visits.*.type' => ['required', Rule::in(array_keys(InterofficeBillingReview::SERVICES))],
            'visits.*.start' => ['nullable', 'required_with:visits.*.end', 'date_format:H:i'],
            'visits.*.end' => ['nullable', 'required_with:visits.*.start', 'date_format:H:i', 'after:visits.*.start'],
        ]);
        $dates = [];
        foreach ($input['visits'] as $index => $visit) {
            if (!str_starts_with($visit['date'], $input['month'].'-')) {
                throw ValidationException::withMessages(["visits.$index.date" => '対象月の利用日を指定してください。']);
            }
            $key = $visit['date'].'|'.$visit['type'];
            if (isset($dates[$key])) {
                throw ValidationException::withMessages(["visits.$index.date" => '同じ日・サービス種別の利用実績が重複しています。']);
            }
            $dates[$key] = true;
        }
        if ($input['status'] === 'complete' && !$dates && !($input['zero_confirmed'] ?? false)) {
            throw ValidationException::withMessages(['zero_confirmed' => '利用が0日であることを資料で確認してください。']);
        }
        if ($input['status'] === 'complete' && collect($input['visits'])->contains('type', 'unknown')) {
            throw ValidationException::withMessages(['status' => 'サービス種別を未確認の実績があります。一部確認として保存してください。']);
        }

        return $this->save($request, $review, 'usage', $input);
    }

    public function contact(Request $request, InterofficeBillingReview $review)
    {
        $today = now('Asia/Tokyo')->toDateString();
        $input = $request->validate($this->scopeRules() + [
            'kind' => ['required', 'in:return,error_claim'], 'case_id' => ['required', 'integer', 'min:1'],
            'status' => ['required', Rule::in(array_keys(InterofficeBillingReview::CONTACT_STATES))],
            'contact_date' => ['nullable', 'required_if:status,contacted,awaiting,completed', 'date_format:Y-m-d', 'before_or_equal:'.$today],
        ]);
        if (in_array($input['status'], ['affected', 'unaffected'], true)) {
            $input['contact_date'] = null;
        }

        return $this->save($request, $review, $input['kind'], $input);
    }

    private function scopeRules(): array
    {
        return [
            'month' => ['required', 'date_format:Y-m'], 'child_id' => ['required', 'integer', 'min:1'],
            'provider_id' => ['required', 'integer', 'min:1'], 'revision' => ['required', 'integer', 'min:0'],
            'reference' => ['required', 'string', 'max:1000'],
        ];
    }

    private function save(Request $request, InterofficeBillingReview $review, string $kind, array $input)
    {
        $review->record($this->facilityId(), $input['month'], (int) $input['child_id'], (int) $request->user()->id, $kind, $input);

        return to_route('billing.interoffice-review.index', ['month' => $input['month'], 'child_id' => $input['child_id']])
            ->with(['message' => '他事業所との照合記録を保存しました。', 'status' => 'success']);
    }
}
