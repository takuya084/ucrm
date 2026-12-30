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
            $existing = $snapshot->reject(fn ($record) => $record->trashed())->keyBy('child_id');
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
                    $current=['status'=>$old->status,'absent_reason'=>$old->absent_reason??'','memo'=>$old->memo??'',
                        'check_in_time'=>substr($old->check_in_time??'',0,5),'check_out_time'=>substr($old->check_out_time??'',0,5),
                        'pickup_done'=>(bool)$old->pickup_done,'dropoff_done'=>(bool)$old->dropoff_done,'billing_target'=>(bool)$old->billing_target];
                    $incoming=['status'=>$rec['status'],'absent_reason'=>$rec['absent_reason']??'','memo'=>$rec['memo']??'',
                        'check_in_time'=>$rec['check_in_time']??'','check_out_time'=>$rec['check_out_time']??'',
                        'pickup_done'=>(bool)($rec['pickup_done']??$old->pickup_done),'dropoff_done'=>(bool)($rec['dropoff_done']??$old->dropoff_done),'billing_target'=>(bool)($rec['billing_target']??true)];
                    abort_if($current!==$incoming||!empty($rec['transport_review'])||$this->canonical($old->billing_context??[])!==$this->canonical($rec['billing_context']??$old->billing_context??[]),423,'確定済み児童の実績は変更できません。保留・未確定の児童だけ変更してください。');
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
                $old=UsageRecord::withTrashed()->where('facility_id',$facilityId)->where('child_id',$rec['child_id'])->whereDate('date',$dateStr)->first();
                $transport = TransportEvidence::edited($old, $rec);
                TransportEvidence::assertEditableWhenChanged($old, $transport);
                $schoolDay=\App\Services\SchoolDayCalendar::value($facilityId,(int)$rec['child_id'],$dateStr);
                $service=\App\Services\ChildServiceType::forDate($facilityId,(int)$rec['child_id'],$dateStr);
                $ur = UsageRecord::withTrashed()->whereDate('date', $dateStr)->updateOrCreate(
                    ['child_id' => $rec['child_id'], 'facility_id' => $facilityId],
                    [
                        'date'           => $dateStr,
                        'facility_id'    => $facilityId,
                        'staff_id'       => $staffId,
                        'status'         => $rec['status'],
                        'absent_reason'  => $rec['absent_reason'] ?? null,
                        'billing_target'  => $rec['billing_target'] ?? true,
                        'memo'            => $rec['memo'] ?? null,
                        'billing_context'=> $rec['billing_context'] ?? $old?->billing_context,
                        'check_in_time'   => $rec['check_in_time'] ?? null,
                        'check_out_time'  => $rec['check_out_time'] ?? null,
                        'is_school_day'   => $schoolDay ?? $old?->is_school_day ?? true,
                        'service_type'    => $service['type'],
                    ] + $transport
                );
                if ($ur->trashed()) {
                    $ur->restore();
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
