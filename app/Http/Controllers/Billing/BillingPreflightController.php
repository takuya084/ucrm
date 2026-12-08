<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\{Child, Facility};
use App\Services\Billing\{BillingGuide, BillingMonth, BillingPreflight, BillingPreflightPresentation};
use Illuminate\Http\Request;
use Inertia\Inertia;

final class BillingPreflightController extends Controller
{
    public function index(Request $request, BillingPreflight $review)
    {
        $facility = Facility::findOrFail($this->facilityId());
        $month = BillingMonth::resolve($request, true);
        $child = $request->integer('child_id') ?: null;
        $rows = $review->assess($facility, $month, $child ? [$child] : null);
        $selected = $child ? $rows->get($child) : null;
        abort_if($child && !$selected, 404);
        $history = $child ? $review->history($facility->id, $month, $child) : [];

        return Inertia::render('Billing/Board/Preflight', [
            'month' => $month,
            'copy' => BillingGuide::all()['ui']['preflight'],
            'children' => $child ? [] : $rows->map(fn ($row) => [
                'id' => $row['id'], 'name' => $row['name'], 'past' => $row['past'], 'count' => count($row['checks']),
                'level' => BillingPreflight::level($row['checks']),
            ])->values(),
            'selected' => $selected ? BillingPreflightPresentation::child($selected, $month, $history) : null,
        ]);
    }

    public function record(Request $request, Child $child, BillingPreflight $review)
    {
        abort_unless($child->facility_id === $this->facilityId(), 404);
        $data = $request->validate(['month' => ['required', 'date_format:Y-m'], 'basis' => ['required', 'regex:/^[a-f0-9]{64}$/D']]);
        $month = BillingMonth::resolve($request, true);
        $review->recordReview($this->facilityId(), $month, $child->id, $data['basis'], (int) $request->user()->id);

        return to_route('billing.board.preflight', ['month' => $month, 'child_id' => $child->id])
            ->with(['message' => BillingGuide::text('preflight.saved'), 'status' => 'success']);
    }
}
