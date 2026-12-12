<script setup>
import { Link } from '@inertiajs/vue3'

defineProps({ rows: Array, yearMonth: String, childId: [Number, String], alertsOnly: Boolean })

const plans = {
  facility: '事業所送迎の予定あり', guardian: '保護者送迎の予定', none: 'この方向の予定なし',
  missing: '予約なし', unknown: '取込前', unlinked: '連携対象外', unavailable: '照合できません',
}
const actuals = { performed: '事業所送迎あり', none: '送迎なし（確認済み）', unknown: '未入力', absent: '出席実績なし', unlinked_record: '対応する利用実績なし' }
const alerts = {
  absent_conflict: '出席実績がない日に送迎の記録があります。出欠と運行記録を照合してください。',
  guardian_conflict: '保護者送迎の予定と実績が食い違っています。P-YOYAKUの予約・運行記録を確認してください。',
  operation_conflict: '運行時刻と確認済みの送迎なしが食い違っています。実際に送迎したか確認してください。',
  unconfirmed: '送迎実績が未入力です。実際に送迎したか確認して日別実績に記録してください。',
  unplanned: '送迎予定がない方向に実績があります。予定外の運行か確認してください。',
  unsupported_claim: '事業所送迎の実績と加算が一致しません。実績を確認して請求を再計算してください。',
  unmatched_usage: '加算をこの児童・利用月の実績に照合できません。請求ボードで実績と明細を確認してください。',
  transport_aggregate_mismatch: '提出明細のサービスコード・単位数・回数が日別の算定記録と一致しません。対象児童の明細を再計算してください。',
  missing_claim: '実績に対応する加算がありません。施設の算定設定と請求明細を確認してください。',
  multiple_claims: '片道に複数の加算が入っています。請求明細の内訳を確認してください。',
}
</script>

<template>
  <section id="transport-reconciliation" class="scroll-mt-24 rounded-lg border bg-white p-4 sm:p-5" aria-labelledby="transport-title">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h3 id="transport-title" class="font-semibold">送迎実績と加算の照合</h3>
      <Link :href="route('billing.daily-records.index', { month: yearMonth, child_id: childId, transport: alertsOnly ? undefined : 'alerts' })+'#transport-reconciliation'" class="text-sm text-primary-700 underline">
        {{ alertsOnly ? 'すべての照合結果を表示' : '確認が必要な片道だけ表示' }}
      </Link>
    </div>
    <p v-if="!rows.length" class="mt-3 text-sm text-gray-700">確認が必要な片道はありません。</p>
    <div v-else class="mt-3 overflow-x-auto">
      <table class="w-full text-left text-sm">
        <thead class="bg-slate-50"><tr>
          <th scope="col" class="p-2">利用日・児童</th><th scope="col" class="p-2">方向</th>
          <th scope="col" class="p-2">予約</th><th scope="col" class="p-2">運行記録・実績</th>
          <th scope="col" class="p-2">加算</th><th scope="col" class="p-2">確認事項</th>
        </tr></thead>
        <tbody class="divide-y">
          <tr v-for="row in rows" tabindex="-1" :id="'leg-'+row.child_id+'-'+(row.date||'')+'-'+row.direction" :key="`${row.child_id}:${row.date ?? row.alerts[0]}:${row.direction}`" class="align-top">
            <th scope="row" class="p-2 font-medium"><span class="whitespace-nowrap">{{ row.alerts.includes('transport_aggregate_mismatch') ? '利用月全体' : row.date ?? '利用日を特定できません' }}</span><br>{{ row.child_name ?? '児童' }}</th>
            <td class="whitespace-nowrap p-2">{{ row.direction === 'pickup' ? '迎え' : '送り' }}</td>
            <td class="p-2">{{ plans[row.plan] ?? '—' }}</td>
            <td class="p-2"><p v-if="row.recorded_at">取込時刻 {{ row.recorded_at }}</p><p>{{ actuals[row.actual] ?? '—' }}</p></td>
            <td class="whitespace-nowrap p-2">{{ row.claimed === null ? '明細未作成' : `${row.claimed}件` }}</td>
            <td class="p-2">
              <ul v-if="row.alerts.length" class="mb-2 space-y-1 text-amber-900"><li v-for="alert in row.alerts" :key="alert">{{ alerts[alert] }}</li></ul>
              <div class="flex flex-wrap gap-x-3 gap-y-1">
                <Link v-if="row.date" :href="route('usage-records.index', { date: row.date, billing_month: yearMonth })" class="text-primary-700 underline">日別実績を開く</Link>
                <Link v-else :href="route('billing.workflow.index', { month: yearMonth, child_id: row.child_id })" class="text-primary-700 underline">請求ボードを開く</Link>
                <Link v-if="row.alerts.includes('guardian_conflict') || row.alerts.includes('unplanned')" :href="route('transport.index', { date: row.date })" class="text-primary-700 underline">送迎一覧を開く</Link>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
