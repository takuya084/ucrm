<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;
use Tightenco\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return string|null
     */
    public function version(Request $request)
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    /**
     * Inertia JSON応答にキャッシュ無効化ヘッダーを付与。
     * ブラウザが古いJSONを再利用して画面が古い状態に戻る問題を防ぐ。
     */
    public function handle($request, \Closure $next)
    {
        // A practice command must never be handled by a normal web action.
        abort_if($request->headers->has('X-Ucrm-Practice') && !$request->routeIs('practice.lab'), 403);

        if ($request->user()?->staff && $request->routeIs('billing.*')) {
            $period=$request->route('billingPeriod');
            $detail=$request->route('billingDetail');if($detail instanceof \App\Models\BillingDetail)$period=$detail->billingPeriod;
            $invoice=$request->route('guardianInvoice');if($invoice instanceof \App\Models\GuardianInvoice&&$invoice->facility_id===$request->user()->staff->facility_id)\App\Services\Billing\BillingMonth::remember($request,$invoice->year_month);
            if ($period instanceof \App\Models\BillingPeriod && $period->facility_id===$request->user()->staff->facility_id) {
                \App\Services\Billing\BillingMonth::remember($request,$period->year_month);
            } elseif ($request->has('month')) \App\Services\Billing\BillingMonth::resolve($request);
        }
        $response = parent::handle($request, $next);

        if ($request->header('X-Inertia')) {
            $response->headers->set('Cache-Control', 'no-store, max-age=0');
        }

        return $response;
    }

    public function share(Request $request)
    {
        return array_merge(parent::share($request), [
            'auth' => [
                'user' => $request->user(),
                'facility' => fn () => $request->user()?->staff?->facility?->only(['id', 'name']),
                'staff_role' => fn () => $request->user()?->staff?->role,
            ],
            'billingIssue'=>function()use($request){$issue=$request->session()->get('billing_issue');return is_array($issue)?\App\Services\Billing\IssueCatalog::describe($issue['code'],$issue['values'],['month'=>$request->session()->get('billing_work_month.'.$request->user()?->staff?->facility_id)]):null;},
            'billingMonthLabel'=>function()use($request){$month=$request->session()->get('billing_work_month.'.$request->user()?->staff?->facility_id);return $month?\App\Services\Billing\BillingMonth::label($month):null;},
            'billingMonth' => fn () => $request->session()->get('billing_work_month.'.$request->user()?->staff?->facility_id),
            'ziggy' => function () use ($request) {
                return array_merge((new Ziggy)->toArray(), [
                    'location' => $request->url(),
                ]);
            },
            'flash' => [
                'message'             => fn() => $request->session()->get('message'),
                'status'              => fn() => $request->session()->get('status'),
                'import_errors'       => fn() => $request->session()->get('import_errors'),
                'yoyaku_link_results' => fn() => $request->session()->get('yoyaku_link_results'),
            ]
        ]);
    }
}
