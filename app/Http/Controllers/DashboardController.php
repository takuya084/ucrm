<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\Child;
use App\Models\UsageRecord;
use App\Models\DailyActivityPlan;
use App\Models\RecipientCertificate;
use App\Models\MonitoringRecord;
use App\Models\SupportPlan;
use App\Models\Inquiry;
use App\Services\DailyAttendanceRoster;
use App\Services\DailyWorkService;

class DashboardController extends Controller
{
    public function index(Request $request, DailyWorkService $dailyWork, DailyAttendanceRoster $roster, \App\Services\DailyTransportOverview $transport)
    {
        $validated = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $today = $validated['date'] ?? today()->toDateString();
        $facilityId = $this->facilityId();
        $staff = auth()->user()->staff;
        $canManage = in_array($staff?->role, ['admin', 'leader'], true);
        $attendance = $roster->forDate($facilityId, $today);
        $visits = $attendance['rows']
            ->filter(fn ($row) => $row['status'] === 'attended' && $row['child_name'] !== null)
            ->unique('child_id')
            ->map(fn ($row) => [
                'childId' => $row['child_id'],
                'name' => $row['child_name'],
                'arrival' => $row['check_in_time'],
                'departure' => $row['check_out_time'],
                'pickup' => $row['yoyaku_pickup_time'],
                'dropoff' => $row['yoyaku_dropoff_time'],
                'pickupLocation' => $row['yoyaku_pickup_location'],
                'dropoffLocation' => $row['yoyaku_dropoff_location'],
                'allergy' => $row['allergy_note'],
                'home' => $row['contact_note_home_entry'] ? $row['contact_note_state']['home'] : null,
            ])
            ->values();

        $absenceData=$attendance['absenceData'];
        $absences=$attendance['rows']->filter(fn($row)=>in_array($row['status'],['absent','absent_notice','cancel'],true))->map(fn($row)=>[
            'child_id'=>$row['child_id'],'status'=>UsageRecord::STATUS_LABELS[$row['status']] ?? $row['status'],'name'=>$row['child_name'],'reason'=>$row['absent_reason'] ?? '',
            'notice'=>$row['absence_notice'] ?? null,
        ])->values();
        $transportData = $transport->forDate($facilityId, $today, $visits, $canManage);

        // 今日の出席サマリー
        $todayAttended = UsageRecord::where('facility_id', $facilityId)
            ->whereDate('date', $today)
            ->where('status', 'attended')
            ->count();

        $todayTotal = UsageRecord::where('facility_id', $facilityId)
            ->whereDate('date', $today)
            ->count();

        $todayWithSupport = UsageRecord::where('facility_id', $facilityId)
            ->whereDate('date', $today)
            ->whereHas('supportRecord')
            ->count();

        // 利用児童数（アクティブ）
        $activeChildren = Child::where('facility_id', $facilityId)
            ->where('contract_status', 'active')
            ->count();

        $expiringCertificates = $monitoringDue = $pendingAgreements = $openInquiries = [];
        $officeTasks = [];
        $billingGuide = null;
        $billingMonth = today()->subMonthNoOverflow()->format('Y-m');

        if ($canManage) {
            // 受給者証の期限アラート（30日以内）
            $certificates=RecipientCertificate::whereHas('child',fn($q)=>$q->where('facility_id',$facilityId))
                ->where('status','active')->with('child:id,name')->get();
            $expiringCertificates=\App\Services\RecipientCertificateSelection::expiring($certificates,now('Asia/Tokyo')->toDateString());

            // モニタリング期限アラート（30日以内 + 超過）
            $monitoringDue = MonitoringRecord::where('next_review_date', '<=', date('Y-m-d', strtotime('+30 days')))
                ->whereHas('child', fn($q) => $q->where('facility_id', $facilityId))
                ->with('child:id,name')
                ->orderBy('next_review_date')
                ->get(['id', 'child_id', 'next_review_date', 'monitoring_date']);

            // 個別支援計画：同意待ち
            $pendingAgreements = SupportPlan::where('guardian_agreement', false)
                ->whereHas('child', fn($q) => $q->where('facility_id', $facilityId))
                ->with('child:id,name')
                ->orderBy('valid_from')
                ->get(['id', 'child_id', 'valid_from', 'valid_to', 'plan_date']);

            // The dashboard is an entry point. Fresh source/evidence checks run only in the billing workspace.
            $available=\Illuminate\Support\Facades\Schema::hasTable('billing_workflow_events');
            $billingGuide=['available'=>$available,'phase'=>'overview',
                'message'=>$available?'実績確認・上限管理・請求の進捗を確認します。':'請求業務は更新準備中です。マイグレーション完了後に開けます。'];

            // 月をまたいだ未対応もホームに集約する。編集の入口は各メニューのみ。
            $officeTasks = collect([
                ['key' => 'invoices', 'label' => '利用者請求の未入金', 'menu' => '利用者請求',
                    'model' => \App\Models\GuardianInvoice::class, 'field' => 'payment_status',
                    'statuses' => ['unpaid', 'partial', 'overdue'], 'labels' => \App\Models\GuardianInvoice::PAYMENT_STATUS_LABELS, 'month' => 'year_month'],
                ['key' => 'returns', 'label' => '未解決の返戻', 'menu' => '返戻管理',
                    'model' => \App\Models\ClaimReturn::class, 'field' => 'status',
                    'statuses' => ['returned', 'resubmitting', 'resubmitted'], 'labels' => \App\Models\ClaimReturn::STATUS_LABELS, 'month' => 'year_month'],
                ['key' => 'claims', 'label' => '確認が必要な過誤申立', 'menu' => '過誤申立',
                    'model' => \App\Models\ErrorClaim::class, 'field' => 'status',
                    'statuses' => ['draft', 'rejected'], 'labels' => \App\Models\ErrorClaim::STATUS_LABELS, 'month' => 'original_year_month'],
            ])->map(fn ($task) => [
                'key' => $task['key'], 'label' => $task['label'], 'menu' => $task['menu'],
                'rows' => $task['model']::where('facility_id', $facilityId)
                    ->whereHas('child', fn ($q) => $q->where('facility_id', $facilityId))
                    ->where(function ($query) use ($task) {
                        $query->whereIn($task['field'], $task['statuses']);
                        if ($task['key'] === 'claims') {
                            $query->orWhere(fn ($claims) => $claims->where('status', 'submitted')->whereNull('submission_date'));
                        }
                    })->with('child:id,name')
                    ->orderBy($task['month'])->orderBy('id')->get()->map(function ($row) use ($task) {
                        $month = $row->{$task['month']};
                        $target = ['month' => $month, 'child_id' => $row->child_id];
                        return [
                            'id' => $row->id, 'child_name' => $row->child->name, 'month' => $month,
                            'status' => $task['key'] === 'claims' ? $row->displayStatus() : $task['labels'][$row->{$task['field']}],
                            'href' => match ($task['key']) {
                                'invoices' => route('billing.board.payment-review', $row->id),
                                'returns' => route('billing.returns.index', $target),
                                'claims' => route('billing.error-claims.index', $target),
                            },
                        ];
                    })->values(),
            ])->values();

            // 問い合わせ：未対応
            $openInquiries = Inquiry::whereIn('status', ['open', 'in_progress'])
                ->whereHas('child', fn($q) => $q->where('facility_id', $facilityId))
                ->with('child:id,name')
                ->orderBy('created_at', 'desc')
                ->get(['id', 'child_id', 'category', 'status', 'created_at']);
        }

        return Inertia::render('Dashboard', [
            'date' => $today,
            'visits' => $visits,
            'attendanceSource' => $attendance['dataSource'],
            'canManage' => $canManage,
            'activityCategories' => DailyActivityPlan::CATEGORIES,
            'activities' => DailyActivityPlan::forDate($facilityId, $today),
            ...$transportData,
            'calendarToday' => today()->toDateString(),
            'absences'=>$absences, 'absenceAvailable'=>$absenceData['available'],
            'attendanceSummary'=>['attended'=>$visits->count(),'saved'=>$attendance['hasRecords']],
            'dailyWork' => $dailyWork->forDate($facilityId, $today, $absenceData),
            'todayStats' => [
                'attended'    => $todayAttended,
                'absent' => UsageRecord::where('facility_id', $facilityId)->whereDate('date', $today)->whereIn('status', ['absent','absent_notice'])->count(),
                'total'       => $todayTotal,
                'withSupport' => $todayWithSupport,
                'date'        => $today,
            ],
            'activeChildren'      => $activeChildren,
            'expiringCertificates' => $expiringCertificates,
            'monitoringDue'       => $monitoringDue,
            'pendingAgreements'   => $pendingAgreements,
            'openInquiries'       => $openInquiries,
            'billingMonth'        => $billingMonth,
            'billingGuide'        => $billingGuide,
            'officeTasks'         => $officeTasks,
        ]);
    }
}
