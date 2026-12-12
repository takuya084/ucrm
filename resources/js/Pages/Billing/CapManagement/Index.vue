<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link } from '@inertiajs/vue3'
import FlashMessage from '@/Components/FlashMessage.vue'
import BillingBoardRedirect from '@/Components/BillingBoardRedirect.vue'
import { ref, computed } from 'vue'
import { router } from '@inertiajs/vue3'

const props = defineProps({
  rows:      Array,
  yearMonth: String,
  labels:    Object,
  csvGuide:  Object,
})

const selectedMonth = ref(props.yearMonth)
const fmt = (n) => (n == null ? '—' : Number(n).toLocaleString() + '円')
const fmtDate = (d) => d ? new Date(d).toLocaleDateString('ja-JP') : '—'

const STATUS_COLORS = {
  draft:     'bg-gray-100 text-gray-500',
  created:   'bg-blue-100 text-blue-700',
  sent:      'bg-amber-100 text-amber-700',
  received:  'bg-purple-100 text-purple-700',
  confirmed: 'bg-green-100 text-green-700',
}

const CONTRACT_COLORS = {
  contracted: 'text-gray-700',
  pending:    'text-amber-600',
  terminated: 'text-gray-400 line-through',
}

const filterStatus = ref('all')
const filtered = computed(() => {
  if (filterStatus.value === 'all') return props.rows
  return props.rows.filter((r) => r.status === filterStatus.value)
})


const changeMonth = () => {
  router.get(route('billing.cap-management.index'), { month: selectedMonth.value }, { preserveState: true, replace: true })
}

</script>

<template>
  <Head title="上限管理" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <div class="flex items-center justify-between">
        <h2 class="font-semibold text-xl text-gray-800">上限管理</h2>
        <Link :href="route('billing.index',{month:yearMonth})" class="px-3 py-1.5 text-xs border border-gray-300 rounded-md hover:bg-gray-50">月次請求一覧へ</Link>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <FlashMessage />

        <div class="bg-white border border-gray-200 rounded-lg p-4 flex flex-wrap gap-3 items-end">
          <div>
            <label class="block text-xs text-gray-500 mb-1">年月</label>
            <input v-model="selectedMonth" type="month" @change="changeMonth" class="border border-gray-300 rounded-md px-3 py-1.5 text-sm" />
          </div>
          <div>
            <label class="block text-xs text-gray-500 mb-1">状態</label>
            <select v-model="filterStatus" class="border border-gray-300 rounded-md px-3 py-1.5 text-sm">
              <option value="all">すべて</option>
              <option v-for="(label, key) in labels.status" :key="key" :value="key">{{ label }}</option>
            </select>
          </div>
          <a :href="route('billing.cap-management.export', { year_month: selectedMonth })"
            aria-describedby="cap-csv-guide"
            class="px-4 py-2 text-sm bg-green-500 text-white rounded-md hover:bg-green-600">
            上限管理結果票CSVを出力
          </a>
          <a :href="route('billing.cap-management.pdf-bundle', { year_month: selectedMonth })"
            class="px-4 py-2 text-sm bg-rose-500 text-white rounded-md hover:bg-rose-600">
            管理結果票PDF一括（ZIP）
          </a>
          <a :href="route('billing.cap-management.payment-list', { year_month: selectedMonth })"
            class="px-4 py-2 text-sm bg-sky-500 text-white rounded-md hover:bg-sky-600">
            利用者負担額一覧表PDF
          </a>
          <p id="cap-csv-guide" class="w-full text-sm text-slate-700">
            <span class="block">{{ csvGuide.creationType }}</span>
            <span class="block">{{ csvGuide.resubmissionCheck }}</span>
          </p>
        </div>

        <BillingBoardRedirect :month="yearMonth" task="上限管理の計算と、書類の送付・受領の記録" />

        <p class="text-sm text-gray-600">PDFを出力して相手事業所へ送付した後、<Link :href="route('billing.workflow.index',{month:yearMonth})" class="text-primary-700 underline">請求業務で書類のやり取りを記録</Link>してください。</p>

        <div class="bg-white border border-gray-200 rounded-lg overflow-x-auto">
          <div v-if="filtered.length === 0" class="py-12 text-center text-gray-400 text-sm">
            対象の利用者がいません
          </div>
          <table v-else class="w-full text-sm min-w-[1100px]">
            <thead class="bg-gray-50 text-gray-500 text-xs">
              <tr>
                <th class="px-3 py-2 text-left">利用者</th>
                <th class="px-3 py-2 text-left">契約</th>
                <th class="px-3 py-2 text-left">様式</th>
                <th class="px-3 py-2 text-left">実績確定</th>
                <th class="px-3 py-2 text-left">作成状態</th>
                <th class="px-3 py-2 text-left">関連事業所</th>
                <th class="px-3 py-2 text-left">送付</th>
                <th class="px-3 py-2 text-left">受領</th>
                <th class="px-3 py-2 text-right">管理結果額</th>
                <th class="px-3 py-2 text-left">備考</th>
                <th class="px-3 py-2 text-right">操作</th>
              </tr>
            </thead>
            <tbody class="divide-y">
              <tr v-for="row in filtered" tabindex="-1" :id="'cap-'+row.child_id" :key="row.child_id" class="hover:bg-gray-50">
                <td class="px-3 py-2">
                  <div class="font-medium text-gray-900">{{ row.child_name }}</div>
                  <div v-if="row.child_name_kana" class="text-xs text-gray-400">{{ row.child_name_kana }}</div>
                </td>
                <td :class="['px-3 py-2 text-xs', CONTRACT_COLORS[row.contract_status]]">
                  {{ labels.contractStatus[row.contract_status] }}
                </td>
                <td class="px-3 py-2 text-xs text-gray-600">{{ labels.formType[row.form_type] }}</td>
                <td class="px-3 py-2 text-xs">{{ fmtDate(row.actual_confirmed_at) }}</td>
                <td class="px-3 py-2">
                  <span :class="['text-xs px-2 py-0.5 rounded-full', STATUS_COLORS[row.status]]">
                    {{ labels.status[row.status] }}
                  </span>
                </td>
                <td class="px-3 py-2 text-xs text-gray-600">{{ row.related_count }} 事業所</td>
                <td class="px-3 py-2 text-xs">{{ fmtDate(row.sent_at) }}</td>
                <td class="px-3 py-2 text-xs">{{ fmtDate(row.received_at) }}</td>
                <td class="px-3 py-2 text-right font-semibold">{{ fmt(row.result_amount) }}</td>
                <td class="px-3 py-2 text-xs text-gray-500 max-w-[140px] truncate" :title="row.remarks">{{ row.remarks ?? '—' }}</td>
                <td class="px-3 py-2 text-right whitespace-nowrap">
                  <Link v-if="row.management_id" :href="route('billing.cap-management.show', row.management_id)"
                    class="text-xs text-primary-600 hover:underline mr-2">詳細</Link>
                  <a v-if="row.management_id" :href="route('billing.cap-management.pdf', row.management_id)"
                    class="text-xs text-rose-600 hover:underline mr-2">PDF</a>
                  <Link :href="route('billing.workflow.index',{month:yearMonth})" class="text-xs text-primary-700 underline">やり取りを記録</Link>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
