<!DOCTYPE html><html lang="ja"><head><meta charset="utf-8"><style>
@font-face {font-family:ipa;src:url({{ resource_path('fonts/ipaexg.ttf') }}) format('truetype');font-weight:normal;}
@font-face {font-family:ipa;src:url({{ resource_path('fonts/ipaexg.ttf') }}) format('truetype');font-weight:bold;}
body{font-family:ipa,sans-serif;font-size:11px;line-height:1.7;padding:20px;color:#222}h1{text-align:center;font-size:20px}table{border-collapse:collapse;width:100%;margin-top:20px}td,th{border:1px solid #bbb;padding:9px;text-align:left}.note{margin-top:25px;white-space:pre-wrap}
</style></head><body>
<h1>{{ $copy['correction_doc_title'] }}</h1>
@if($correction['cancelled'])<p>{{ $copy['correction_doc_cancelled'] }}</p>@endif
<p>{{ $monthLabel }}<br>{{ $invoice->guardian?->name }}<br>{{ $invoice->child?->name }}<br>{{ $invoice->facility?->name }}</p>
<table><tr><th>{{ $copy['correction_original_copayment'] }}</th><td>{{ number_format($invoice->copayment_amount) }}{{ $copy['ui_08002c6675'] }}</td></tr>
<tr><th>{{ $copy['correction_after'] }}</th><td>{{ number_format($correction['after']) }}{{ $copy['ui_08002c6675'] }}</td></tr>
<tr><th>{{ $copy['correction_other'] }}</th><td>{{ number_format($invoice->other_charges) }}{{ $copy['ui_08002c6675'] }}</td></tr>
<tr><th>{{ $copy['correction_total'] }}</th><td>{{ number_format($correction['total']) }}{{ $copy['ui_08002c6675'] }}</td></tr>
<tr><th>{{ $copy['correction_paid'] }}</th><td>{{ number_format($correction['paid']) }}{{ $copy['ui_08002c6675'] }}</td></tr>
<tr><th>{{ $copy[$correction['balance']>0?'correction_due':($correction['balance']<0?'correction_refund_due':'correction_balanced')] }}</th><td>{{ number_format(abs($correction['balance'])) }}{{ $copy['ui_08002c6675'] }}</td></tr></table>
<p class="note">{{ $copy['correction_doc_note'] }}</p>
</body></html>
