<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<title>{{ \App\Services\Billing\BillingGuide::text('official_forms_title') }}</title>
@php
    $g = fn (string $k, array $v = []) => \App\Services\Billing\BillingGuide::text($k, $v);
    $types = ['61' => '児童発達支援', '62' => '医療型児童発達支援', '63' => '放課後等デイサービス', '64' => '保育所等訪問支援', '68' => '居宅訪問型児童発達支援'];
    $reiwa = fn (string $ym) => ['y' => (int) substr($ym, 0, 4) - 2018, 'm' => (int) substr($ym, 4, 2)];
    $ymd = fn (?string $d) => $d ? ['y' => (int) substr($d, 0, 4) - 2018, 'm' => (int) substr($d, 4, 2), 'd' => (int) substr($d, 6, 2)] : null;
    $num = fn ($v) => $v === '' || $v === null ? '' : number_format((int) $v);
    // 枠ごとに1文字ずつ記載する欄（受給者証番号・事業所番号など）
    $boxes = function ($value, int $n) {
        $chars = mb_str_split((string) $value);
        $chars = array_pad($chars, -$n, '');
        return implode('', array_map(fn ($c) => '<td class="box">'.e($c).'</td>', array_slice($chars, -$n)));
    };
    // Dompdf can size an entire table to an unbroken Japanese name before wrapping cells.
    $printName = static function ($name) use ($pdf) {
        if (!$pdf) return e((string) $name);
        preg_match_all('/\X/u', (string) $name, $glyphs);
        return implode('<br>', array_map(
            static fn ($line) => e(implode('', $line)), array_chunk($glyphs[0], 12)
        ));
    };
    $partial = !empty($forms['issues']);
    $draft = $forms['status'] === 'draft';
@endphp
<style>
@if ($pdf)
    @font-face { font-family: 'ipag'; font-weight: normal; src: url({{ resource_path('fonts/ipaexg.ttf') }}) format('truetype'); }
    @font-face { font-family: 'ipag'; font-weight: bold; src: url({{ resource_path('fonts/ipaexg.ttf') }}) format('truetype'); }
@endif
    @page { size: A4 portrait; margin: 10mm; }
    body { font-family: 'ipag', sans-serif; font-size: 9px; color: #000; margin: 0; }
    .sheet { position: relative; page-break-after: always; }
    .sheet:last-child { page-break-after: auto; }
    .form-no { font-size: 9px; }
    h1 { font-size: 15px; text-align: center; margin: 4px 0 8px; font-weight: normal; letter-spacing: 2px; }
    table { border-collapse: collapse; }
    .g td, .g th { border: 0.6px solid #000; padding: 2px 3px; font-weight: normal; }
    .box { width: 11px; text-align: center; }
    .r { text-align: right; }
    .c { text-align: center; }
    .lbl { white-space: nowrap; }
    .full { width: 100%; }
    .slash { background: linear-gradient(to top right, transparent 49%, #000 50%, transparent 51%); }
    .mark { position: absolute; top: 40%; left: 0; right: 0; text-align: center; font-size: 36px; color: rgba(200, 0, 0, .25); transform: rotate(-20deg); }
    .bar { font-family: sans-serif; font-size: 13px; padding: 10px 14px; background: #f5f5f4; border-bottom: 1px solid #ddd; margin-bottom: 12px; }
    .bar a, .bar button { margin-right: 10px; }
    .note { font-size: 7px; margin-top: 4px; }
    .rec { table-layout: fixed; }
    .rec td, .rec th { font-size: 7px; padding: 1px; text-align: center; word-wrap: break-word; }
    .rec th { font-size: 6px; }
    td { overflow-wrap: anywhere; word-wrap: break-word; }
    tr { page-break-inside: avoid; }
    .partial { color:#991b1b; font-size:12px; font-weight:normal; padding:4px; }
    @media print { .bar { display: none; } }
</style>
</head>
<body>
@unless ($pdf)
    <div class="bar">
        <a href="{{ route('billing.workflow.index',['month'=>$forms['year_month'],'resume_stage'=>'submission']) }}">確定・提出に戻る</a> ／
        <strong>{{ $g('official_forms_title') }}</strong>（{{ $forms['year_month'] }}）
        @if ($forms['status'] === 'confirmed')
            <div>{{ $g('official_forms_confirmed', ['file' => $forms['export']['file_name'], 'date' => $forms['export']['created_at']?->timezone('Asia/Tokyo')->format('Y-m-d H:i')]) }}</div>
        @else
            <div>{{ $g('official_forms_draft') }}</div>
        @endif
        <div>{{ $g('official_forms_names') }}</div>
        @if ($partial)
            <div class="partial" role="alert">一部のみ表示・提出不可　確認可能 {{ count($forms['statements']) }}名 ／ 未表示 {{ count($forms['issues']) }}名。市町村別の合計は表示しません。</div>
            @include('billing.nhif-inspection-issues')
        @endif
        <button type="button"  onclick="window.print()">{{ $g('official_forms_print') }}</button>
        <a href="{{ $pdfUrl }}">{{ $g('official_forms_pdf') }}</a>
    </div>
@endunless

{{-- 様式第一 障害児通所給付費・入所給付費等請求書 --}}
@foreach ($forms['invoices'] as $inv)
    @php $ym = $reiwa($inv['service_ym']); @endphp
    <div class="sheet">
        @if ($partial)<div class="partial">一部のみ・未完成の確認用（提出不可）</div>@endif
        @if ($draft)<div class="mark">{{ $g('official_forms_draft_mark') }}</div>@endif
        <div class="form-no">（様式第一）</div>
        <h1>障害児通所給付費・入所給付費等請求書</h1>
        <table class="full"><tr>
            <td style="width:48%; vertical-align:top">
                <div style="text-align:right">令和　　年　　月　　日</div>
                <div style="margin-top:6px">（　請　求　先　）</div>
                <div style="margin:14px 0 0 10px">市町村番号 {{ $inv['municipality'] }}</div>
                <div style="text-align:right; margin-top:14px">殿</div>
                <div style="margin-top:24px">下記のとおり請求します。</div>
            </td>
            <td style="width:52%; vertical-align:top">
                <table class="g full">
                    <tr><td rowspan="5" class="c" style="width:14px">請<br>求<br>事<br>業<br>者</td><td class="lbl c">指定事業所番号</td><td><table><tr>{!! $boxes($forms['facility']['code'], 10) !!}</tr></table></td></tr>
                    <tr><td class="lbl c">住　所<br>（所在地）</td><td style="height:34px">{{ $forms['facility']['address'] }}</td></tr>
                    <tr><td class="lbl c">電話番号</td><td>{{ $forms['facility']['tel'] }}</td></tr>
                    <tr><td class="lbl c">名　称</td><td style="height:26px">{!! $printName($forms['facility']['name']) !!}</td></tr>
                    <tr><td class="lbl c">職・氏名</td><td style="height:18px"></td></tr>
                </table>
            </td>
        </tr></table>
        <table class="g" style="margin-top:8px"><tr><td>令和</td><td class="box">{{ $ym['y'] }}</td><td>年</td><td class="box">{{ $ym['m'] }}</td><td>月分</td></tr></table>
        <table class="g" style="margin-top:6px"><tr><td class="lbl">請求金額</td><td class="r" style="width:160px">{{ $num($inv['amount']) }} 円</td></tr></table>
        <table class="g full" style="margin-top:6px">
            <tr><th colspan="2">区　　分</th><th>件数</th><th>単位数</th><th>費用合計</th><th>給付費<br>請求額</th><th>利用者<br>負担額</th><th>自治体<br>助成額</th></tr>
            @for ($i = 0; $i < 3; $i++)
                @php $l = $inv['lines'][$i] ?? null; @endphp
                <tr>
                    @if ($i === 0)<td rowspan="3" class="c" style="width:22px">障害児<br>通所<br>給付費</td>@endif
                    <td style="height:18px">{{ $l ? ($types[$l['type']] ?? $l['type']) : '' }}</td>
                    <td class="r">{{ $l ? $num($l['count']) : '' }}</td><td class="r">{{ $l ? $num($l['units']) : '' }}</td><td class="r">{{ $l ? $num($l['total']) : '' }}</td>
                    <td class="r">{{ $l ? $num($l['benefit']) : '' }}</td><td class="r">{{ $l ? $num($l['copayment']) : '' }}</td><td class="r">{{ $l && $l['subsidy'] ? $num($l['subsidy']) : '' }}</td>
                </tr>
            @endfor
            @for ($i = 0; $i < 2; $i++)
                <tr>@if ($i === 0)<td rowspan="2" class="c">障害児<br>入所<br>給付費</td>@endif<td style="height:18px"></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
            @foreach ([['小　　計', $inv['subtotal']], ['特定入所障害児食費等給付費', null], ['合　　計', $inv['grand']]] as [$label, $t])
                <tr>
                    <td colspan="2" class="c" style="height:18px">{{ $label }}</td>
                    <td class="r">{{ $t ? $num($t['count']) : '' }}</td>
                    <td class="r {{ $t ? '' : 'slash' }}">{{ $t ? $num($t['units']) : '' }}</td>
                    <td class="r">{{ $t ? $num($t['total']) : '' }}</td>
                    <td class="r">{{ $t ? $num($t['benefit']) : '' }}</td>
                    <td class="r {{ $t ? '' : 'slash' }}">{{ $t ? $num($t['copayment']) : '' }}</td>
                    <td class="r">{{ $t && $t['subsidy'] ? $num($t['subsidy']) : '' }}</td>
                </tr>
            @endforeach
        </table>
    </div>
@endforeach

{{-- 様式第二 障害児通所給付費・入所給付費等明細書 --}}
@foreach ($forms['statements'] as $st)
    @php $ym = $reiwa($st['service_ym']); @endphp
    <div class="sheet">
        @if ($partial)<div class="partial">一部のみ・未完成の確認用（提出不可）</div>@endif
        @if ($draft)<div class="mark">{{ $g('official_forms_draft_mark') }}</div>@endif
        <div class="form-no">（様式第二）</div>
        <h1>障害児通所給付費・入所給付費等明細書</h1>
        <table class="full"><tr>
            <td style="vertical-align:top">
                <table class="g"><tr><td class="lbl">都道府県等番号</td>{!! $boxes($st['municipality'], 6) !!}</tr><tr><td class="lbl">助成自治体番号</td>{!! $boxes('', 6) !!}</tr></table>
            </td>
            <td style="vertical-align:top; text-align:right">
                <table class="g" style="margin-left:auto"><tr><td>令和</td><td class="box">{{ $ym['y'] }}</td><td>年</td><td class="box">{{ $ym['m'] }}</td><td>月分</td></tr></table>
            </td>
        </tr></table>
        <table class="full" style="margin-top:6px"><tr>
            <td style="width:50%; vertical-align:top">
                <table class="g full">
                    <tr><td class="lbl">受給者証番号</td><td><table><tr>{!! $boxes($st['certificate'], 10) !!}</tr></table></td></tr>
                    <tr><td class="lbl">給付決定保護者<br>氏　　　　　名</td><td>{!! $printName($st['people']['guardian']) !!}</td></tr>
                    <tr><td class="lbl">給付決定に係る<br>障害児氏名</td><td>{!! $printName($st['people']['child']) !!}</td></tr>
                </table>
            </td>
            <td style="width:50%; vertical-align:top">
                <table class="g full">
                    <tr><td rowspan="3" class="c" style="width:12px">請<br>求<br>事<br>業<br>者</td><td class="lbl">指定事業所番号</td><td><table><tr>{!! $boxes($forms['facility']['code'], 10) !!}</tr></table></td></tr>
                    <tr><td class="lbl">事業者及び<br>その事業所<br>の名称</td><td>{!! $printName($forms['facility']['name']) !!}</td></tr>
                    <tr><td class="lbl">地域区分</td><td>{{ $st['area'] }}</td></tr>
                </table>
            </td>
        </tr></table>
        <table class="g" style="margin-top:6px"><tr><td class="lbl">利用者負担上限月額　①</td><td class="r" style="width:60px">{{ $num($st['cap']) }}</td></tr></table>
        <table class="g full" style="margin-top:4px">
            <tr><td rowspan="2" class="lbl c">利用者負担上限額<br>管理事業所</td><td class="lbl">指定事業所番号</td><td>{{ $st['cap_facility'] }}</td><td class="lbl">管理結果</td><td class="c">{{ $st['cap_result'] }}</td><td class="lbl">管理結果額</td><td class="r">{{ $num($st['cap_amount']) }}</td></tr>
            <tr><td class="lbl">事業所名称</td><td colspan="5"></td></tr>
        </table>
        <table class="g full" style="margin-top:4px">
            @foreach (array_pad($st['days'], 2, null) as $d)
                @php $s = $ymd($d['start'] ?? null); $e = $ymd($d['end'] ?? null); @endphp
                <tr>
                    @if ($loop->first)<td rowspan="2" class="lbl c">サービス<br>種別</td>@endif
                    <td class="c">{{ $d['type'] ?? '' }}</td>
                    <td class="lbl">開始年月日</td><td>令和 {{ $s['y'] ?? '　' }} 年 {{ $s['m'] ?? '　' }} 月 {{ $s['d'] ?? '　' }} 日</td>
                    <td class="lbl">終了年月日</td><td>令和 {{ $e['y'] ?? '　' }} 年 {{ $e['m'] ?? '　' }} 月 {{ $e['d'] ?? '　' }} 日</td>
                    <td class="lbl">利用日数</td><td class="r">{{ $d['days'] ?? '' }}</td><td class="lbl">入院日数</td><td></td>
                </tr>
            @endforeach
        </table>
        <table class="g full" style="margin-top:4px">
            <tr><td rowspan="{{ max(count($st['lines']), 10) + 1 }}" class="c" style="width:12px">給<br>付<br>費<br>明<br>細<br>欄</td><th>サービス内容</th><th>サービスコード</th><th>単位数</th><th>回数</th><th>サービス単位数</th><th>摘要</th></tr>
            @foreach (array_pad($st['lines'], 10, null) as $l)
                <tr><td style="height:13px">{{ $l['name'] ?? '' }}</td><td class="c">{{ $l['code'] ?? '' }}</td><td class="r">{{ $l ? $num($l['units']) : '' }}</td><td class="r">{{ $l ? $num($l['count']) : '' }}</td><td class="r">{{ $l ? $num($l['total']) : '' }}</td><td></td></tr>
            @endforeach
        </table>
        @php
            $sums = array_pad($st['sums'], 4, null);
            $rows = [
                ['サービス種類コード', 'type', false], ['サービス利用日数', 'days', false], ['給付単位数', 'units', true], ['単位数単価', 'price', false],
                ['総費用額', 'total', true], ['1割相当額', 'tenth', true], ['利用者負担額②', 'copayment', true], ['上限月額調整（①②の内少ない数）', 'cap_adjusted', true],
                ['調整後利用者負担額', 'adjusted', true], ['上限額管理後利用者負担額', 'cap_result', true], ['決定利用者負担額', 'decided', true],
                ['請求額　給付費', 'benefit', true], ['自治体助成分請求額', 'subsidy', true],
            ];
            // 合計欄: 各列がすべて空欄なら空欄のまま
            $totalOf = fn ($key) => collect($st['sums'])->every(fn ($s) => ($s[$key] ?? '') === '') ? '' : array_sum(array_map(fn ($s) => (int) ($s[$key] ?? 0), $st['sums']));
        @endphp
        <table class="g full" style="margin-top:4px">
            @foreach ($rows as [$label, $key, $money])
                <tr>
                    @if ($loop->first)<td rowspan="{{ count($rows) }}" class="c" style="width:12px">請<br>求<br>額<br>集<br>計<br>欄</td>@endif
                    <td class="lbl">{{ $label }}</td>
                    @foreach ($sums as $s)
                        <td class="r" style="width:16%">{{ $s === null ? '' : ($money ? $num($s[$key]) : $s[$key]) }}{{ $s !== null && $key === 'price' ? ' 円/単位' : '' }}{{ $s !== null && $key === 'days' ? ' 日' : '' }}</td>
                    @endforeach
                    <td class="r {{ in_array($key, ['type', 'days', 'price', 'tenth', 'copayment'], true) ? 'slash' : '' }}" style="width:14%">{{ in_array($key, ['type', 'days', 'price', 'tenth', 'copayment'], true) ? '' : $num($totalOf($key)) }}</td>
                </tr>
            @endforeach
        </table>
        <table class="g" style="margin-top:4px"><tr><td rowspan="2" class="lbl c">特定入所障害児<br>食費等給付費</td><td>算定日額</td><td>日数</td><td>給付費請求額</td><td>実費算定額</td></tr><tr><td style="height:14px"></td><td></td><td></td><td></td></tr></table>
        <table class="full note"><tr><td>注．当該給付決定に係る障害児が児童福祉法施行令（昭和23年政令第74号）第24条第３号に定める無償化対象通所児童又は同令第27条の2第3号に定める無償化対象入所児童である場合は、「利用者負担上限月額①」欄は空白のままとする。</td></tr></table>
    </div>
@endforeach

{{-- 様式3 児童発達支援提供実績記録票／様式5 放課後等デイサービス提供実績記録票 --}}
@foreach ($forms['records'] as $rec)
    @php
        $ym = $reiwa($rec['service_ym']);
        $houday = $rec['form'] === '0501';
        $labels = [
            'family' => '家族支援加算', 'medical' => '医療連携体制加算', 'extension' => '延長支援加算', 'intensive' => '集中的支援加算',
            'professional' => '専門的支援加算（支援実施時）', 'commute' => '通所自立支援加算', 'meal' => '食事提供加算', 'bathing' => '入浴支援加算',
            'parenting' => '子育てサポート加算', 'independence' => '自立サポート加算',
        ];
        $cols = array_keys(array_filter(\App\Services\Billing\Nhif\OfficialForms::RECORD_COLUMNS, fn ($c) => in_array($rec['form'], $c[1], true)));
        $count = fn ($key) => count(array_filter($rec['days'], fn ($d) => ($d['items'][$key] ?? '') !== ''));
    @endphp
    <div class="sheet">
        @if ($partial)<div class="partial">一部のみ・未完成の確認用（提出不可）</div>@endif
        @if ($draft)<div class="mark">{{ $g('official_forms_draft_mark') }}</div>@endif
        <div class="form-no" style="text-align:right">{{ $houday ? '（様式5）' : '（様式3）' }}</div>
        <table class="full"><tr>
            <td>令和 {{ $ym['y'] }} 年 {{ $ym['m'] }} 月分</td>
            <td><h1>{{ $houday ? '放課後等デイサービス提供実績記録票' : '児童発達支援提供実績記録票' }}</h1></td>
        </tr></table>
        <table class="g full">
            <tr><td class="lbl">受給者証<br>番　　号</td><td><table><tr>{!! $boxes($rec['certificate'], 10) !!}</tr></table></td><td class="lbl">給付決定保護者氏名<br>（障害児氏名）</td><td>{!! $printName($rec['people']['guardian']) !!}<br>（{!! $printName($rec['people']['child']) !!}）</td><td class="lbl">事業所番号</td><td><table><tr>{!! $boxes($forms['facility']['code'], 10) !!}</tr></table></td></tr>
            <tr><td class="lbl">契約支給量</td><td colspan="3"></td><td class="lbl">事業者及び<br>その事業所</td><td>{!! $printName($forms['facility']['name']) !!}</td></tr>
        </table>
        <table class="g full rec" style="margin-top:4px">
            <tr>
                <th rowspan="2" style="width:3%">日<br>付</th><th rowspan="2" style="width:3%">曜<br>日</th><th rowspan="2" style="width:6%">サービス提供<br>の状況</th>
                @if ($houday)<th rowspan="2" style="width:4%">提供<br>形態</th>@endif
                <th rowspan="2" style="width:6%">開始<br>時間</th><th rowspan="2" style="width:6%">終了<br>時間</th><th rowspan="2" style="width:5%">算定<br>時間数</th><th colspan="2" style="width:7%">送迎加算</th>
                @foreach ($cols as $c)<th rowspan="2">{{ $labels[$c] }}</th>@endforeach
                <th rowspan="2" style="width:7%">保護者等<br>確認欄</th><th rowspan="2" style="width:9%">備考</th>
            </tr>
            <tr><th>往</th><th>復</th></tr>
            @foreach ($rec['days'] as $d)
                <tr>
                    <td class="c">{{ $d['day'] }}</td><td class="c">{{ $d['weekday'] }}</td><td class="c">{{ $d['status'] === 'absent' ? '欠席' : '' }}</td>
                    @if ($houday)<td class="c">{{ $d['form'] }}</td>@endif
                    <td class="c">{{ $d['start'] }}</td><td class="c">{{ $d['end'] }}</td><td class="c">{{ $d['hours'] }}</td>
                    <td class="c">{{ $d['pickup'] }}</td><td class="c">{{ $d['dropoff'] }}</td>
                    @foreach ($cols as $c)<td class="c">{{ $d['items'][$c] }}</td>@endforeach
                    <td></td><td></td>
                </tr>
            @endforeach
            <tr>
                <td colspan="{{ $houday ? 6 : 5 }}" class="c">合計</td>
                <td class="c">{{ $rec['total_hours'] }}</td>
                <td colspan="2" class="c">{{ $rec['transport'] !== '' ? $rec['transport'].'回' : '' }}</td>
                @foreach ($cols as $c)<td class="c">{{ $count($c) ? $count($c).'回' : '' }}</td>@endforeach
                <td class="slash"></td><td></td>
            </tr>
        </table>
        <table class="g" style="margin-top:4px">
            <tr><td>保育・教育等移行支援加算</td><td>移行日</td><td style="width:90px"></td><td>移行後算定日</td><td style="width:90px"></td></tr>
            <tr><td>集中的支援加算</td><td>支援開始日</td><td></td><td colspan="2" class="slash"></td></tr>
        </table>
    </div>
@endforeach

{{-- 様式第18号 利用者負担上限額管理結果票 --}}
@foreach ($forms['caps'] as $cap)
    @php $ym = $reiwa($cap['service_ym']); @endphp
    <div class="sheet">
        @if ($partial)<div class="partial">一部のみ・未完成の確認用（提出不可）</div>@endif
        @if ($draft)<div class="mark">{{ $g('official_forms_draft_mark') }}</div>@endif
        <div class="form-no">（様式第18号）</div>
        <h1>利用者負担上限額管理結果票</h1>
        <table class="g" style="margin-left:auto"><tr><td>令和</td><td class="box">{{ $ym['y'] }}</td><td>年</td><td class="box">{{ $ym['m'] }}</td><td>月分</td></tr></table>
        <table class="full" style="margin-top:6px"><tr>
            <td style="width:50%; vertical-align:top">
                <table class="g full">
                    <tr><td class="lbl">市町村番号</td><td><table><tr>{!! $boxes($cap['municipality'], 6) !!}</tr></table></td></tr>
                    <tr><td class="lbl">受給者証番号</td><td><table><tr>{!! $boxes($cap['certificate'], 10) !!}</tr></table></td></tr>
                    <tr><td class="lbl">支給決定障害者等<br>氏名</td><td>{!! $printName($cap['people']['guardian']) !!}</td></tr>
                    <tr><td class="lbl">支給決定に係る<br>障害児氏名</td><td>{!! $printName($cap['people']['child']) !!}</td></tr>
                </table>
            </td>
            <td style="width:50%; vertical-align:top">
                <table class="g full">
                    <tr><td rowspan="2" class="c" style="width:12px">管<br>理<br>事<br>業<br>者</td><td class="lbl">指定事業所番号</td><td><table><tr>{!! $boxes($forms['facility']['code'], 10) !!}</tr></table></td></tr>
                    <tr><td class="lbl">事業所及び<br>その事業所<br>の名称</td><td>{!! $printName($forms['facility']['name']) !!}</td></tr>
                </table>
            </td>
        </tr></table>
        <table class="g full" style="margin-top:6px"><tr><td class="lbl">利用者負担上限月額</td><td class="r" style="width:120px">{{ $num($cap['cap']) }} 円</td><td style="border:none"></td></tr></table>
        <table class="g full" style="margin-top:6px">
            <tr><td rowspan="3" class="lbl c">利用者負担上限額<br>管理結果</td><td class="c" rowspan="3" style="width:24px; font-size:14px">{{ $cap['result'] }}</td><td>1　管理事業所で利用者負担額を充当したため、他事業所の利用者負担は発生しない。</td></tr>
            <tr><td>2　利用者負担額の合算額が、負担上限月額以下のため、調整事務は行わない。</td></tr>
            <tr><td>3　利用者負担額の合算額が、負担上限月額を超過するため、下記のとおり調整した。</td></tr>
        </table>
        @foreach (array_chunk(array_pad($cap['lines'], max(8, (int) ceil(count($cap['lines']) / 4) * 4), null), 4) as $block)
            <table class="g full" style="margin-top:6px">
                <tr><td rowspan="6" class="c" style="width:12px">利<br>用<br>者<br>負<br>担<br>額<br>集<br>計<br>・<br>調<br>整<br>欄</td><td class="lbl">項番</td>
                    @foreach ($block as $i => $l)<td class="c">{{ $loop->parent->index * 4 + $i + 1 }}</td>@endforeach</tr>
                @foreach ([['事業所番号', 'facility', false], ['事業所名称', 'name', false], ['総費用額', 'total', true], ['利用者負担額', 'copayment', true], ['管理結果後利用者負担額', 'adjusted', true]] as [$label, $key, $money])
                    <tr><td class="lbl">{{ $label }}</td>
                        @foreach ($block as $l)<td class="{{ $money ? 'r' : 'c' }}" style="width:20%; height:14px">{{ $l === null ? '' : ($money ? $num($l[$key]) : $l[$key]) }}</td>@endforeach
                    </tr>
                @endforeach
            </table>
        @endforeach
        <table class="g full" style="margin-top:4px">
            <tr><td class="lbl c">合計</td><td class="lbl">総費用額</td><td class="r">{{ $num($cap['total']) }}</td><td class="lbl">利用者負担額</td><td class="r">{{ $num($cap['copayment']) }}</td><td class="lbl">管理結果後利用者負担額</td><td class="r">{{ $num($cap['adjusted']) }}</td></tr>
        </table>
    </div>
@endforeach
</body>
</html>
