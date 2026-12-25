<script setup>
import {useBillingDraft} from '@/billing/useBillingDraft'
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { ref, nextTick } from 'vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import FlashMessage from '@/Components/FlashMessage.vue'

defineProps({targetCase:Number, claims: Object, filtered: Boolean, month: String })
const selected = ref(null)
const dialog = ref(null)
const form = useForm({ submission_date: '', submission_reference: '' })

const mayClose=useBillingDraft(()=>dialog.value?.open && form.isDirty,()=>form.processing)
function closeRecord(){
  if(mayClose())dialog.value.close()
}
async function openSubmission(claim) {
  selected.value = claim
  form.reset()
  form.clearErrors()
  await nextTick()
  dialog.value.showModal()
}

function recordSubmission() {
  form.post(route('billing.error-claims.submission', selected.value.id), {
    preserveScroll: true,
    onSuccess: () => dialog.value.close(),
  })
}

const TYPE_LABEL = { full_cancel: '全額取消', partial_correction: '一部修正' }
const STATUS_COLOR = {
  draft: 'bg-gray-100 text-gray-600', submitted: 'bg-blue-100 text-blue-700',
  accepted: 'bg-green-100 text-green-700', rejected: 'bg-red-100 text-red-700',
}
</script>

<template>
  <Head title="過誤申立" />
  <BreezeAuthenticatedLayout has-board-link>
    <template #header="{boardReturn}">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="font-semibold text-xl text-gray-800">過誤申立</h2>
        <div class="flex flex-wrap gap-2">
          <Link v-if="!boardReturn" :href="route('billing.workflow.index', month ? { month } : {})" class="rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-blue-800 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700">請求ボードへ戻る</Link>
          <a :href="route('billing.error-claims.export')" class="rounded-md bg-blue-700 px-3 py-2 text-sm font-medium text-white hover:bg-blue-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">下書き全件をCSV出力</a>
        </div>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <FlashMessage />
        <div v-if="filtered" class="flex flex-wrap gap-2 text-sm">
          <span>対象を絞り込んで表示しています。</span>
          <Link :href="route('billing.error-claims.index')" class="text-blue-800 underline">すべての過誤申立を表示</Link>
        </div>
        <p class="text-sm text-gray-700">CSV出力だけでは未提出です。提出した分だけ控えで日付を確認します。</p>

        <div class="bg-white border border-gray-200 rounded-lg overflow-hidden">
          <p v-if="targetCase" role="status" class="px-4 py-2 text-sm">同月の過誤申立 {{ claims.total }}件</p>
          <div v-if="claims.data.length === 0" class="py-12 text-center text-gray-400 text-sm">
            過誤申立がありません
          </div>
          <div v-else class="workspace-table-scroll overflow-x-auto" tabindex="0" role="region" aria-label="横スクロールできる一覧"><table class="w-full text-sm">
            <thead class="bg-gray-50 text-gray-500 text-xs">
              <tr>
                <th class="px-4 py-2 text-left">児童名</th>
                <th class="px-4 py-2 text-left">対象年月</th>
                <th class="px-4 py-2 text-left">種別</th>
                <th class="px-4 py-2 text-left">ステータス</th>
                <th class="px-4 py-2 text-left">理由</th>
                <th class="px-4 py-2 text-left">作成日</th>
                <th class="px-4 py-2 text-left">提出の記録</th>
              </tr>
            </thead>
            <tbody class="divide-y">
              <tr v-for="claim in claims.data" tabindex="-1" :data-case="claim.id" :aria-current="targetCase===claim.id?'true':undefined" :id="!targetCase||targetCase===claim.id?'claim-'+claim.id:undefined" :key="claim.id" class="hover:bg-gray-50">
                <td class="px-4 py-3 font-medium">{{ claim.child?.name }}</td>
                <td class="px-4 py-3 text-xs">{{ claim.original_year_month }}</td>
                <td class="px-4 py-3 text-xs">{{ TYPE_LABEL[claim.claim_type] }}</td>
                <td class="px-4 py-3">
                  <span :class="['text-xs font-medium px-2 py-0.5 rounded-full', STATUS_COLOR[claim.status]]">
                    {{ claim.display_status }}
                  </span>
                </td>
                <td class="px-4 py-3 text-sm text-gray-700 max-w-xs break-words whitespace-normal">{{ claim.reason }}<Link v-if="claim.billing_detail?.id" :href="route('billing.details.show', claim.billing_detail.id)" class="block text-blue-800 underline">元の請求明細を確認</Link></td>
                <td class="px-4 py-3 text-xs text-gray-500">{{ claim.created_at?.slice(0, 10) }}</td>
                <td class="px-4 py-3">
                  <button v-if="claim.can_record_submission" type="button" class="text-blue-800 underline" @click="openSubmission(claim)">控えを見て提出を記録</button>
                  <span v-else>{{ claim.submission_date || '—' }}</span>
                </td>
              </tr>
            </tbody>
          </table></div>

          <div v-if="claims.last_page > 1" class="px-5 py-3 border-t flex gap-2 text-sm">
            <Link v-for="link in claims.links" :key="link.label" :href="link.url ?? '#'" v-html="link.label"
              :class="['px-3 py-1 border rounded-md', link.active ? 'bg-primary-500 text-white border-primary-500' : 'border-gray-300 text-gray-600 hover:bg-gray-50', !link.url ? 'opacity-40 pointer-events-none' : '']" />
          </div>
        </div>
      </div>
    </div>
    <dialog ref="dialog" aria-labelledby="record-claim-title" class="m-auto w-full max-w-md rounded-lg p-5 backdrop:bg-black/40" @cancel.prevent="closeRecord">
      <form v-if="selected" class="space-y-4" @submit.prevent="recordSubmission">
        <h2 id="record-claim-title" class="font-semibold">過誤申立の提出を記録</h2>
        <p>{{ selected.child?.name }} ／ {{ selected.original_year_month }} ／ {{ TYPE_LABEL[selected.claim_type] }}</p>
        <p class="text-sm">{{ selected.reason }}</p>
        <p v-if="selected.status === 'submitted'" class="text-sm">提出済み・控え未登録。提出日を控えと照合します。</p>
        <label class="block">実際に提出した日
          <input v-model="form.submission_date" type="date" required class="mt-1 block w-full rounded border-gray-300" />
        </label>
        <p v-if="form.errors.submission_date" role="alert" class="text-sm text-red-700">{{ form.errors.submission_date }}</p>
        <label class="block">控えの番号・保管場所など
          <input v-model="form.submission_reference" required maxlength="250" class="mt-1 block w-full rounded border-gray-300" />
        </label>
        <p v-if="form.errors.submission_reference" role="alert" class="text-sm text-red-700">{{ form.errors.submission_reference }}</p>
        <div class="flex justify-end gap-4">
          <button type="button" :disabled="form.processing" @click="closeRecord">戻る</button>
          <button type="submit" :disabled="form.processing" class="rounded bg-blue-700 px-4 py-2 text-white">この1件の提出を記録</button>
        </div>
      </form>
    </dialog>
  </BreezeAuthenticatedLayout>
</template>

<style scoped>
tr[data-case]{scroll-margin-block:10rem 5rem}
tr[aria-current=true]{background:var(--bill-soft);box-shadow:inset 4px 0 var(--bill-action)}
tr[aria-current=true] td:first-child::before{content:'選択中';display:block;font-weight:600;color:var(--bill-action)}
</style>
