<?php

namespace App\Http\Controllers;

use App\Http\Requests\BulkStoreUsageRecordRequest;
use App\Models\Child;
use App\Models\UsageRecord;
use App\Services\DailyAttendanceRoster;
use App\Services\TransportEvidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class UsageRecordController extends Controller
{
    public function index(Request $request, DailyAttendanceRoster $roster)
    {
        $return=$request->validate(['billing_month'=>['nullable','date_format:Y-m']]);
        $date       = \Carbon\Carbon::parse($request->input('date', date('Y-m-d')))->toDateString();
        $dayOfWeek  = $this->getDayOfWeek($date);
        $facilityId = $this->facilityId();

        ['revision' => $revision, 'rows' => $rows, 'dataSource' => $dataSource, 'hasRecords' => $hasRecords] =
            $roster->forDate($facilityId, $date);

        // 追加候補の児童（契約中の全児童。フロント側で表示中の児童を除外）
        $availableChildren = Child::where('contract_status', 'active')
            ->where('facility_id', $facilityId)
            ->with('school:id,name')
            ->orderBy('name_kana')
            ->get(['id', 'name', 'name_kana', 'grade', 'pickup_required', 'school_id'])
            ->map(fn($child)=>array_merge($child->toArray(),\App\Services\SchoolDayCalendar::metadata($facilityId,$child->id,$date)));

        return Inertia::render('UsageRecords/Index', [
            'billingReturnMonth'=>$return['billing_month']??null,
            'date'              => $date,
            'dayName'           => $this->dayName($dayOfWeek),
            'rows'              => $rows,
            'dataSource'        => $dataSource,
            'hasRecords'        => $hasRecords,
            'availableChildren' => $availableChildren,
            'revision'          => $revision,
            'serverTs'          => microtime(true), // SPA遷移でのprop変更検知用
        ]);
    }

    public function bulkStore(BulkStoreUsageRecordRequest $request)
    {
        $date       = $request->date;
        $facilityId = $this->facilityId();
        $staffId    = auth()->user()->staff?->id;
        $dateStr    = \Carbon\Carbon::parse($date)->toDateString();

        // 請求確定済み・提出済みの月の出欠記録は変更不可（請求の根拠データ保護）
        $yearMonth = \Carbon\Carbon::parse($dateStr)->format('Y-m');
        $lockedPeriod = \App\Models\BillingPeriod::where('facility_id', $facilityId)
            ->where('year_month', $yearMonth)
            ->first();

        $affectedIds = collect($request->records)->pluck('child_id')->merge($request->input('removed_ids', []));
        if ($lockedPeriod?->isLocked() && !$affectedIds->contains(fn ($id) => !\App\Services\Billing\BillingClaimScope::locked($facilityId, $yearMonth, (int) $id))) {
            $message = "{$yearMonth}の請求は{$lockedPeriod->status_label}のため、出欠記録を変更できません。過誤申立・返戻処理を行ってください。";
            if (! $request->header('X-Inertia')) {
                return response()->json(['error' => $message], 423);
            }
            session()->flash('message', $message);
            session()->flash('status', 'error');
            return back();
        }

        $savedIds = [];

        $revision = DB::transaction(function () use ($request, $dateStr, $facilityId, $staffId, &$savedIds) {
            \App\Models\Facility::whereKey($facilityId)->lockForUpdate()->firstOrFail();
            $period=\App\Models\BillingPeriod::where('facility_id',$facilityId)->where('year_month',substr($dateStr,0,7))->lockForUpdate()->first();
            $snapshot = UsageRecord::withTrashed()->where('facility_id', $facilityId)
                ->whereDate('date', $dateStr)->lockForUpdate()->get();
            abort_unless($request->revision === DailyAttendanceRoster::revision($snapshot), 409,
                '別の画面で出欠が更新されました。入力を控えてから最新の一覧を開いてください。');
            $byChild = $snapshot->keyBy('child_id');
            $existing = $byChild->reject(fn ($record) => $record->trashed());
            $posted = collect($request->records)->keyBy('child_id');
            $removed = $request->input('removed_ids', []);
            foreach ($removed as $id) {
                $record = $existing->get($id);
                abort_if(!$record || $posted->has($id), 422, '削除対象を確認してください。');
                abort_if($record->supportRecord()->exists(), 422, '支援記録がある児童は削除できません。');
            }
            if($period?->isLocked()){
                foreach($existing as $id=>$old){
                    if(!\App\Services\Billing\BillingClaimScope::locked($facilityId,substr($dateStr,0,7),(int)$id))continue;
                    abort_if(in_array($id, $removed), 423, '確定済み児童を削除できません。保留・未確定の児童だけ変更してください。');
                    $rec = $posted->get($id);
                    if (!$rec) continue;
                    abort_if($this->attendanceChanges($old, $rec) !== [],423,'確定済み児童の実績は変更できません。保留・未確定の児童だけ変更してください。');
                }
                foreach($request->records as $rec)if(!isset($existing[$rec['child_id']])&&\App\Services\Billing\BillingClaimScope::locked($facilityId,substr($dateStr,0,7),(int)$rec['child_id']))abort(423,'この児童は確定済み月に追加できません。請求ボードの月遅れ・訂正を確認してください。');
            }
            // An omitted row is never a deletion request.
            foreach ($removed as $id) {
                $existing->get($id)->delete();
            }

            // 2. 残りの児童を更新または作成（過去にソフトデリートした記録があれば復活させる）
            foreach ($request->records as $rec) {
                if($period?->isLocked()&&\App\Services\Billing\BillingClaimScope::locked($facilityId,substr($dateStr,0,7),(int)$rec['child_id']))continue;
                $old = $byChild->get($rec['child_id']);
                $changes = $this->attendanceChanges($old, $rec);
                if (!$old) {
                    $changes += [
                        'child_id' => $rec['child_id'], 'facility_id' => $facilityId,
                        'date' => $dateStr, 'staff_id' => $staffId, 'billing_target' => true,
                        'is_school_day' => \App\Services\SchoolDayCalendar::value($facilityId, (int) $rec['child_id'], $dateStr) ?? true,
                        'service_type' => \App\Services\ChildServiceType::forDate($facilityId, (int) $rec['child_id'], $dateStr)['type'],
                    ];
                }
                // Legacy clients may explicitly request a service. Resolve it
                // from the effective certificate, never from the submitted value.
                if ($old && $old->service_type === null && array_key_exists('service_type', $rec)) {
                    $changes['service_type'] = \App\Services\ChildServiceType::forDate($facilityId, (int) $rec['child_id'], $dateStr)['type'];
                }
                $ur = $old ?? new UsageRecord();
                $ur->fill($changes);
                if ($ur->trashed()) {
                    $ur->restore();
                } elseif ($ur->isDirty()) {
                    $ur->save();
                }
                $savedIds[$rec['child_id']] = $ur->id;
            }
            return DailyAttendanceRoster::currentRevision($facilityId, $dateStr);
        });

        // axios（自動保存）からの場合は JSON で usage_record_id を返す
        if (! $request->header('X-Inertia')) {
            return response()->json(['ids' => $savedIds, 'revision' => $revision]);
        }

        session()->flash('message', '出席記録を保存しました。');
        session()->flash('status', 'success');
        return to_route('usage-records.index', ['date' => $dateStr]);
    }

    // The minute editor echoes the roster. An unchanged minute is not an
    // instruction to truncate seconds. Missing keys and explicit null differ.
    private function attendanceChanges(?UsageRecord $old, array $row): array
    {
        $values = \Illuminate\Support\Arr::only($row, [
            'status', 'absent_reason', 'memo', 'billing_target', 'check_in_time', 'check_out_time',
        ]);
        if (isset($values['billing_target'])) {
            $values['billing_target'] = (bool) $values['billing_target'];
        }
        foreach (['check_in_time', 'check_out_time'] as $key) {
            if (isset($values[$key]) && $values[$key] === substr($old?->{$key} ?? '', 0, 5)) {
                unset($values[$key]);
            }
        }
        if (array_key_exists('billing_context', $row)) {
            $context = $row['billing_context'] === null ? null
                : array_replace($old?->billing_context ?? [], $row['billing_context']);
            if ($this->canonical($context ?? []) !== $this->canonical($old?->billing_context ?? [])) {
                $values['billing_context'] = $context;
            }
        }
        $transport = TransportEvidence::edited($old, $row);
        foreach (TransportEvidence::DIRECTIONS as $direction) {
            $key = $direction.'_done';
            if ($old && !isset($row[$key]) && !isset($row['transport_review'][$direction])) {
                $transport[$key] = (bool) $old->{$key};
            }
        }
        TransportEvidence::assertEditableWhenChanged($old, $transport);
        $values += $transport;

        return $old ? array_filter($values, static fn ($value, $key) =>
            $value !== $old->{$key} && !($value === null && $old->{$key} === ''), ARRAY_FILTER_USE_BOTH) : $values;
    }

    private function canonical(array $value):array
    {
        if(!array_is_list($value))ksort($value);
        return array_map(fn($v)=>is_array($v)?$this->canonical($v):$v,$value);
    }

    private function getDayOfWeek(string $date): string
    {
        $map = ['Sun' => 'sun', 'Mon' => 'mon', 'Tue' => 'tue',
                'Wed' => 'wed', 'Thu' => 'thu', 'Fri' => 'fri', 'Sat' => 'sat'];
        return $map[date('D', strtotime($date))] ?? 'mon';
    }

    private function dayName(string $day): string
    {
        $names = ['mon' => '月', 'tue' => '火', 'wed' => '水',
                  'thu' => '木', 'fri' => '金', 'sat' => '土', 'sun' => '日'];
        return $names[$day] ?? '';
    }
}
