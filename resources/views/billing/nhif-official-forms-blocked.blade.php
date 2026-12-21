<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<title>{{ \App\Services\Billing\BillingGuide::text('official_forms_title') }}</title>
<style>
    body { font-family: sans-serif; font-size: 14px; color: #1c1917; margin: 24px; max-width: 640px; }
    .issue { border: 1px solid #fca5a5; background: #fef2f2; padding: 12px 16px; border-radius: 6px; }
</style>
</head>
<body>
    <h1 style="font-size:18px">{{ \App\Services\Billing\BillingGuide::text('official_forms_title') }}</h1>
    <p>{{ \App\Services\Billing\BillingGuide::text('official_forms_blocked') }}</p>
    <a href="{{ route('billing.workflow.index',['month'=>$forms['year_month'],'resume_stage'=>'submission']) }}">確定・提出に戻る</a>
    @if (!empty($forms['issues']))
        @include('billing.nhif-inspection-issues')
    @else
    <div class="issue">
        <strong>{{ $forms['issue']['title'] }}</strong>
        <p>{{ $forms['issue']['what'] }}</p>
        @foreach ($forms['issue']['fixes'] as $fix)
            @if (!empty($fix['href']))<p><a href="{{ $fix['href'] }}">{{ $fix['label'] }}</a></p>@endif
        @endforeach
    </div>
    @endif
</body>
</html>
