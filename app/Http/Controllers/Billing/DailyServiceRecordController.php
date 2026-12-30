<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\BillingPeriod;
use App\Models\Child;
use App\Models\Facility;
use App\Models\GuardianInvoice;
use App\Services\Billing\BillingBoardPresentation;
use App\Services\Billing\BillingClaimScope;
use App\Services\Billing\BillingWorkflow;
use App\Services\Billing\PerformanceGuardianConfirmation;
use App\Services\Billing\TransportBillingReconciliation;
use App\Services\SchoolDayCalendar;
use Illuminate\Validation\Rule;
use App\Models\UsageRecord;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DailyServiceRecordController extends Controller
{
    /**
     * 月別の利用実績・請求確認（入力・修正は日別画面）
     */
    public function index(Request $request, PerformanceGuardianConfirmation $confirmation, TransportBillingReconciliation $transport)
    {
        $facilityId = $this->facilityId();
        $yearMonth  = \App\Services\Billing\BillingMonth::resolve($request, true);
        $validated = $request->validate([
            'child_id' => ['nullable', 'integer', Rule::exists('children', 'id')->where('facility_id', $facilityId)],
            'guardian' => ['nullable', 'in:pending'],
            'review_day' => ['nullable', 'date_format:Y-m-d'],
            'guardian_date' => ['nullable', 'date_format:Y-m-d'],
            'transport' => ['nullable', 'in:alerts'],
        ]);
        $childId = isset($validated['child_id']) ? (int) $validated['child_id'] : null;

        // A board link identifies the cell. An explicit filter in this screen still limits the query.
        $context = empty($validated['guardian_date'])
            && ($request->boolean('overview') || !empty($validated['review_day']));
        $highlight = $context ? $childId : null;
        if ($context) {
            $childId = null;
            unset($validated['transport']);
            // A day editor must load its record even when it was already confirmed.
            // The explicit pending queue below the full table has its own filter.
            if (!empty($validated['review_day'])) {
                unset($validated['guardian']);
            }
        }

        $query = UsageRecord::where('facility_id', $facilityId)
            ->where('date', 'like', $yearMonth . '%')
            ->with(['child:id,name,name_kana', 'dailyServiceRecords.serviceCodeMaster'])
            ->orderBy('date')->orderBy('id');

        if ($childId) {
            $query->where('child_id', $childId);
        }

        $date = $validated['guardian_date'] ?? null;
        if ($date) {
            abort_unless($childId && str_starts_with($date, $yearMonth.'-'), 404);
            $query->whereDate('date', $date);
        }
        $records = $query->get();

        $calendar = SchoolDayCalendar::forRecords($facilityId, $records);
        // 児童別にグルーピング
        $grouped = $records->groupBy('child_id')->map(function ($childRecords) use ($calendar) {
            $child = $childRecords->first()->child;
            return [
                'child'   => $child,
                'records' => $childRecords->map(function ($record) use ($calendar) {
                    $date = $record->date->format('Y-m-d');
                    $metadata = $calendar[$record->id];
                    return $metadata + [
                        'id'                   => $record->id,
                        'date'                 => $record->date->format('Y-m-d'),
                        'status'               => $record->status,
                        'status_label'         => UsageRecord::STATUS_LABELS[$record->status] ?? $record->status,
                        'billing_target'       => (bool) $record->billing_target,
                        'check_in_time'        => $record->check_in_time ? substr($record->check_in_time, 0, 5) : null,
                        'check_out_time'       => $record->check_out_time ? substr($record->check_out_time, 0, 5) : null,
                        'is_school_day'        => (bool) $record->is_school_day,
                        'service_type'         => $record->service_type,
                        'pickup_done'          => $record->pickup_done,
                        'dropoff_done'         => $record->dropoff_done,
                        'daily_service_records' => $record->dailyServiceRecords->map(fn($dsr) => [
                            'id'            => $dsr->id,
                            'service_code'  => $dsr->service_code,
                            'service_name'  => $dsr->serviceCodeMaster?->service_name ?? '',
                            'units'         => $dsr->units,
                        ]),
                    ];
                })->values(),
            ];
        })->sortBy(fn ($group) => [
            $group['child']->name_kana ?: $group['child']->name, $group['child']->id,
        ])->values();

        if (!$date) {
            // 過去月の退所児童も選択できるよう、所属施設の全児童を表示する。
            $children = Child::where('facility_id', $facilityId)
                ->orderBy('name_kana')
                ->get(['id', 'name', 'name_kana']);

            // 月別の単一時刻補正も確定ロックの対象。
            $locked = \App\Models\BillingPeriod::where('facility_id', $facilityId)
                ->where('year_month', $yearMonth)
                ->whereIn('status', ['confirmed', 'submitted', 'completed'])
                ->exists();

            if($childId)$locked=\App\Services\Billing\BillingClaimScope::locked($facilityId,$yearMonth,$childId);
            // Reuse this page's records. No need to calculate later billing stages.
            $assignments = \Illuminate\Support\Facades\DB::table('daily_transport_assignments')
                ->where('facility_id', $facilityId)->where('service_date', 'like', $yearMonth.'%')
                ->when($childId, fn ($query) => $query->where('child_id', $childId))
                ->orderBy('id')->get(['child_id', 'service_date']);
            $issues = BillingWorkflow::actualIssues($records->sortBy('id'), $assignments);

        }

        $confirmations = $confirmation->forMonth($facilityId, $yearMonth, $childId, history: !$date);
        $paidChildren = GuardianInvoice::where('facility_id', $facilityId)->where('year_month', $yearMonth)
            ->get()->filter(fn (GuardianInvoice $invoice) => BillingBoardPresentation::hasPayment($invoice))->pluck('child_id');
        $period = BillingPeriod::where('facility_id', $facilityId)->where('year_month', $yearMonth)->first();
        $periodLocked = $period?->isLocked();
        $editingLocked = $confirmations->pluck('child_id')->unique()->mapWithKeys(fn (int $id) => [
            $id => $paidChildren->contains($id) || ($periodLocked && BillingClaimScope::locked($facilityId, $yearMonth, $id)),
        ]);
        $check = $date ? $confirmations->firstWhere('date', $date) : null;
        // Keep confirmed cells in the month even when their histories are absent from the queue.
        $confirmedCells = ($validated['guardian'] ?? null) === 'pending'
            ? $confirmations->where('status', 'confirmed')
                ->map(fn ($row) => collect($row)->only(['child_id', 'date', 'status', 'label'])->all())->values()
            : [];
        $confirmations = $confirmations
            ->when(($validated['guardian'] ?? null) === 'pending', fn ($rows) => $rows->where('status', '!=', 'confirmed'))
            ->map(fn ($row) => collect($row)->except(['source_hash', 'reported_at'])->all() + [
                'editable' => !$editingLocked[$row['child_id']],
            ])->values();
        if ($date) {
            // Return only the requested day, including the fresh status after POST.
            abort_unless($check, 404);
            return Inertia::render('Billing/DailyRecords/GuardianDay', [
                'yearMonth' => $yearMonth,
                'child' => Child::where('facility_id', $facilityId)->findOrFail($childId, ['id', 'name']),
                'records' => $records->map(fn ($record) => [
                    'status' => UsageRecord::STATUS_LABELS[$record->status] ?? $record->status,
                    'arrival' => substr((string) $record->check_in_time, 0, 5),
                    'departure' => substr((string) $record->check_out_time, 0, 5),
                    'pickup' => $record->pickup_done, 'dropoff' => $record->dropoff_done,
                ])->values(),
                'check' => collect($check)->except(['source_hash','reported_at'])->all() + [
                    'editable' => !$editingLocked[$childId], 'history' => [],
                ],
            ]);
        }
        $transportRows = $transport->forMonth(Facility::findOrFail($facilityId), $yearMonth, $period, $childId)
            ->when(($validated['transport'] ?? null) === 'alerts', fn ($rows) => $rows->filter(fn ($row) => $row['alerts']))->values();

        return Inertia::render('Billing/DailyRecords/Index', [
            'grouped'   => $grouped,
            'timeRepairs' => fn () => $locked || $childId || !empty($validated['review_day'])
                || !empty($validated['guardian']) || !empty($validated['transport'])
                ? [] : $this->timeRepairs($facilityId, $yearMonth, $records, $paidChildren),
            'yearMonth' => $yearMonth,
            'childId'   => $childId,
            'highlight' => $highlight,
            'children'  => $children,
            'locked'    => $locked,
            'actualIssues' => $issues,
            'guardianConfirmations' => $confirmations,
            'confirmedCells' => $confirmedCells,
            'guardianFilter' => $validated['guardian'] ?? null,
            'transportRows' => $transportRows,
            'transportFilter' => $validated['transport'] ?? null,
        ]);
    }

    public function recordGuardianConfirmation(Request $request, PerformanceGuardianConfirmation $confirmation)
    {
        $input = $request->validate([
            'child_id' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'token' => ['required', 'string', 'size:64'],
            'status' => ['required', 'in:confirmed,disputed,recheck_pending'],
            'at' => ['required_if:status,confirmed,disputed', 'nullable', 'date_format:Y-m-d\TH:i'],
            'method' => ['required_if:status,confirmed,disputed', 'nullable', 'string', 'max:120'],
            'guardian' => ['required_if:status,confirmed,disputed', 'nullable', 'string', 'max:120'],
            'note' => ['required_if:status,disputed,recheck_pending', 'nullable', 'string', 'max:1000'],
        ]);
        $confirmation->record($this->facilityId(), (int) $input['child_id'], $input['date'], $input, (int) $request->user()->id);

        return back()->with(['message' => '保護者確認の記録を保存しました。', 'status' => 'success']);
    }

    /**
     * 日別サービス実績の一括更新
     */
    public function bulkUpdate(Request $request)
    {
        $validated = $request->validate([
            'records'                          => 'required|array',
            'records.*.usage_record_id'        => 'required|exists:usage_records,id',
            'records.*.check_in_time'          => 'nullable|date_format:H:i',
            'records.*.check_out_time'         => 'nullable|date_format:H:i',
            'records.*.is_school_day'          => 'required|boolean',
            'records.*.service_type'           => 'nullable|in:houday,jidou',
        ]);

        $facilityId = $this->facilityId();

        // 請求確定済み・提出済みの月の実績は変更不可（請求の根拠データ保護）
        $lockedMonths = \App\Models\BillingPeriod::where('facility_id', $facilityId)
            ->whereIn('status', ['confirmed', 'submitted', 'completed'])
            ->pluck('year_month')
            ->all();

        $skipped = 0;
        foreach ($validated['records'] as $rec) {
            $record = UsageRecord::where('id', $rec['usage_record_id'])
                ->where('facility_id', $facilityId)
                ->first();

            if (!$record) {
                continue;
            }

            if (in_array($record->date->format('Y-m'), $lockedMonths, true)) {
                $skipped++;
                continue;
            }

            $record->update([
                'check_in_time'  => $rec['check_in_time'],
                'check_out_time' => $rec['check_out_time'],
                'is_school_day'  => $rec['is_school_day'],
                'service_type'   => $rec['service_type'] ?? null,
            ]);
        }

        if ($skipped > 0) {
            session()->flash('message', "実績記録を更新しました（請求確定済みの {$skipped} 件はスキップ）。");
            session()->flash('status', 'warning');
        } else {
            session()->flash('message', '実績記録を更新しました。');
            session()->flash('status', 'success');
        }

        return back();
    }

    // Offer the existing board repair only for one missing time. Never issue a
    // fresh token for an older view if a record changed between the two reads.
    private function timeRepairs(int $facility, string $month, iterable $records, $paidChildren): array
    {
        $missing = [];
        foreach ($records as $record) {
            if ($record->status !== 'attended' || $paidChildren->contains($record->child_id)) continue;
            $times = $record->only(['check_in_time', 'check_out_time']);
            $issues = BillingWorkflow::timeProblems($times);
            if (count($issues) === 1 && !$times[array_key_first($issues)]) {
                $missing[$record->id] = [$record, array_key_first($issues)];
            }
        }
        if (!$missing) return [];

        $board = app(\App\Services\Billing\BillingBoard::class)->state($facility, $month);
        if (!$board['available']) return [];
        $repairs = [];
        foreach ($board['rows'] as $row) {
            if ($row['finalized'] || $row['on_hold'] || $row['state'] === 'no_claim') continue;
            foreach ($row['actual']['snapshot'][0] ?? [] as $snapshot) {
                if (!isset($missing[$snapshot['id']])) continue;
                [$record, $field] = $missing[$snapshot['id']];
                if ($row['child_id'] !== $record->child_id || $snapshot['status'] !== 'attended'
                    || $snapshot['date'] !== $record->date->format('Y-m-d')
                    || $snapshot['check_in_time'] !== $record->check_in_time
                    || $snapshot['check_out_time'] !== $record->check_out_time) continue;
                $repairs[$record->id] = ['field' => $field, 'token' => $row['token']];
            }
        }
        return $repairs;
    }
}
