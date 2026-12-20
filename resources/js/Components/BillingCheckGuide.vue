<script setup>
defineProps({stage:String})
const source = {
 actual:'原簿と日別実績の両方に同じ日があり、出欠と両時刻が合えば締めの確認へ。過不足は日別実績で直します。予定だけで出席にはできません。',
 calculation:'締めた日数と加算・減算が根拠に合えば計算へ。差があれば条件を見直します。計算後は明細を照合してから確定します。',
 cap:'自事業所が管理する場合は各事業所の利用者負担額一覧表を集計し、利用者負担上限額管理結果票を返します。他事業所が管理する場合は一覧表を送り、届いた結果票の自事業所分を確認します。',
 submission:'対象と金額を確認してから確定します。請求ファイルの作成後は、電子請求の送信控えでファイル名と送信日を照合してください。',
 acceptance:'結果票の児童と利用月が一致したら判定を記録します。返戻は理由から原請求を特定して訂正し、支払決定後の誤りは過誤申立を確認します。',
 guardian_invoice:'受付結果と明細の保護者負担額を確認します。作成だけで配布済みにせず、配布台帳と照合します。',
 guardian_payment:'入金台帳の累計と請求書を照合します。過入金や訂正があれば元の入金を残し、差額を確認します。',
 grant:'支払通知の児童別給付額と国保連請求を比較します。保護者分を含めず、差があれば調整内容を確認します。',
 proxy:'入金と通知の額が合わなければ配布を止め、給付額を照合します。配布後に台帳から実際に渡した日を記録します。',
}
</script>
<template>
 <details v-if="source[stage]" :key="stage" class="text-sm" data-testid="billing-check-guide">
  <summary class="w-fit cursor-pointer py-3 text-blue-800">確認方法を見る</summary>
  <p class="mb-3 max-w-prose border-l-2 border-blue-600 pl-3 leading-6">
   {{source[stage]}}
  </p>
 </details>
</template>
