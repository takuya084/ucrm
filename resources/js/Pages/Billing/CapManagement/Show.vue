<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link } from '@inertiajs/vue3'
import FlashMessage from '@/Components/FlashMessage.vue'
import BillingBoardRedirect from '@/Components/BillingBoardRedirect.vue'
import { router } from '@inertiajs/vue3'
import { reactive } from 'vue'

const props = defineProps({
  management: Object,
  labels:     Object,
  unrecordedDetailIds: Array,
})
const fmt = (n) => Number(n ?? 0).toLocaleString()
const fmtDate = (d) => d ? new Date(d).toLocaleString('ja-JP') : '—'

const EXTERNAL_TYPE = 'App\\Models\\ExternalFacility'
const isExternal = (d) => d.billable_facility_type === EXTERNAL_TYPE
const isUnrecorded = (d) => props.unrecordedDetailIds.includes(d.id)

const attrs = reactive({
  form_type:       props.management.form_type ?? 'paper',
  contract_status: props.management.contract_status ?? 'contracted',
  remarks:         props.management.remarks ?? '',
})
const saveAttrs = () => {
  router.patch(route('billing.cap-management.attributes', props.management.id), attrs)
}

</script>

<template>
  <Head :title="`上限管理 - ${management.child?.name}`" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <div class="flex items-center justify-between">
        <h2 class="font-semibold text-xl text-gray-800">{{ management.child?.name }} - 上限管理詳細</h2>
        <div class="flex gap-2">
          <a :href="route('billing.cap-management.pdf', management.id)"
            class="px-3 py-1.5 text-xs bg-rose-500 text-white rounded-md hover:bg-rose-600">管理結果票PDF</a>
          <Link :href="route('billing.cap-management.index', { month: management.year_month })" class="px-3 py-1.5 text-xs border border-gray-300 rounded-md hover:bg-gray-50">戻る</Link>
        </div>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <FlashMessage />

        <!-- 概要 -->
        <div class="bg-white border border-gray-200 rounded-lg p-5">
          <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
            <div><span class="text-xs text-gray-500 block">対象年月</span>{{ management.year_month }}</div>
            <div><span class="text-xs text-gray-500 block">上限月額</span>{{ fmt(management.cap_amount) }}円</div>
            <div><span class="text-xs text-gray-500 block">全事業所合計</span>{{ unrecordedDetailIds.length ? '未確認' : fmt(management.total_copayment) + '円' }}</div>
            <div>
              <span class="text-xs text-gray-500 block">状態</span>
              <span class="inline-block text-xs bg-gray-100 px-2 py-0.5 rounded-md">{{ labels.status[management.status] }}</span>
            </div>
            <div><span class="text-xs text-gray-500 block">管理結果</span>{{ management.status === 'draft' ? '未確定' : labels.result[management.management_result] }}</div>
            <div><span class="text-xs text-gray-500 block">実績確定</span>{{ fmtDate(management.actual_confirmed_at) }}</div>
            <div><span class="text-xs text-gray-500 block">送付</span>{{ fmtDate(management.sent_at) }}</div>
            <div><span class="text-xs text-gray-500 block">受領</span>{{ fmtDate(management.received_at) }}</div>
          </div>
        </div>

        <BillingBoardRedirect :month="management.year_month" task="上限管理の書類の送付・受領、他事業所の金額の記録" />

        <!-- 属性編集 -->
        <div class="bg-white border border-gray-200 rounded-lg p-5">
          <h3 class="text-sm font-semibold text-gray-700 mb-3">属性</h3>
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 text-sm">
            <div>
              <label class="block text-xs text-gray-500 mb-1">様式</label>
              <select v-model="attrs.form_type" class="w-full border border-gray-300 rounded-md px-2 py-1.5 text-sm">
                <option v-for="(l, k) in labels.formType" :key="k" :value="k">{{ l }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs text-gray-500 mb-1">契約状況</label>
              <select v-model="attrs.contract_status" class="w-full border border-gray-300 rounded-md px-2 py-1.5 text-sm">
                <option v-for="(l, k) in labels.contractStatus" :key="k" :value="k">{{ l }}</option>
              </select>
            </div>
            <div class="sm:col-span-3">
              <label class="block text-xs text-gray-500 mb-1">備考</label>
              <textarea v-model="attrs.remarks" rows="2" class="w-full border border-gray-300 rounded-md px-2 py-1.5 text-sm" />
            </div>
          </div>
          <div class="mt-3 text-right">
            <button @click="saveAttrs" class="px-4 py-1.5 text-xs bg-primary-500 text-white rounded-md hover:bg-primary-600">保存</button>
          </div>
        </div>

        <!-- 事業所別内訳 -->
        <div class="bg-white border border-gray-200 rounded-lg overflow-hidden">
          <div class="px-5 py-3 border-b bg-gray-50">
            <h3 class="text-sm font-semibold text-gray-700">事業所別内訳</h3>
            <p class="text-xs text-gray-400 mt-1">「外」=他社事業所、金額編集で按分が再計算されます。</p>
          </div>
          <div class="workspace-table-scroll overflow-x-auto" tabindex="0" role="region" aria-label="横スクロールできる一覧"><table class="w-full text-sm">
            <thead class="bg-gray-50 text-gray-500 text-xs">
              <tr>
                <th class="px-4 py-2 text-left">事業所名</th>
                <th class="px-4 py-2 text-right">総費用額</th>
                <th class="px-4 py-2 text-right">利用者負担額</th>
                <th class="px-4 py-2 text-right">調整後</th>
                <th class="px-4 py-2 text-center">管理</th>
                <th class="px-4 py-2"></th>
              </tr>
            </thead>
            <tbody class="divide-y">
              <tr v-for="d in management.details" :key="d.id" class="hover:bg-gray-50">
                <td class="px-4 py-3">
                  {{ d.facility_name }}
                  <span v-if="d.is_managing_facility" class="ml-1 text-xs bg-blue-100 text-blue-700 px-1.5 py-0.5 rounded-md">管理</span>
                  <span v-if="isExternal(d)" class="ml-1 text-xs bg-amber-100 text-amber-700 px-1.5 py-0.5 rounded-md">外</span>
                </td>

                <td class="px-4 py-3 text-right">{{ isUnrecorded(d) ? '未確認' : fmt(d.total_amount) + '円' }}</td>
                <td class="px-4 py-3 text-right">{{ isUnrecorded(d) ? '未確認' : fmt(d.copayment_amount) + '円' }}</td>
                <td class="px-4 py-3 text-right font-semibold">{{ management.status === 'draft' || (management.status !== 'confirmed' && unrecordedDetailIds.length) ? '—' : fmt(d.adjusted_amount) + '円' }}</td>
                <td class="px-4 py-3 text-center">{{ d.is_managing_facility ? '○' : '' }}</td>
                <td class="px-4 py-3 text-right text-xs text-gray-500"><span v-if="isExternal(d)">請求ボードで記録</span></td>
              </tr>
            </tbody>
          </table></div>
        </div>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
