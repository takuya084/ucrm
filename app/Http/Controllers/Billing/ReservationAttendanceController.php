<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Facility;
use App\Services\Billing\{BillingMonth, ReservationAttendanceReview};
use App\Services\YoyakuApiService;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class ReservationAttendanceController extends Controller
{
    public function index(Request $request, ReservationAttendanceReview $review)
    {
        $facility = Facility::findOrFail($this->facilityId());
        $month = BillingMonth::resolve($request, true);
        $child = $request->integer('child_id') ?: null;
        $result = $review->forMonth($facility, $month, focus: $child);
        $rows = collect($result['rows']);
        $children = $rows->unique('child_id')->sortBy(['name_kana', 'child_id'])->map(fn ($row) => [
            'id' => $row['child_id'], 'name' => $row['name'], 'kana' => $row['name_kana'],
        ])->values();
        $result['rows'] = $rows->when($child !== null && !$request->boolean('overview'), fn ($rows) => $rows->where('child_id', $child))->values();

        return Inertia::render('Billing/ReservationAttendanceReview', [
            'month' => $month, 'child' => $child, 'overview' => $request->boolean('overview'),
            'children' => $children, 'review' => $result,
        ]);
    }

    public function reason(Request $request, ReservationAttendanceReview $review)
    {
        $facility = Facility::findOrFail($this->facilityId());
        $input = $request->validate([
            'month' => ['required', 'date_format:Y-m'], 'date' => ['required', 'date_format:Y-m-d'],
            'child_id' => ['required', 'integer', 'min:1'], 'basis' => ['required', 'size:64', 'regex:/^[a-f0-9]+$/D'],
            'revision' => ['required', 'integer', 'min:0'], 'reason' => ['required', 'string', 'max:1000'],
        ]);
        $review->recordReason($facility, $input['month'], $input, (int) $request->user()->id);

        return to_route('billing.reservation-review.index', ['month' => $input['month'], 'child_id' => $input['child_id'], 'overview' => $request->boolean('overview') ? 1 : null])
            ->with(['message' => '予約との差の理由を記録しました。', 'status' => 'success']);
    }

    public function refresh(Request $request, ReservationAttendanceReview $review, YoyakuApiService $api)
    {
        $input = $request->validate(['month' => ['required', 'date_format:Y-m'], 'child_id' => ['nullable', 'integer', 'min:1']]);
        $review->refresh(Facility::findOrFail($this->facilityId()), $input['month'], $api);
        return to_route('billing.reservation-review.index', $input + ['overview' => $request->boolean('overview') ? 1 : null])
            ->with(['message' => '予約の取得結果を更新しました。', 'status' => 'success']);
    }
}
