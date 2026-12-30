<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\{Child, Facility};
use App\Services\Billing\{BillingAcknowledgement, BillingBoard, BillingGuide, BillingFocus, BillingMonth, BillingPreflight, BillingPreflightPresentation};
use Illuminate\Http\Request;
use Inertia\Inertia;

final class BillingPreflightController extends Controller
{
    public function index(Request $request, BillingPreflight $review)
    {
        $facility = Facility::findOrFail($this->facilityId());
        $month = BillingMonth::resolve($request, true);
        $child = $request->integer('child_id') ?: null;
        $rows = $review->assess($facility, $month, null);
        $selected = $child ? $rows->get($child) : null;
        abort_if($child && !$selected, 404);
        $history = $child ? $review->history($facility->id, $month, $child) : [];

        // The eight review areas are not the export validator. Reuse current board
        // diagnostics for unresolved cases, never overlay today's checks on archives.
        $pending = $issues = [];
        $officeBlocked = false;
        $order = [];
        $current = $rows->reject(fn ($row) => $row['past'])->keyBy('id');
        if ($current->isNotEmpty()) {
            $board = app(BillingBoard::class)->state($facility->id, $month);
            $order = array_flip(array_column($board['rows'], 'child_id'));
            $officeBlocked = !empty($board['office_issues']) || collect($board['office_notices'])->contains('blocks_submission', true);
            $board['rows'] = array_values(array_filter($board['rows'], fn ($r) => $current->has($r['child_id'])));
            foreach (BillingFocus::board($board, $facility->id)['rows'] as $row) {
                $id = $row['child_id'];
                if ($row['household_pending']) $pending[] = $id;
                foreach ($row['diagnostics'] as $issue) {
                    if (($issue['blocks'] ?? null) !== 'submission' || $issue['code'] === 'nhif_household_pending') continue;
                    $issues[$id][] = [
                        'label' => $issue['code'] === 'nhif_decision_code_missing' ? '支給決定区分が未入力' : $issue['title'],
                        'href' => $issue['direct'] ?? $issue['fixes'][0]['href'] ?? route('billing.workflow.index',
                            ['month' => $month, 'child_id' => $id, 'resume_stage' => 'submission']),
                        'direct' => isset($issue['direct']),
                    ];
                }
            }
        }
        $common = BillingFocus::common($rows->all(), $month);
        $individual = static fn ($row) => array_filter($row['checks'], fn ($check) =>
            !in_array(BillingFocus::scope($check, $row['reductionKeys'] ?? []), ['system','facility','month'], true));
        return Inertia::render('Billing/Board/Preflight', [
            'month' => $month,
            'pendingHouseholds' => $pending,
            'submissionIssues' => $issues,
            'officeBlocked' => $officeBlocked,
            'common' => $common,
            'configured' => app(\App\Services\Billing\ReservationAttendanceReview::class)->scope($facility) !== null,
            'copy' => BillingGuide::all()['ui']['preflight'] + ['worklist' => BillingGuide::all()['ui']['worklist']],
            'children' => $rows->sortBy(fn ($row) => $order[$row['id']] ?? PHP_INT_MAX)->map(fn ($row) => [
                'id' => $row['id'], 'name' => $row['name'], 'past' => $row['past'], 'count' => count($row['checks']),
                'unverified' => $row['past'] ? null : count(BillingAcknowledgement::items($row)),
                'unverifiedLocal' => $row['past'] ? null : count(BillingAcknowledgement::items(
                    array_replace($row, ['checks' => $individual($row)])
                )),
                'personal'=>count($individual($row)), 'personalLevel'=>BillingPreflight::level($individual($row)),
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
