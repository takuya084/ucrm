<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link } from '@inertiajs/vue3'

const props = defineProps({ detail: Object })
const fmt = (n) => Number(n).toLocaleString()
</script>

<template>
  <Head :title="`明細詳細 - ${detail.child?.name}`" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="font-semibold text-xl text-gray-800">{{ detail.child?.name }} - 請求明細</h2>
        <div class="flex flex-wrap items-center gap-2">
          <Link v-if="['submitted', 'completed'].includes(detail.billing_period?.status)"
            :href="route('billing.error-claims.create', detail.id)"
            class="px-3 py-1.5 text-xs border border-gray-300 rounded-md hover:bg-gray-50">過誤申立を作成</Link>
          <a v-if="['confirmed','submitted','completed'].includes(detail.billing_period?.status)"
            :href="route('billing.details.proxy-receipt-pdf', detail.id)"
            class="px-3 py-1.5 text-xs bg-green-600 text-white rounded-md hover:bg-green-700">
            代理受領額通知書PDF
          </a>
          <Link :href="route('billing.workflow.index', { month: detail.billing_period.year_month, child_id: detail.child_id })"
            class="px-3 py-1.5 text-xs text-blue-800 underline">この児童の請求ボードに戻る</Link>
          <Link :href="route('billing.show', detail.billing_period_id) + '#billing-details'" class="px-3 py-1.5 text-xs border border-gray-300 rounded-md hover:bg-gray-50">月次請求の明細一覧へ</Link>
        </div>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <!-- 概要 -->
        <div class="bg-white border border-gray-200 rounded-lg p-5">
          <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
            <div><span class="text-xs text-gray-500 block">種別</span>{{ detail.service_type === 'houday' ? '放課後等デイサービス' : '児童発達支援' }}</div>
            <div><span class="text-xs text-gray-500 block">利用日数</span>{{ detail.total_days }}日</div>
            <div><span class="text-xs text-gray-500 block">合計単位数</span>{{ fmt(detail.total_units) }}</div>
            <div><span class="text-xs text-gray-500 block">単位単価</span>{{ detail.unit_price_yen }}円</div>
            <div><span class="text-xs text-gray-500 block">費用合計</span><span class="font-bold">{{ fmt(detail.total_amount) }}円</span></div>
            <div><span class="text-xs text-gray-500 block">給付費</span>{{ fmt(detail.insurance_amount) }}円</div>
            <div><span class="text-xs text-gray-500 block">上限管理前の利用者負担額</span>{{ fmt(detail.copayment_amount) }}円</div>
            <div><span class="text-xs text-gray-500 block">上限適用後の利用者負担額</span><span class="font-bold text-red-600">{{ fmt(detail.copayment_cap_applied) }}円</span></div>
          </div>
        </div>

        <!-- 手動調整の記録 -->
        <div v-if="detail.adjustment_note" class="bg-white border border-gray-200 rounded-lg p-5 border-l-4 border-amber-400">
          <h3 class="text-sm font-semibold text-gray-700 mb-1">手動調整あり</h3>
          <p class="text-sm text-gray-800 whitespace-pre-wrap">{{ detail.adjustment_note }}</p>
          <p class="text-xs text-gray-400 mt-2">
            {{ detail.adjusted_by_user?.name ?? '—' }}／{{ detail.adjusted_at ? new Date(detail.adjusted_at).toLocaleString('ja-JP') : '' }}
          </p>
        </div>

        <!-- サービスコード別内訳 -->
        <div class="bg-white border border-gray-200 rounded-lg overflow-hidden">
          <div class="px-5 py-3 border-b bg-gray-50">
            <h3 class="text-sm font-semibold text-gray-700">サービスコード別内訳</h3>
          </div>
          <div class="workspace-table-scroll overflow-x-auto" tabindex="0" role="region" aria-label="横スクロールできる一覧"><table class="w-full text-sm">
            <thead class="bg-gray-50 text-gray-500 text-xs">
              <tr>
                <th class="px-4 py-2 text-left">コード</th>
                <th class="px-4 py-2 text-left">サービス名</th>
                <th class="px-4 py-2 text-right">回数</th>
                <th class="px-4 py-2 text-right">単位/回</th>
                <th class="px-4 py-2 text-right">合計単位</th>
              </tr>
            </thead>
            <tbody class="divide-y">
              <tr v-for="line in detail.billing_detail_lines" :key="line.id" class="hover:bg-gray-50">
                <td class="px-4 py-2 font-mono text-xs">{{ line.service_code }}</td>
                <td class="px-4 py-2">{{ line.service_name }}</td>
                <td class="px-4 py-2 text-right">{{ line.count }}</td>
                <td class="px-4 py-2 text-right">{{ fmt(line.units_per_count) }}</td>
                <td class="px-4 py-2 text-right font-medium">{{ fmt(line.total_units) }}</td>
              </tr>
            </tbody>
          </table></div>
        </div>

        <!-- 日別サービス実績 -->
        <div class="bg-white border border-gray-200 rounded-lg overflow-hidden">
          <div class="px-5 py-3 border-b bg-gray-50">
            <h3 class="text-sm font-semibold text-gray-700">日別サービス実績</h3>
          </div>
          <div class="workspace-table-scroll overflow-x-auto" tabindex="0" role="region" aria-label="横スクロールできる一覧"><table class="w-full text-sm">
            <thead class="bg-gray-50 text-gray-500 text-xs">
              <tr>
                <th class="px-4 py-2 text-left">日付</th>
                <th class="px-4 py-2 text-left">コード</th>
                <th class="px-4 py-2 text-right">単位数</th>
                <th class="px-4 py-2 text-center">送迎(迎)</th>
                <th class="px-4 py-2 text-center">送迎(送)</th>
                <th class="px-4 py-2 text-center">延長</th>
              </tr>
            </thead>
            <tbody class="divide-y">
              <tr v-for="dsr in detail.daily_service_records" :key="dsr.id" class="hover:bg-gray-50">
                <td class="px-4 py-2 text-xs">{{ dsr.usage_record?.date?.slice(0, 10) }}</td>
                <td class="px-4 py-2 font-mono text-xs">{{ dsr.service_code }}</td>
                <td class="px-4 py-2 text-right">{{ dsr.units }}</td>
                <td class="px-4 py-2 text-center">{{ dsr.is_pickup ? '○' : '' }}</td>
                <td class="px-4 py-2 text-center">{{ dsr.is_dropoff ? '○' : '' }}</td>
                <td class="px-4 py-2 text-center">{{ dsr.is_extension ? '○' : '' }}</td>
              </tr>
            </tbody>
          </table></div>
        </div>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
