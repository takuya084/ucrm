<script setup>
import {useBillingDraft} from '@/billing/useBillingDraft'
import Layout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import EvidenceHistory from '@/Components/InterofficeEvidenceHistory.vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'

const props = defineProps({month: String, monthLabel: String, focus: Number, children: Array, review: Object, services: Object, contactStates: Object})
const monthInput = ref(props.month)
const editing = ref(null)
const usage = useForm({provider_id: null, revision: 0, status: '', reference: '', zero_confirmed: false, visits: []})
const contact = useForm({provider_id: null, kind: '', case_id: null, revision: 0, status: '', reference: '', contact_date: ''})
const showContactDate = computed(() => ['contacted', 'awaiting', 'completed'].includes(contact.status))
const usageStatus = {unknown: '未確認', partial: '一部確認', complete: '全実績を確認済み'}
const sameDayReason = {
  same_day: '要確認。同じ日に複数事業所の利用があります。支給決定市町村に算定の取扱いを確認してください。',
  time_overlap: '要確認。提供時間が重なっています。時刻と請求の取扱いを確認してください。',
  time_unknown: '判定不能。保育所等訪問支援との時間重複を確認するため、双方の開始・終了時刻を確認してください。',
  type_unknown: '判定不能。双方のサービス種別を確認してください。',
  exception: 'この2件は提供時間が重なっていません。保育所等訪問支援と児発・放デイの同日算定の例外に該当し得ます。',
}
const quotaReason = {
  exceeded: '要確認。把握済みの利用日だけで支給量を超えています。受給者証・利用実績と市町村の取扱いを確認してください。',
  certificate_unknown: '判定不能。利用日に有効な受給者証と当月の支給量を特定できません。受給者証を確認してください。',
  usage_unknown: '判定不能。他事業所の実績またはサービス種別を確認してください。',
  within_limit: '把握した利用日は登録された支給量の範囲内です。',
}
const documentStatus = {recorded: '記録済み', waived: '不要の連絡を記録済み', stale: '変更後の再確認が必要', missing: '送付・受領の記録なし'}
const input = 'mt-1 block w-full rounded border-slate-300 text-sm'
const button = 'rounded bg-blue-800 px-4 py-2 text-sm text-white disabled:opacity-50'
const reviewHref = (id, month = props.month) => route('billing.interoffice-review.index', {month, child_id: id || undefined})
const boardHref = routeName => route(routeName, {month: props.month, child_id: props.focus || undefined})
const officeLabel = office => office.facility_number ? `${office.name}（${office.facility_number}）` : office.name
const visitLabel = visit => `${visit.provider}・${props.services[visit.type]}${visit.start && visit.end ? `（${visit.start}〜${visit.end}）` : ''}`
const contactKey = (item, office) => `${item.kind}-${item.id}-${office.id}`
const due = days => days < 0 ? `${-days}日超過` : days === 0 ? '本日が期限' : `あと${days}日`
const mayLeave=useBillingDraft(()=>editing.value && (editing.value.startsWith('usage-')?usage:contact).isDirty,()=>usage.processing||contact.processing)
function editUsage(office) {
  if(!mayLeave())return
  editing.value = `usage-${office.id}`
  usage.clearErrors()
  Object.assign(usage, {
    provider_id: office.id, revision: office.revision, status: office.status === 'unknown' ? 'partial' : office.status,
    reference: office.reference, zero_confirmed: office.status === 'complete' && office.visits.length === 0,
    visits: office.visits.map(visit => ({...visit})),
  })
  usage.defaults()
}
function editContact(item, office) {
  if(!mayLeave())return
  editing.value = contactKey(item, office)
  contact.clearErrors()
  Object.assign(contact, {
    provider_id: office.id, kind: item.kind, case_id: item.id, revision: office.revision,
    status: office.status === 'pending' ? '' : office.status, reference: office.reference, contact_date: office.contact_date ?? '',
  })
  contact.defaults()
}
function save(form, operation) {
  form.transform(values => ({...values, month: props.month, child_id: props.focus}))
    .post(route(`billing.interoffice-review.${operation}`), {preserveScroll: true, onSuccess: () => { editing.value = null }})
}
watch(() => [props.month, props.focus], () => { monthInput.value = props.month; editing.value = null })
</script>

<template>
  <Head title="他事業所との請求整合性" />
  <Layout has-board-link>
    <template #header="{boardReturn}">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div><h1 class="text-xl font-bold">他事業所との請求整合性</h1><p class="mt-1 text-sm text-slate-600">{{ monthLabel }}</p></div>
        <Link v-if="!boardReturn" :href="boardHref('billing.workflow.index')" class="text-blue-800 underline">請求ボードへ戻る</Link>
      </div>
    </template>
    <main class="mx-auto max-w-6xl space-y-5 px-4 py-6">
      <FlashMessage />
      <nav aria-label="利用月・児童の切り替え" class="rounded-lg border bg-white p-4 text-sm">
        <label>利用月 <input v-model="monthInput" type="month" class="ml-2 rounded border-slate-300" @change="monthInput && router.get(reviewHref(null, monthInput))" /></label>
        <ul v-if="children.length" class="mt-3 flex flex-wrap gap-2">
          <li v-for="child in children" :key="child.id">
            <Link :href="reviewHref(child.id)" :aria-current="child.id === focus ? 'page' : undefined" class="inline-block rounded border px-3 py-2 text-blue-800" :class="{'bg-blue-100 font-medium': child.id === focus}">
              {{ child.name }}<span v-if="child.count" class="ml-1 text-amber-900">（要確認 {{ child.count }}件）</span>
            </Link>
          </li>
        </ul>
        <p v-else class="mt-3 text-slate-600">この利用月に照合対象の児童はいません。対象児童の受給者証で利用先の登録を確認してください。</p>
      </nav>
      <p v-if="!review && children.length" class="text-sm text-slate-600">児童を選択すると、確認事項と対応方法を表示します。</p>
      <template v-if="review">
        <div class="flex flex-wrap items-center gap-3">
          <h2 class="text-lg font-semibold">{{ review.name }}</h2>
          <Link :href="route('children.show', review.id)" class="text-sm text-blue-800 underline">受給者証・利用先を確認する</Link>
        </div>

        <section class="space-y-3 rounded-lg border bg-white p-4" aria-labelledby="usage-title">
          <h3 id="usage-title" class="font-semibold">他事業所の利用実績</h3>
          <p class="text-sm text-slate-600">受給者証などで利用先を確認し、事業所から確認できた実施日とサービス種別を記録してください。対象月の全実績が確認できた場合だけ「全実績を確認済み」を選んでください。</p>
          <p v-if="!review.usage.length" class="text-sm text-slate-600">利用実績の照合先は登録されていません。</p>
          <article v-for="office in review.usage" :key="office.id" class="rounded border p-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h4 class="font-medium">{{ officeLabel(office) }}</h4>
              <button v-if="office.registered" type="button" class="text-sm text-blue-800 underline" @click="editUsage(office)">実績を記録</button>
              <span v-else class="text-sm text-slate-600">事業所登録の削除前の記録</span>
            </div>
            <p class="mt-1 text-sm" :class="office.status === 'complete' ? 'text-slate-600' : 'text-amber-900'">
              {{ usageStatus[office.status] }}<span v-if="office.visits.length">（{{ office.visits.length }}件）</span><span v-else-if="office.status === 'complete'">（利用0日）</span>
            </p>
            <form v-if="editing === `usage-${office.id}`" class="mt-3 space-y-3 border-t pt-3 text-sm" @submit.prevent="save(usage, 'usage')">
              <label class="block">確認範囲<select v-model="usage.status" :class="input" required><option value="partial">一部確認</option><option value="complete">全実績を確認済み</option></select></label>
              <label class="block">確認資料・照会先と確認内容<textarea v-model="usage.reference" :class="input" rows="2" maxlength="1000" required /></label>
              <fieldset v-for="(visit, index) in usage.visits" :key="index" class="grid gap-2 rounded border p-2 sm:grid-cols-[1fr_1.3fr_1fr_1fr_auto]">
                <legend class="px-1">利用実績 {{ index + 1 }}</legend>
                <label>利用日<input v-model="visit.date" :class="input" type="date" required /></label>
                <label>サービス種別<select v-model="visit.type" :class="input" required><option v-for="(label, type) in services" :key="type" :value="type">{{ label }}</option></select></label>
                <label>開始<input v-model="visit.start" :class="input" type="time" :required="Boolean(visit.end)" /></label>
                <label>終了<input v-model="visit.end" :class="input" type="time" :required="Boolean(visit.start)" /></label>
                <button type="button" :aria-label="`利用実績 ${index + 1} を削除`" class="self-end px-2 py-2 text-blue-800 underline" @click="usage.visits.splice(index, 1)">削除</button>
              </fieldset>
              <p class="text-xs text-slate-600">開始・終了時刻は資料で確認できた場合に入力してください。同日の保育所等訪問支援との照合に使います。</p>
              <button type="button" class="rounded border px-3 py-2 text-blue-800" @click="usage.visits.push({date: '', type: 'unknown', start: '', end: ''}); usage.zero_confirmed = false">利用日を追加</button>
              <label v-if="usage.status === 'complete' && !usage.visits.length" class="block"><input v-model="usage.zero_confirmed" type="checkbox" required /> 資料で対象月の利用が0日と確認した</label>
              <ul v-if="usage.hasErrors" role="alert" class="space-y-1 text-red-800"><li v-for="(error, field) in usage.errors" :key="field">{{ error }}</li></ul>
              <div class="flex gap-3"><button :class="button" :disabled="usage.processing">実績を保存</button><button type="button" class="underline" @click="mayLeave() && (editing = null)">キャンセル</button></div>
            </form>
            <EvidenceHistory :entries="office.history" :statuses="usageStatus" :services="services" />
          </article>
        </section>

        <section v-if="review.usage.length" class="space-y-3 rounded-lg border bg-white p-4" aria-labelledby="checks-title">
          <h3 id="checks-title" class="font-semibold">同日利用とサービス種別ごとの支給量</h3>
          <p v-if="!review.same_day.length" class="text-sm text-slate-600">入力済みの実績に同日利用は見つかっていません。</p>
          <ul v-else class="space-y-2 text-sm">
            <li tabindex="-1" :id="review.same_day.findIndex(d=>d.date===item.date)===index?'interoffice-'+item.date:undefined" v-for="(item, index) in review.same_day" :key="index" class="rounded border p-3" :class="item.status === 'exception' ? 'bg-slate-50' : 'bg-amber-50'">
              <p class="font-medium">{{ item.date }}　{{ visitLabel(item.left) }} / {{ visitLabel(item.right) }}</p><p class="mt-1">{{ sameDayReason[item.status] }}</p>
            </li>
          </ul>
          <p v-if="review.unknown_types.length" class="text-sm text-amber-900">サービス種別未確認の実績があります。<span v-for="(item, index) in review.unknown_types" :key="index" class="ml-2">{{ item.date }}（{{ item.provider }}）</span></p>
          <ul class="space-y-2 text-sm">
            <li v-for="item in review.quotas" :key="item.type" class="rounded border p-3" :class="item.status === 'within_limit' ? 'bg-slate-50' : 'bg-amber-50'">
              <p class="font-medium">{{ services[item.type] }}　把握済み {{ item.days }}日 / 支給量 {{ item.limit == null ? '未確定' : `${item.limit}日` }}</p>
              <p class="mt-1">{{ quotaReason[item.status] }}</p>
              <details class="mt-2"><summary class="cursor-pointer text-blue-800">集計した利用日</summary><p class="mt-1">{{ item.dates.join('、') }}</p><p class="mt-1 text-slate-600">同じサービスの同一日は1日として集計しています。</p></details>
            </li>
          </ul>
        </section>

        <section v-if="review.documents.length" class="space-y-3 rounded-lg border bg-white p-4" aria-labelledby="documents-title">
          <h3 id="documents-title" class="font-semibold">上限管理書類の送付・受領</h3>
          <ul class="space-y-2 text-sm">
            <li v-for="item in review.documents" :key="item.key" class="rounded border p-3" :class="{'bg-amber-50 text-amber-950': item.alert}">
              <p class="font-medium">{{ item.provider }}　{{ item.document }}</p>
              <p class="mt-1">{{ documentStatus[item.status] }}　期限 {{ item.deadline }}<span v-if="item.alert">（{{ due(item.days) }}）</span></p>
              <p v-if="item.reason && ['missing', 'stale'].includes(item.status)" class="mt-1">{{ item.reason }}</p>
              <Link v-if="['missing', 'stale'].includes(item.status)" :href="boardHref('billing.workflow.index')" class="mt-2 inline-block text-blue-800 underline">請求ボードで送付・受領を確認する</Link>
            </li>
          </ul>
        </section>

        <section v-if="review.corrections.length" class="space-y-3 rounded-lg border bg-white p-4" aria-labelledby="corrections-title">
          <h3 id="corrections-title" class="font-semibold">請求訂正の影響と連絡履歴</h3>
          <p class="text-sm text-slate-600">利用実績・上限管理に関係する事業所ごとに影響を確認し、連絡状況を記録してください。</p>
          <article v-for="item in review.corrections" :key="`${item.kind}-${item.id}`" class="space-y-3 rounded border p-3">
            <div>
              <h4 class="font-medium">{{ item.kind === 'return' ? '返戻' : '過誤申立' }} #{{ item.id }}　{{ item.status }}</h4>
              <p class="text-sm text-slate-700">{{ item.reason }}</p>
              <Link :href="boardHref(item.kind === 'return' ? 'billing.returns.index' : 'billing.error-claims.index')" class="text-sm text-blue-800 underline">訂正案件を確認する</Link>
            </div>
            <p v-if="!item.providers.length" class="text-sm text-slate-600">関係事業所の登録がありません。受給者証と対象月の上限管理書類を確認してください。</p>
            <div v-for="office in item.providers" :key="office.id" class="border-t pt-3">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-sm font-medium">{{ officeLabel(office) }}　{{ contactStates[office.status] ?? '影響未確認・連絡の記録なし' }}<span v-if="office.contact_date">（{{ office.contact_date }}）</span></p>
                <button v-if="office.registered" type="button" class="text-sm text-blue-800 underline" @click="editContact(item, office)">影響・連絡を記録</button>
                <span v-else class="text-sm text-slate-600">事業所登録の削除前の記録</span>
              </div>
              <form v-if="editing === contactKey(item, office)" class="mt-3 space-y-3 text-sm" @submit.prevent="save(contact, 'contact')">
                <label class="block">連絡状況<select v-model="contact.status" :class="input" required><option value="" disabled>選択してください</option><option v-for="(label, status) in contactStates" :key="status" :value="status">{{ label }}</option></select></label>
                <label v-if="showContactDate" class="block">連絡日<input v-model="contact.contact_date" :class="input" type="date" required /></label>
                <label class="block">影響の根拠・連絡内容<textarea v-model="contact.reference" :class="input" rows="2" maxlength="1000" required /></label>
                <ul v-if="contact.hasErrors" role="alert" class="space-y-1 text-red-800"><li v-for="(error, field) in contact.errors" :key="field">{{ error }}</li></ul>
                <div class="flex gap-3"><button :class="button" :disabled="contact.processing">確認結果を保存</button><button type="button" class="underline" @click="mayLeave() && (editing = null)">キャンセル</button></div>
              </form>
              <EvidenceHistory :entries="office.history" :statuses="contactStates" :services="services" />
            </div>
          </article>
        </section>
      </template>
    </main>
  </Layout>
</template>
