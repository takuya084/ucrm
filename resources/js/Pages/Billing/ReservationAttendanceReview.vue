<script setup>
import {useBillingDraft} from '@/billing/useBillingDraft'
import Layout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'

const props = defineProps({overview:Boolean,month: String, child: Number, children: Array, review: Object})
const monthInput = ref(props.month)
const editing = ref(null)
const refresh = useForm({})
const reason = useForm({child_id: null, date: '', basis: '', revision: 0, reason: ''})
const statuses = {
  not_checked: ['予約未取得', 'P-YOYAKUで対象日の予約を取得'],
  unavailable: ['予約取得不能', '接続・連携設定と取得結果を確認してください。'],
  unlinked: ['児童の連携なし', '児童とP-YOYAKUのアカウントの紐付けを確認してください。'],
  account_unconfirmed: ['予約の有無を判定不能', 'P-YOYAKUで照合対象の児童と予約の有無を確認してください。'],
  ambiguous_booking: ['予約先を判定不能', '予約の重複または児童アカウントの紐付けを確認してください。'],
  ambiguous_actual: ['利用実績が重複', '対象日の日別実績を確認してください。'],
  booked_absent: ['予約あり・欠席等の記録あり', '欠席等の記録を確認してください。'],
  missing_actual: ['予約あり・利用実績なし', '利用の有無を実績・欠席記録と照合'],
  actual_time_unconfirmed: ['利用実績の時刻未確認', '日別実績の開始・終了時刻を確認してください。'],
  missing_booking: ['予約なし・利用実績あり', '追加・変更の経緯と対象日の実績を確認してください。'],
  booking_time_unconfirmed: ['予約の利用時刻未確認', 'P-YOYAKUで開始・終了時刻を確認後、予約を再取得'],
  time_difference: ['予約と実績に時刻差あり', '時刻が違う理由を確認・記録'],
  matches: ['時刻一致', ''],
}
const coverage = computed(() => Object.entries(props.review.coverage).sort(([a], [b]) => a.localeCompare(b)))
const loadedDays = computed(() => coverage.value.filter(([, status]) => status === 'loaded').length)
const offline = computed(()=>props.review.offline?.length||0)
const commonStatus = new Set(['unavailable','not_checked','unlinked','account_unconfirmed'])
const unresolved = computed(()=>props.review.rows.filter(r=>commonStatus.has(r.status)&&!r.billing_review&&!r.history?.length&&!r.reason&&!r.reason_stale))
const byAccount = computed(()=>[...new Map(unresolved.value.filter(r=>['unlinked','account_unconfirmed'].includes(r.status)).map(r=>[r.child_id,r])).values()])
const compareRows=computed(()=>{const grouped=new Set(unresolved.value);return props.review.rows.filter(r=>!grouped.has(r))})
const matched=computed(()=>compareRows.value.filter(r=>r.status==='matches'&&!r.history?.length&&!r.reason&&!r.reason_stale))
const showMatches=ref(true)
const visibleRows=computed(()=>{const ok=new Set(matched.value);return compareRows.value.filter(r=>!ok.has(r)||showMatches.value||location.hash==='#reservation-'+r.child_id+'-'+r.date)})
const failedDays = computed(() => coverage.value.filter(([, status]) => status !== 'loaded').length)
const reviewHref = (child, month = props.month) => route('billing.reservation-review.index', {month, child_id: child || undefined})
const recordsHref = row => route('billing.daily-records.index', {month: props.month, overview:1, child_id: row.child_id})
const key = row => `${row.date}|${row.child_id}`
const clock = (start, end) => start || end ? `${start || '未入力'}〜${end || '未入力'}` : '—'
const offset = minutes => minutes === null ? '—' : minutes === 0 ? '0分' : minutes > 0 ? `${minutes}分遅い` : `${-minutes}分早い`
const label = item => item.kana ? `${item.name}（${item.kana}）` : item.name
const attention = row => !['matches', 'booked_absent'].includes(row.status)
const button = 'rounded bg-blue-800 px-4 py-2 text-sm font-medium text-white disabled:opacity-50'
const mayLeave=useBillingDraft(()=>editing.value&&reason.isDirty,()=>reason.processing)
function edit(row) {
  if(!mayLeave())return
  editing.value = key(row)
  reason.clearErrors()
  Object.assign(reason, {child_id: row.child_id, date: row.date, basis: row.basis, revision: row.revision, reason: row.reason ?? ''})
  reason.defaults()
}
function save() {
  reason.transform(values => ({...values, month: props.month, overview:props.overview})).post(route('billing.reservation-review.reason'), {
    preserveScroll: true, onSuccess: () => { editing.value = null },
  })
}
watch(() => [props.month, props.child], () => { monthInput.value = props.month; editing.value = null })
</script>

<template>
  <Head title="予約日時と利用実績の照合" />
  <Layout>
    <template #header>
      <h1 class="text-xl font-bold">予約日時と利用実績の照合</h1>
    </template>
    <div class="mx-auto max-w-6xl space-y-4 px-4 py-6">
      <FlashMessage />
      <section class="space-y-3 rounded-lg border bg-white p-4 text-sm" aria-label="利用月と予約データの取得状況">
        <div class="flex flex-wrap items-center gap-3">
          <label>利用月 <input v-model="monthInput" type="month" class="ml-2 rounded border-slate-300" @change="monthInput && router.get(reviewHref(null, monthInput))" /></label>
          <button v-if="review.configured" type="button" :class="button" :disabled="refresh.processing"
            @click="refresh.transform(() => ({month, child_id: child, overview})).post(route('billing.reservation-review.refresh'), {preserveScroll: true})">
            {{ refresh.processing ? '予約を取得中' : 'P-YOYAKUの予約を取得' }}
          </button>
        </div>
        <ul v-if="refresh.hasErrors" role="alert" class="text-red-800"><li v-for="(error, field) in refresh.errors" :key="field">{{ error }}</li></ul>
        <p v-if="!review.configured" class="text-amber-900">P-YOYAKU 未連携 · 管理者が事業所の連携設定を確認してください。</p>
        <p v-else-if="review.checked_at">予約取得 {{ loadedDays }}日<span v-if="failedDays"> ／ 接続障害 {{offline}}日 ／ 取得失敗 {{failedDays-offline}}日</span>（{{ review.checked_at }}時点）</p>
        <p v-else>対象月の予約をまだ取得していません。</p>
        <details v-if="coverage.length"><summary class="cursor-pointer text-blue-800">日別の取得状況</summary><ul class="mt-2 grid gap-1 sm:grid-cols-3"><li v-for="[date, status] in coverage" :key="date">{{ date }}　{{status==='loaded'?'取得済み':review.offline?.includes(date)?'接続障害':'取得失敗'}}</li></ul></details>
        <p class="text-slate-600">予約は予定です。実績は日別の記録で確認します。</p>
      </section>
      <div v-if="unresolved.length" class="border-l-4 border-amber-500 px-4 py-2 text-sm" role="status">
        <strong>{{unresolved.length}}件は未照合</strong> · 予約の有無は未確認です。
        <p v-if="review.configured&&failedDays">接続状況を確認して再取得してください。</p>
        <div v-for="r in byAccount" :key="r.child_id" class="py-1">{{r.name}} · {{r.status==='unlinked'?'児童の連携なし':'アカウント未確認'}}</div>
      </div>
      <div v-if="unresolved.length" class="overflow-x-auto">
        <table class="w-full text-sm text-left"><caption class="text-left">未照合 {{unresolved.length}}件</caption>
          <thead><tr><th>児童</th><th>利用日</th><th>実績</th><th>予約</th></tr></thead>
          <tbody><tr v-for="r in unresolved" :key="key(r)" :id="'reservation-'+r.child_id+'-'+r.date" tabindex="-1" class="border-t">
            <th scope="row" class="text-left font-medium">{{r.name}}</th><td>{{r.date}}</td>
            <td>{{clock(r.actual_start,r.actual_end)}}</td><td>{{statuses[r.status][0]}}</td>
          </tr></tbody>
        </table>
      </div>
      <label v-if="children.length>10&&review.configured">児童
        <select class="ml-2 max-w-full rounded" :value="overview?'':child??''" @change="router.get(reviewHref($event.target.value))">
          <option value="">全児童</option><option v-for="item in children" :key="item.id" :value="item.id">{{label(item)}}</option>
        </select>
      </label>
      <nav v-else-if="children.length&&(review.configured||child)"  class="flex flex-wrap gap-2 text-sm" aria-label="児童の絞り込み">
        <Link :href="reviewHref(null)" :aria-current="!child||overview ? 'page' : undefined" class="rounded border bg-white px-3 py-2 text-blue-800" :class="{'font-semibold': !child}">全児童</Link>
        <Link v-for="item in children" :key="item.id" :href="reviewHref(item.id)" :aria-current="!overview && child === item.id ? 'page' : undefined" class="rounded border bg-white px-3 py-2 text-blue-800" :class="{'font-semibold': child === item.id}">{{ label(item) }}</Link>
      </nav>
      <p v-if="!review.rows.length" class="rounded-lg border bg-white p-4 text-sm text-slate-600">対象の予約や利用実績がありません。</p>
      <button v-if="matched.length" class="py-2 text-blue-800" :aria-expanded="showMatches" @click="showMatches=!showMatches">一致 {{matched.length}}件 · {{showMatches?'閉じる':'記録を見る'}}</button>
      <article v-for="row in visibleRows" :class="{'border-l-4 border-emerald-700':overview&&child===row.child_id,'border-amber-200':attention(row)}"  tabindex="-1" :id="'reservation-'+row.child_id+'-'+row.date" :key="key(row)" class="space-y-3 rounded-lg border bg-white p-4 text-sm">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div><h2 class="font-semibold">{{ row.date }}　{{ row.name }}</h2><p class="mt-1" :class="{'text-amber-950': attention(row)}">{{ statuses[row.status][0] }}</p></div>
          <Link :href="recordsHref(row)" class="text-blue-800 underline">日別実績を確認する</Link>
        </div>
        <dl class="grid grid-cols-2 gap-2 rounded bg-slate-50 p-3 sm:grid-cols-4">
          <div><dt>予約の利用時刻</dt><dd class="font-medium">{{ clock(row.booked_start, row.booked_end) }}</dd></div>
          <div><dt>実際の利用時刻</dt><dd class="font-medium">{{ clock(row.actual_start, row.actual_end) }}</dd></div>
          <div><dt>開始の差</dt><dd class="font-medium">{{ offset(row.start_offset) }}</dd></div>
          <div><dt>終了の差</dt><dd class="font-medium">{{ offset(row.end_offset) }}</dd></div>
        </dl>
        <p v-if="statuses[row.status][1]" class="text-slate-700">{{ statuses[row.status][1] }}</p>
        <p v-if="row.billing_review" class="font-medium text-amber-900">請求前に、支援計画・実績・請求明細を確認してください。</p>
        <p v-if="row.reason" class="whitespace-pre-wrap break-words">記録した理由　{{ row.reason }}</p>
        <p v-if="row.reason_stale" class="text-amber-900">予約または実績が変更されました。差と理由を再確認してください。</p>
        <template v-if="row.status === 'time_difference'">
          <Link v-if="child!==row.child_id" :href="reviewHref(row.child_id)+'&overview=1#reservation-'+row.child_id+'-'+row.date" class="text-blue-800 underline">児童を選択して理由を記録</Link>
          <button v-else-if="editing !== key(row)" type="button" class="text-blue-800 underline" @click="edit(row)">時刻差の理由を記録</button>
          <form v-else class="space-y-2" @submit.prevent="save">
            <label class="block">時刻差の理由<textarea v-model="reason.reason" class="mt-1 block w-full rounded border-slate-300" maxlength="1000" rows="2" required /></label>
            <ul v-if="reason.hasErrors" role="alert" class="text-red-800"><li v-for="(error, field) in reason.errors" :key="field">{{ error }}</li></ul>
            <div class="flex gap-3"><button :class="button" :disabled="reason.processing">理由を保存</button><button type="button" class="underline" @click="mayLeave() && (editing = null)">キャンセル</button></div>
          </form>
        </template>
        <details v-if="row.history.length">
          <summary class="cursor-pointer text-blue-800">理由の履歴（{{ row.history.length }}件）</summary>
          <ul class="mt-2 space-y-2">
            <li v-for="entry in row.history" :key="entry.id" class="border-l-2 border-slate-200 pl-3">
              <p>{{ entry.at }}　{{ entry.actor ?? '担当者情報なし' }}</p>
              <p>予約 {{ clock(entry.booked_start, entry.booked_end) }}、実績 {{ clock(entry.actual_start, entry.actual_end) }}</p>
              <p class="whitespace-pre-wrap break-words">{{ entry.reason }}</p>
            </li>
          </ul>
        </details>
      </article>
    </div>
  </Layout>
</template>
