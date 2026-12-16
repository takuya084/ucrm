<script setup>
import {columns} from '@/billing/stageSheet.mjs'
defineProps({stage:String})
const source = {
 actual:'日別の出欠・来所・退所を同じ日の原簿と比べます。予定だけで出席を決めず、差があれば締める前に日別実績を確認します。',
 calculation:'締めた日数、加算・減算の根拠と計算条件を照合します。計算後も明細の確認と確定が必要です。',
 cap:'管理事業所を確認し、他社の一覧表と管理結果票を区別します。回答待ちの額は確定せず、自事業所の行を照合します。',
 submission:'総合チェック後に対象と金額を確認します。ZIP作成後も送信控えとファイル名・送信日の照合が必要です。',
 acceptance:'受付結果票の判定と理由を確認します。送信と受付を分け、返戻と支払決定後の過誤は別の欄で扱います。',
 guardian_invoice:'受付結果と明細の保護者負担額を確認します。作成だけで配布済みにせず、配布台帳と照合します。',
 guardian_payment:'入金台帳の累計と請求書を照合します。過入金や訂正があれば元の入金を残し、差額を確認します。',
 grant:'支払通知の児童別給付額と国保連請求を比較します。保護者分を含めず、差があれば調整内容を確認します。',
 proxy:'入金額と通知額を比べます。入金日と実際に渡した日を区別し、配布台帳から記録します。',
}
</script>
<template>
 <details v-if="source[stage]" :key="stage" class="text-sm" data-testid="billing-check-guide">
  <summary class="w-fit cursor-pointer py-3 text-blue-800">確認方法を見る</summary>
  <p class="mb-3 max-w-prose border-l-2 border-blue-600 pl-3 leading-6">
   <strong class="block">{{columns[stage].join(' ／ ')}}</strong>{{source[stage]}}
  </p>
 </details>
</template>
