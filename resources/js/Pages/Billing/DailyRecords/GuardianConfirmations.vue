<script setup>
import {useBillingDraft} from '@/billing/useBillingDraft'
import { Link, useForm } from '@inertiajs/vue3'
import { computed, ref } from 'vue'

const props = defineProps({
  focused: Boolean,
  rows: Array,
  children: Array,
  yearMonth: String,
  childId: [Number, String],
  pendingOnly: Boolean,
})

const emit=defineEmits(['done'])
const labels = {
  confirmed: '確認済み',
  disputed: '内容相違あり',
  recheck_pending: '修正を記録して再確認待ちにする',
}
const childrenById = computed(() => new Map(props.children.map(child => [child.id, child])))
const rowKey = row => row.child_id + ':' + row.date
const active = ref(null)
const form = useForm({ child_id: null, date: '', token: '', status: '', at: '', method: '', guardian: '', note: '' })
let original
const mayLeave=useBillingDraft(()=>active.value && JSON.stringify(form.data())!==original,()=>form.processing)
const edit = row => {
  if(!mayLeave())return
  form.reset()
  form.clearErrors()
  active.value = rowKey(row)
  Object.assign(form, { child_id: row.child_id, date: row.date, token: row.token })
  original=JSON.stringify(form.data())
}
const save = () => form.post(route('billing.daily-records.guardian-confirmation'), {
  preserveScroll: true,
  onSuccess: page => {
    if(page.props.billingIssue)return
    active.value = null
    const current=page.props.check ?? page.props.guardianConfirmations?.find(r=>r.child_id===form.child_id&&r.date===form.date)
    if(props.focused && current?.child_id===form.child_id && current.date===form.date && current.status===form.status)emit('done')
  },
})
const formatWhen = timestamp => new Date(timestamp).toLocaleString('ja-JP', {
  timeZone: 'Asia/Tokyo', dateStyle: 'short', timeStyle: 'short',
})
const filterHref = computed(() => route('billing.daily-records.index', {
  month: props.yearMonth,
  child_id: props.childId,
  guardian: props.pendingOnly ? undefined : 'pending',
}) + '#guardian-confirmations')
</script>

<template>
  <section id="guardian-confirmations" class="scroll-mt-24 rounded-lg border bg-white p-4 sm:p-5" aria-labelledby="guardian-confirmations-title">
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
      <h3 id="guardian-confirmations-title" class="font-semibold">実績記録票の保護者確認</h3>
      <Link v-if="!focused" :href="filterHref" class="text-sm text-primary-700 underline">
        {{ pendingOnly ? '確認済みも表示' : '未確認・再確認が必要な日だけ表示' }}
      </Link>
    </div>
    <p v-if="!focused" class="mt-2 text-sm text-gray-700">提供した日の実績記録票を保護者に提示して確認します。方法は、指定権者が認めている取扱いを確認したうえで、実際に使った方法を記録してください。</p>
    <p v-if="!rows.length" class="mt-4 text-sm text-gray-700">
      {{ pendingOnly ? 'この条件で確認が残っている利用日はありません。' : 'この条件で確認する利用日はありません。' }}
    </p>

    <ul v-else class="mt-4 divide-y border-y">
      <li v-for="row in rows" tabindex="-1" :id="'guardian-confirmations-'+row.child_id+'-'+row.date" :key="rowKey(row)" class="py-3">
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
          <span>{{ row.date }}</span>
          <strong>{{ childrenById.get(row.child_id)?.name ?? '児童' }}</strong>
          <span class="rounded-full px-2 py-0.5 font-medium" :class="row.status === 'confirmed' ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'">
            {{ row.label }}
          </span>
          <span v-if="!row.attended" class="text-gray-600">現在は出席実績なし</span>
          <Link :href="route('usage-records.index', { date: row.date, billing_month: yearMonth, child_id: row.child_id })+'#usage-'+row.child_id" class="text-primary-700 underline">日別の実績を開く</Link>
          <button v-if="row.editable && row.actions.length && active !== rowKey(row)" type="button" class="text-primary-700 underline" @click="edit(row)">確認を記録</button>
        </div>
        <p v-if="!row.editable" class="mt-2 text-xs text-gray-600">確定済み・入金記録のある請求です。相違は既存の訂正手順で確認してください。</p>
        <p v-else-if="row.status === 'disputed' && !row.actions.length" class="mt-2 text-sm text-amber-900">先に日別画面で実績を修正してください。</p>

        <details v-if="row.history.length" class="mt-2 text-sm">
          <summary class="cursor-pointer text-primary-700">確認履歴（{{ row.history.length }}件）</summary>
          <ol class="mt-2 space-y-2 border-l pl-4">
            <li v-for="event in row.history" :key="event.id">
              <p><strong>{{ event.status }}</strong> {{ formatWhen(event.at) }}</p>
              <p v-if="event.method">{{ event.method }} ／ 確認者 {{ event.guardian }}</p>
              <p v-if="event.note" class="whitespace-pre-wrap break-words">{{ event.note }}</p>
              <p class="text-xs text-gray-600">記録 {{ event.recorded_at }} {{ event.recorded_by }}</p>
            </li>
          </ol>
        </details>

        <form v-if="active === rowKey(row)" class="mt-3 space-y-3 rounded border bg-gray-50 p-3 text-sm" @submit.prevent="save">
          <label class="block">記録する状態
            <select v-model="form.status" required class="mt-1 block w-full max-w-sm rounded border-gray-300">
              <option value="" disabled>選択してください</option>
              <option v-for="action in row.actions" :key="action" :value="action">{{ labels[action] }}</option>
            </select>
          </label>
          <div v-if="form.status && form.status !== 'recheck_pending'" class="grid gap-3 sm:grid-cols-3">
            <label>確認・連絡の日時（日本時間）<input v-model="form.at" type="datetime-local" :min="row.date+'T00:00'" required class="mt-1 block w-full rounded border-gray-300" /></label>
            <label>実際の確認・連絡方法<input v-model="form.method" required maxlength="120" class="mt-1 block w-full rounded border-gray-300" /></label>
            <label>確認・連絡した保護者（氏名・続柄など）<input v-model="form.guardian" required maxlength="120" class="mt-1 block w-full rounded border-gray-300" /></label>
          </div>
          <label v-if="form.status" class="block">
            {{ form.status === 'disputed' ? '連絡を受けた相違の内容' : form.status === 'recheck_pending' ? '修正した内容' : '照合メモ（任意）' }}
            <textarea v-model="form.note" :required="form.status !== 'confirmed'" maxlength="1000" rows="2" class="mt-1 block w-full rounded border-gray-300"></textarea>
          </label>
          <ul v-if="form.hasErrors" role="alert" class="text-red-700">
            <li v-for="(message, field) in form.errors" :key="field">{{ message }}</li>
          </ul>
          <div class="flex justify-end gap-2">
            <button type="button" :disabled="form.processing" class="rounded border px-3 py-2" @click="mayLeave() && (active = null, focused && $emit('done'))">取り消す</button>
            <button type="submit" :disabled="form.processing || !form.status" class="rounded bg-primary-700 px-3 py-2 font-medium text-white disabled:opacity-50">記録を保存</button>
          </div>
        </form>
      </li>
    </ul>
  </section>
</template>
