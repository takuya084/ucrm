<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BillingDetail;
use App\Models\ErrorClaim;
use App\Services\Billing\ErrorClaimService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ErrorClaimController extends Controller
{
    public function __construct(
        private ErrorClaimService $errorClaimService,
    ) {}

    /**
     * 過誤申立一覧
     */
    public function index(Request $request)
    {
        $facilityId = $this->facilityId();

        $filters = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'child_id' => ['nullable', 'integer', 'min:1'],
            'case_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $target = null;
        $monthly = ErrorClaim::where('facility_id', $facilityId);
        $claims = (clone $monthly)
            ->when($filters['case_id'] ?? null, fn ($query, $case) => $query->whereKey($case))
            ->when($filters['month'] ?? null, fn ($query, $month) => $query->where('original_year_month', $month))
            ->when($filters['child_id'] ?? null, fn ($query, $child) => $query->where('child_id', $child));
        if ($request->boolean('overview') && isset($filters['case_id'], $filters['month'])) {
            $target = (clone $claims)->value('id');
            if ($target) {
                $claims = $monthly->where('original_year_month', $filters['month']);
            }
        }
        $allMonth = isset($filters['month']) && ($target || !isset($filters['case_id']));
        $claims = $claims->with(['child:id,name,name_kana', 'billingDetail'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($allMonth ? max(1, (clone $claims)->count()) : 20, ['*'], 'page', $allMonth ? 1 : null)
            ->withQueryString()
            ->through(fn (ErrorClaim $claim) => [
                ...$claim->toArray(),
                'display_status' => $claim->displayStatus(),
                'can_record_submission' => $claim->status === 'draft' || $claim->needsSubmissionCheck(),
            ]);

        return Inertia::render('Billing/ErrorClaims/Index', [
            'claims' => $claims,
            'targetCase' => $target,
            'month' => $filters['month'] ?? null,
            'filtered' => !empty($filters['month']) || !empty($filters['child_id']),
        ]);
    }

    /**
     * 過誤申立作成フォーム
     */
    public function create(BillingDetail $billingDetail)
    {
        abort_if($billingDetail->billingPeriod->facility_id !== $this->facilityId(), 403);

        $billingDetail->load(['child', 'billingPeriod', 'billingDetailLines']);

        return Inertia::render('Billing/ErrorClaims/Create', [
            'billingDetail' => $billingDetail,
        ]);
    }

    /**
     * 過誤申立を保存
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'billing_detail_id' => 'required|exists:billing_details,id',
            'claim_type'        => 'required|in:full_cancel,partial_correction',
            'reason'            => 'required|string|max:2000',
        ]);

        $detail = BillingDetail::findOrFail($validated['billing_detail_id']);
        abort_if($detail->billingPeriod->facility_id !== $this->facilityId(), 403);

        $this->errorClaimService->createErrorClaim(
            $detail,
            $validated['claim_type'],
            $validated['reason']
        );

        session()->flash('message', '過誤申立を作成しました。');
        session()->flash('status', 'success');

        return to_route('billing.error-claims.index');
    }

    /**
     * 過誤申立CSV出力
     */
    public function export(Request $request)
    {
        $facilityId = $this->facilityId();

        $claims = ErrorClaim::where('facility_id', $facilityId)
            ->where('status', 'draft')
            ->get();

        if ($claims->isEmpty()) {
            session()->flash('message', '出力対象の過誤申立がありません。');
            session()->flash('status', 'error');
            return back();
        }

        $path = $this->errorClaimService->generateErrorClaimCsv($facilityId, $claims);

        return Storage::disk('local')->download($path, null, [
            'Content-Type' => 'text/csv; charset=Shift_JIS',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function recordSubmission(Request $request, ErrorClaim $errorClaim)
    {
        $facilityId = $this->facilityId();
        abort_unless((int) $errorClaim->facility_id === (int) $facilityId, 403);
        $data = $request->validate([
            'submission_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Tokyo')->toDateString()],
            'submission_reference' => ['required', 'string', 'max:250'],
        ]);

        DB::transaction(function () use ($errorClaim, $facilityId, $data, $request) {
            $claim = ErrorClaim::where('facility_id', $facilityId)->lockForUpdate()->findOrFail($errorClaim->id);
            if ($claim->status === 'submitted' && $claim->submission_date?->toDateString() === $data['submission_date']
                && $claim->submission_reference === $data['submission_reference']) {
                return;
            }
            if ($claim->status !== 'draft' && !$claim->needsSubmissionCheck()) {
                throw ValidationException::withMessages(['submission_date' => '提出状況が変わりました。一覧を再読み込みして確認してください。']);
            }
            $previous = $claim->status;
            // Older submitted_at values were set by CSV export. Preserve that history.
            if ($previous === 'draft') {
                $claim->submitted_at = $data['submission_date'];
            }
            $claim->status = 'submitted';
            $claim->submission_date = $data['submission_date'];
            $claim->submission_reference = $data['submission_reference'];
            $claim->submission_recorded_by = $request->user()->id;
            $claim->save();
            AuditLog::record('error_claim.submission_recorded', $claim, ['status' => $previous], [
                'status' => $claim->status, 'submission_date' => $data['submission_date'],
            ]);
        });

        return back()->with(['message' => '提出を記録しました。次は提出先からの結果を確認してください。', 'status' => 'success']);
    }
}
