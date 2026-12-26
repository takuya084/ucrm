<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Child;
use App\Models\ClaimReturn;
use App\Services\Billing\ErrorClaimService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ClaimReturnController extends Controller
{
    public function __construct(
        private ErrorClaimService $errorClaimService,
    ) {}

    /**
     * 返戻一覧
     */
    public function index(Request $request)
    {
        $facilityId = $this->facilityId();

        $query = ClaimReturn::where('facility_id', $facilityId)
            ->with(['child:id,name,name_kana', 'billingDetail:id,total_amount,billing_period_id']);

        // Resolve the requested case inside its original scope before showing the month.
        $target = null;
        $monthly = clone $query;
        if ($request->filled('case_id')) {
            $query->whereKey($request->validate(['case_id'=>['required','integer','min:1']])['case_id']);
        }
        if ($month = $request->input('month')) {
            $query->where('year_month', $month);
        }
        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }
        if ($childId = $request->input('child_id')) {
            $query->where('child_id', $childId);
        }
        if ($code = $request->input('return_code')) {
            $query->where('return_code', $code);
        }

        if ($request->boolean('overview') && $request->filled(['case_id', 'month'])) {
            $request->validate(['month' => ['date_format:Y-m']]);
            $target = (clone $query)->value('id');
            if ($target) {
                $query = $monthly->where('year_month', $month);
            }
        }
        $allMonth = $request->filled('month') && ($target || !$request->filled('case_id'));
        $returns = $query->orderByDesc('received_at')->orderByDesc('id')
            ->paginate($allMonth ? max(1, (clone $query)->count()) : 20, ['*'], 'page', $allMonth ? 1 : null)->withQueryString()
            ->through(fn (ClaimReturn $record) => [
                ...$record->toArray(),
                'resubmission_date' => $record->resubmitted_at?->toDateString(),
                'resolution_date' => $record->resolved_at?->toDateString(),
            ]);

        // サマリー
        $summary = ClaimReturn::where('facility_id', $facilityId)
            ->get()
            ->groupBy('status')
            ->map(fn($rows)=>(object)['cnt'=>$rows->count(),'total'=>$rows->sum('original_amount')]);

        $stats = [
            'returned'     => (int) ($summary['returned']->cnt     ?? 0),
            'resubmitting' => (int) ($summary['resubmitting']->cnt ?? 0),
            'resubmitted'  => (int) ($summary['resubmitted']->cnt  ?? 0),
            'resolved'     => (int) ($summary['resolved']->cnt     ?? 0),
            'total_amount' => (int) $summary->sum('total'),
        ];

        $children = Child::where('facility_id', $facilityId)
            ->where('contract_status', 'active')
            ->orderBy('name_kana')
            ->get(['id', 'name', 'name_kana']);

        return Inertia::render('Billing/Returns/Index', [
            'returns'      => $returns,
            'targetCase'   => $target,
            'children'     => $children,
            'stats'        => $stats,
            'filters'      => $target ? ['month' => $month] : $request->only(['month', 'status', 'child_id', 'return_code']),
            'statusLabels' => ClaimReturn::STATUS_LABELS,
            'codePresets'  => ClaimReturn::RETURN_CODE_PRESETS,
        ]);
    }

    /**
     * 返戻を登録
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'year_month'      => 'required|date_format:Y-m',
            'child_id'        => 'required|exists:children,id',
            'return_code'     => 'nullable|string|max:10',
            'return_reason'   => 'nullable|string|max:2000',
            'original_amount' => 'required|integer|min:0',
            'received_at'     => 'required|date',
            'remarks'         => 'nullable|string|max:1000',
        ]);

        $facilityId = $this->facilityId();

        $this->errorClaimService->registerReturn(
            $facilityId,
            null,
            $validated['year_month'],
            $validated['child_id'],
            $validated['return_code'] ?? '',
            $validated['return_reason'] ?? '',
            $validated['original_amount'],
            $validated['received_at'],
        );

        if (!empty($validated['remarks'])) {
            ClaimReturn::where('facility_id', $facilityId)
                ->where('child_id', $validated['child_id'])
                ->where('year_month', $validated['year_month'])
                ->latest('id')->first()?->update(['remarks' => $validated['remarks']]);
        }

        return back()->with(['message' => '返戻を登録しました。', 'status' => 'success']);
    }

    /**
     * 返戻レコードの編集
     */
    public function update(Request $request, ClaimReturn $claimReturn)
    {
        abort_if($claimReturn->facility_id !== $this->facilityId(), 403);

        $data = $request->validate([
            'return_code'   => ['nullable', 'string', 'max:10'],
            'return_reason' => ['nullable', 'string', 'max:2000'],
            'remarks'       => ['nullable', 'string', 'max:1000'],
            'received_at'   => ['nullable', 'date'],
        ]);

        $claimReturn->update($data);

        return back()->with(['message' => '返戻情報を更新しました。', 'status' => 'success']);
    }

    /**
     * ステータス遷移（returned → resubmitting → resubmitted → resolved）
     */
    public function transition(Request $request, ClaimReturn $claimReturn)
    {
        abort_if($claimReturn->facility_id !== $this->facilityId(), 403);

        $data = $request->validate([
            'action' => ['required', 'in:start_resubmit,mark_resubmitted,mark_resolved,revert'],
            'date' => ['required_if:action,mark_resubmitted,mark_resolved', 'nullable', 'date_format:Y-m-d', 'before_or_equal:'.today('Asia/Tokyo')->toDateString()],
            'expected_status' => ['required_if:action,revert', 'in:resubmitting,resubmitted,resolved'],
        ]);

        DB::transaction(function () use ($claimReturn, $data) {
            $record = ClaimReturn::where('facility_id', $this->facilityId())
                ->lockForUpdate()->findOrFail($claimReturn->id);
            $date = $data['date'] ?? null;
            $action = $data['action'];
            $expected = match ($action) {
                'start_resubmit' => 'returned',
                'mark_resubmitted' => 'resubmitting',
                'mark_resolved' => 'resubmitted',
                'revert' => $data['expected_status'],
            };
            $updates = match ($action) {
                'start_resubmit' => ['status' => 'resubmitting'],
                'mark_resubmitted' => ['status' => 'resubmitted', 'resubmitted_at' => $date],
                'mark_resolved' => ['status' => 'resolved', 'resolved_at' => $date],
                'revert' => $this->revertStatus($record),
            };

            if (($action === 'mark_resubmitted' && $record->status === 'resubmitted' && $record->resubmitted_at?->toDateString() === $date)
                || ($action === 'mark_resolved' && $record->status === 'resolved' && $record->resolved_at?->toDateString() === $date)) {
                return;
            }
            if ($record->status !== $expected) {
                throw ValidationException::withMessages(['action' => 'この返戻の状態が変わりました。一覧を確認してください。']);
            }
            $earliest = $action === 'mark_resolved'
                ? ($record->resubmitted_at ?? $record->received_at)
                : $record->received_at;
            if ($date && $earliest && $date < $earliest->toDateString()) {
                throw ValidationException::withMessages(['date' => '返戻の受領日・再請求日以降の日付を入力してください。']);
            }

            $before = $record->only(array_keys($updates));
            $record->update($updates);
            AuditLog::record('claim_return.status_changed', $record, $before, $updates);
        });

        return back()->with(['message' => '返戻の対応記録を更新しました。', 'status' => 'success']);
    }

    private function revertStatus(ClaimReturn $r): array
    {
        return match ($r->status) {
            'resolved'     => ['status' => 'resubmitted',  'resolved_at' => null],
            'resubmitted'  => ['status' => 'resubmitting', 'resubmitted_at' => null],
            'resubmitting' => ['status' => 'returned'],
            default        => [],
        };
    }

    /**
     * 国保連返戻CSVを一括インポート
     */
    public function import(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $result = $this->errorClaimService->importReturnsCsv(
            $this->facilityId(),
            $request->file('file')->getRealPath(),
        );

        $msg = "取込完了: 登録{$result['imported']}件 / スキップ{$result['skipped']}件";
        if (!empty($result['errors'])) {
            $msg .= ' / エラー ' . count($result['errors']) . '件';
        }

        return back()->with([
            'message'       => $msg,
            'status'        => $result['imported'] > 0 ? 'success' : 'warning',
            'import_errors' => $result['errors'],
        ]);
    }

    /**
     * 旧エンドポイント（互換用）
     */
    public function resubmit(ClaimReturn $claimReturn)
    {
        abort_if($claimReturn->facility_id !== $this->facilityId(), 403);

        if ($claimReturn->status === 'returned') {
            $claimReturn->update(['status' => 'resubmitting']);
        }

        return back()->with(['message' => '再請求準備を開始しました。', 'status' => 'success']);
    }
}
