<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Child;
use App\Services\Billing\BillingWorkflow;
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
    public function index(Request $request)
    {
        $facilityId = $this->facilityId();
        $yearMonth  = \App\Services\Billing\BillingMonth::resolve($request, true);
        $validated = $request->validate([
            'child_id' => ['nullable', 'integer', Rule::exists('children', 'id')->where('facility_id', $facilityId)],
        ]);
        $childId = isset($validated['child_id']) ? (int) $validated['child_id'] : null;

        $query = UsageRecord::where('facility_id', $facilityId)
            ->where('date', 'like', $yearMonth . '%')
            ->with(['child:id,name,name_kana', 'dailyServiceRecords.serviceCodeMaster'])
            ->orderBy('date');

        if ($childId) {
            $query->where('child_id', $childId);
        }

        $records = $query->get();

        // 児童別にグルーピング
        $grouped = $records->groupBy('child_id')->map(function ($childRecords) use ($facilityId) {
            $child = $childRecords->first()->child;
            return [
                'child'   => $child,
                'records' => $childRecords->map(function ($record) use ($facilityId) {
                    $date = $record->date->format('Y-m-d');
                    $metadata = SchoolDayCalendar::metadata($facilityId, $record->child_id, $date);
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
        })->values();

        // 過去月の退所児童も選択できるよう、所属施設の全児童を表示する。
        $children = Child::where('facility_id', $facilityId)
            ->orderBy('name_kana')
            ->get(['id', 'name', 'name_kana']);

        // 月別画面は閲覧専用。確定済み月は日別画面でも既存の変更防止を適用する。
        $locked = \App\Models\BillingPeriod::where('facility_id', $facilityId)
            ->where('year_month', $yearMonth)
            ->whereIn('status', ['confirmed', 'submitted', 'completed'])
            ->exists();

        if($childId)$locked=\App\Services\Billing\BillingClaimScope::locked($facilityId,$yearMonth,$childId);
        $issues = app(BillingWorkflow::class)->overview($facilityId, $yearMonth, false)['actual_issues'];
        if ($childId) {
            $issues = array_values(array_filter($issues, fn ($issue) => $issue['child_id'] === $childId));
        }

        return Inertia::render('Billing/DailyRecords/Index', [
            'grouped'   => $grouped,
            'yearMonth' => $yearMonth,
            'childId'   => $childId,
            'children'  => $children,
            'locked'    => $locked,
            'actualIssues' => $issues,
        ]);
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
}
