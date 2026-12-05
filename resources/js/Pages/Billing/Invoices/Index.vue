<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link } from '@inertiajs/vue3'
import FlashMessage from '@/Components/FlashMessage.vue'
import { ref } from 'vue'
import BillingBoardRedirect from '@/Components/BillingBoardRedirect.vue'
import { router } from '@inertiajs/vue3'

const props = defineProps({
  invoices:  Array,
  yearMonth: String,
  summary:   { type: Object, default: () => ({}) },
})

const selectedMonth = ref(props.yearMonth)
const fmt = (n) => Number(n).toLocaleString()

const STATUS_COLOR = {
  unpaid:  'bg-red-100 text-red-700',
  paid:    'bg-green-100 text-green-700',
  partial: 'bg-amber-100 text-amber-700',
  overdue: 'bg-red-200 text-red-800',
}
const STATUS_LABEL = { unpaid: '未入金', paid: '入金済', partial: '一部入金', overdue: '滞納' }
const METHOD_LABEL = { bank_transfer: '振込', cash: '現金', other: 'その他' }

const changeMonth = () => {
  router.get(route('billing.invoices.index'), { month: selectedMonth.value }, { preserveState: true, replace: true })
}


</script>

<template>
  <Head title="利用者請求" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <div class="flex items-center justify-between">
        <h2 class="font-semibold text-xl text-gray-800">利用者請求</h2>
        <Link :href="route('billing.index')" class="px-3 py-1.5 text-xs border border-gray-300 rounded-md hover:bg-gray-50">請求管理へ</Link>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <FlashMessage />

        <div class="bg-white border border-gray-200 rounded-lg p-4 flex flex-wrap gap-3 items-end">
          <div>
            <label class="block text-xs text-gray-500 mb-1">年月</label>
            <input v-model="selectedMonth" type="month" @change="changeMonth" class="border border-gray-300 rounded-md px-3 py-1.5 text-sm" />
          </div>
          <Link :href="route('billing.guardian-print.index', {month:selectedMonth})" class="rounded-md border border-primary-300 px-4 py-2 text-sm text-primary-800">保護者資料の印刷</Link>
        </div>

        <BillingBoardRedirect :month="yearMonth" task="保護者向け請求書の作成・配布の記録・入金の記録" />

        <!-- 回収サマリ -->
        <div v-if="invoices.length > 0" class="grid grid-cols-2 sm:grid-cols-4 gap-3">
          <div class="bg-white rounded-lg border border-gray-200 p-4 text-center">
            <div class="text-xl font-bold text-gray-800">{{ fmt(summary.total ?? 0) }}円</div>
            <div class="text-xs text-gray-500 mt-1">請求合計（{{ summary.count ?? 0 }}件）</div>
          </div>
          <div class="bg-green-50 rounded-lg shadow-sm p-4 text-center">
            <div class="text-xl font-bold text-green-700">{{ fmt(summary.paid ?? 0) }}円</div>
            <div class="text-xs text-gray-500 mt-1">入金済</div>
          </div>
          <div :class="['rounded-lg shadow-sm p-4 text-center', (summary.outstanding ?? 0) > 0 ? 'bg-red-50' : 'bg-white']">
            <div :class="['text-xl font-bold', (summary.outstanding ?? 0) > 0 ? 'text-red-600' : 'text-gray-800']">
              {{ fmt(summary.outstanding ?? 0) }}円
            </div>
            <div class="text-xs text-gray-500 mt-1">未回収</div>
          </div>
          <div class="bg-white rounded-lg border border-gray-200 p-4 text-center">
            <div :class="['text-xl font-bold', (summary.unpaid_count ?? 0) > 0 ? 'text-amber-600' : 'text-gray-800']">
              {{ summary.unpaid_count ?? 0 }}件
            </div>
            <div class="text-xs text-gray-500 mt-1">未入金・一部入金</div>
          </div>
        </div>

        <div class="bg-white border border-gray-200 rounded-lg overflow-hidden">
          <div v-if="invoices.length === 0" class="py-12 text-center text-gray-400 text-sm">
            請求書データがありません。請求ボードで確定した児童の請求書を作ると、ここに表示されます。
          </div>
          <div v-else class="workspace-table-scroll overflow-x-auto" tabindex="0" role="region" aria-label="横スクロールできる一覧"><table class="w-full text-sm">
            <thead class="bg-gray-50 text-gray-500 text-xs">
              <tr>
                <th class="px-4 py-2 text-left">児童名</th>
                <th class="px-4 py-2 text-left">保護者</th>
                <th class="px-4 py-2 text-right">合計金額</th>
                <th class="px-4 py-2 text-left">入金状態</th>
                <th class="px-4 py-2 text-left">入金日／方法</th>
                <th class="px-4 py-2 text-right">操作</th>
              </tr>
            </thead>
            <tbody class="divide-y">
              <template v-for="inv in invoices" :key="inv.id">
                <tr class="hover:bg-gray-50">
                  <td class="px-4 py-3 font-medium">{{ inv.child?.name }}</td>
                  <td class="px-4 py-3 text-xs">{{ inv.guardian?.name }}</td>
                  <td class="px-4 py-3 text-right font-semibold">{{ fmt(inv.total_amount) }}円</td>
                  <td class="px-4 py-3">
                    <span :class="['text-xs font-medium px-2 py-0.5 rounded-full', STATUS_COLOR[inv.payment_status]]">
                      {{ STATUS_LABEL[inv.payment_status] }}
                    </span>
                  </td>
                  <td class="px-4 py-3 text-xs text-gray-600">
                    <template v-if="inv.paid_at">
                      {{ inv.paid_at.slice(0, 10) }}
                      <span v-if="inv.payment_method" class="text-gray-400">／{{ METHOD_LABEL[inv.payment_method] }}</span>
                    </template>
                    <span v-else class="text-gray-300">―</span>
                  </td>
                  <td class="px-4 py-3 text-right space-x-2 whitespace-nowrap">
                    <a
                      v-if="['paid','partial'].includes(inv.payment_status) && inv.paid_at"
                      :href="route('billing.invoices.receipt-pdf', inv.id)"
                      class="text-green-600 hover:underline text-xs"
                    >領収書</a>
                    <Link :href="route('billing.invoices.show', inv.id)" class="text-primary-600 hover:underline text-xs">詳細</Link>
                    <a :href="route('billing.invoices.pdf', inv.id)" class="text-green-600 hover:underline text-xs">請求書</a>
                  </td>
                </tr>
              </template>
            </tbody>
          </table></div>
        </div>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
