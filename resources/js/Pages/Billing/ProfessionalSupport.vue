<script setup>
import {useBillingDraft} from '@/billing/useBillingDraft'
import Layout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'

const props = defineProps({ month: String, children: Array, childId: Number, data: Object, qualifications: Object, domains: Object })
const month = ref(props.month)
const child = ref(props.childId ?? '')
const filter = () => router.get(route('billing.professional-support.index'), { month: month.value, child_id: child.value || undefined })
const qualificationFields = { staff_id: '', qualification: '', qualification_reference: '', five_years_verified: false }
const plan = useForm({
  support_plan_id: '', valid_from: '', valid_to: '', authored_on: '', explained_on: '', consented_on: '',
  domains: [], content: '', ...qualificationFields,
})
const usageId = ref('')
const session = useForm({
  usage_record_id: '', professional_support_plan_id: '', support_record_id: '', start: '', end: '',
  content: '', delivery: '', group_verified: false, claim_choice: 'auto', ...qualificationFields,
})
const count = useForm({ planned_days: props.data?.plannedDays ?? '' })
const selected = computed(() => props.data?.usage.find(day => day.id === Number(usageId.value)))
const permitted = (staffId) => (props.data?.staff.find(staff => staff.id === Number(staffId))?.qualifications ?? [])
  .filter(qualification => props.qualifications[qualification])
const save = (form, action, onSuccess) => form
  .transform(values => ({ ...values, month: props.month, child_id: props.childId }))
  .post(route('billing.professional-support.' + action), { preserveScroll: true, onSuccess })

let originalSession
const mayChangeSession=useBillingDraft(()=>selected.value&&JSON.stringify(session.data())!==originalSession,()=>session.processing)
useBillingDraft(()=>plan.isDirty||count.isDirty,()=>plan.processing||count.processing)
function openSession(day) {
  usageId.value = day?.id ?? ''
  session.reset()
  session.clearErrors()
  if (!day) return
  const saved = day.session
  Object.assign(session, {
    usage_record_id: day.id,
    professional_support_plan_id: saved?.professional_support_plan_id ?? '',
    support_record_id: saved?.support_record_id ?? (day.records.length === 1 ? day.records[0] : ''),
    staff_id: saved?.staff_id ?? '',
    claim_choice: saved?.claim_choice ?? 'auto',
    ...saved?.evidence,
  })
  originalSession=JSON.stringify(session.data())
}
watch(() => [props.childId, props.month], () => {
  openSession(null)
  plan.reset()
  plan.clearErrors()
  count.planned_days = props.data?.plannedDays ?? ''
  count.clearErrors()
})
const reasons = {
  record: '出席・利用日・日別の支援記録を照合してください。',
  plan: '利用日の有効な専門的支援実施計画と説明・同意を確認してください。',
  qualification: '計画作成者・実施担当者の資格と実務経験の根拠を確認してください。',
  duration: '利用時間内に30分以上の専門的支援が行われたか、実施時刻と内容を確認してください。',
  group: '小集団の実施内容と必要な職員配置を確認してください。',
  rules: 'この利用月に適用する算定ルールの確認が必要です。',
  service: '受給者証とサービス種別を確認してください。同じ月に複数種別がある場合は指定権者に取扱いを確認してください。',
  planned_days: '当月の計画に位置付けた日数を確認して入力してください。',
  different_limits: '計画日数と出席実績の上限区分が異なるため、この加算を保留しています。指定権者に取扱いを確認してください。',
  code: '届出と請求の算定設定を確認し、対象日に有効な専門的支援実施加算コードを設定してください。',
  over_limit: '選んだ請求日が月の上限を超えています。対象日を選び直してください。',
  selection: '実施日が上限を超えています。各実施日に「請求する」か「対象外」を選んでください。',
  unmatched_claim: '明細上の加算が確認済みの実施内容・上限と一致していません。請求を再計算してください。',
  unmatched_aggregate: '提出明細の加算コード・単位数・回数が日別の算定記録と一致しません。',
  missing_claim: '算定対象日の加算が明細にありません。請求を再計算してください。',
}
const choices = { auto: '自動判定', include: '請求する', exclude: '対象外' }
const inputClass = 'mt-1 block w-full rounded border-slate-300 text-sm'
const buttonClass = 'rounded bg-blue-800 px-4 py-2 text-sm font-medium text-white disabled:opacity-50'
</script>

<template>
  <Head title="専門的支援実施加算" />
  <Layout has-board-link>
    <template #header="{boardReturn}">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-xl font-bold">専門的支援実施加算</h1>
        <Link v-if="!boardReturn" :href="route('billing.workflow.index', { month: props.month, child_id: childId })" class="text-sm text-blue-800 underline">請求ボードへ戻る</Link>
      </div>
    </template>
    <main class="mx-auto max-w-6xl space-y-5 px-4 py-5">
      <FlashMessage />
      <form class="flex flex-wrap items-end gap-4 rounded-lg border bg-white p-4" @submit.prevent="filter">
        <label class="text-sm">利用月<input v-model="month" type="month" required :class="inputClass" /></label>
        <label class="text-sm">児童<select v-model="child" required :class="inputClass">
          <option value="" disabled>児童を選択</option>
          <option v-for="item in children" :key="item.id" :value="item.id">{{ item.name }}</option>
        </select></label>
        <button :class="buttonClass">表示する</button>
      </form>

      <template v-if="data">
        <section class="space-y-3 rounded-lg border bg-white p-4" aria-labelledby="professional-review">
          <h2 id="professional-review" class="font-semibold">請求前の照合</h2>
          <p class="text-sm">出席実績 {{ data.attendanceDays }}日<span v-for="(limit, type) in data.limits" :key="type"> ／ {{ type === 'jidou' ? '児童発達支援' : '放課後等デイサービス' }}の月上限 {{ limit }}回</span></p>
          <p v-if="!data.editable" class="text-sm text-slate-600">この利用月の根拠資料は閲覧できます。確定済み・入金済みの場合は既存の訂正手順を確認してください。</p>
          <form v-if="data.editable" class="flex flex-wrap items-end gap-3" @submit.prevent="save(count, 'month')">
            <label class="text-sm">当月の計画に位置付けた日数<input v-model="count.planned_days" type="number" min="0" max="31" required :class="inputClass" /></label>
            <button :class="buttonClass" :disabled="count.processing">計画日数を保存</button>
            <p v-if="count.errors.planned_days" role="alert" class="text-sm text-red-800">{{ count.errors.planned_days }}</p>
          </form>
          <ul v-if="Object.keys(data.issues).length || Object.keys(data.differences).length" class="space-y-2 rounded bg-amber-50 p-3 text-sm text-amber-950">
            <li v-for="(reason, date) in data.issues" :key="'issue'+date">
              {{ date }}　{{ reasons[reason] }}
              <Link v-if="reason === 'code'" :href="route('billing.settings.service-codes')" class="ml-2 text-blue-800 underline">算定設定を開く</Link>
            </li>
            <li v-for="(reason, date) in data.differences" :key="'diff'+date">
              {{ date }}　{{ reasons[reason] }}
              <Link v-if="reason === 'unmatched_aggregate'" :href="route('billing.workflow.index', {month, child_id: childId})" class="ml-2 text-blue-800 underline">請求ボードで再計算</Link>
            </li>
          </ul>
          <div class="overflow-x-auto" v-if="data.usage.length">
            <table class="w-full text-left text-sm">
              <thead class="bg-slate-50"><tr><th class="p-2">利用日</th><th class="p-2">専門的支援の記録</th><th class="p-2">請求日</th><th class="p-2">操作</th></tr></thead>
              <tbody class="divide-y">
                <tr v-for="day in data.usage" tabindex="-1" :id="'professional-'+day.date" :key="day.id">
                  <th scope="row" class="whitespace-nowrap p-2 font-medium">{{ day.date }}</th>
                  <td class="p-2">{{ day.session ? day.session.evidence.start + '〜' + day.session.evidence.end : '記録なし' }}</td>
                  <td class="p-2">{{ day.expected ? '算定対象' : (choices[day.session?.claim_choice] ?? '—') }}</td>
                  <td class="p-2">
                    <button v-if="data.editable && day.status === 'attended' && day.records.length && data.plans.length" type="button" class="text-blue-800 underline" @click="mayChangeSession() && openSession(day)">実施を{{ day.session ? '編集' : '記録' }}</button>
                    <Link v-else-if="data.editable && day.status === 'attended' && !day.records.length" :href="route('usage-records.index', { date: day.date, billing_month: props.month })" class="text-blue-800 underline">日別の支援記録を確認</Link>
                    <Link v-if="day.session" :href="route('support-records.show', day.session.support_record_id)" class="ml-2 text-blue-800 underline">支援記録を開く</Link>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <form v-if="selected" class="space-y-3 rounded border bg-slate-50 p-3" @submit.prevent="save(session, 'session', () => openSession(null))">
            <h3 class="font-medium">{{ selected.date }}の実施記録</h3>
            <div class="grid gap-3 sm:grid-cols-2">
              <label class="text-sm">専門的支援実施計画<select v-model="session.professional_support_plan_id" required :class="inputClass">
                <option value="" disabled>選択</option>
                <option v-for="item in data.plans" :key="item.id" :value="item.id">{{ item.valid_from }}〜{{ item.valid_to }}（{{ item.evidence.authored_on }}作成）</option>
              </select></label>
              <label class="text-sm">当日の支援記録<select v-model="session.support_record_id" required :class="inputClass">
                <option value="" disabled>選択</option><option v-for="(id, index) in selected.records" :key="id" :value="id">支援記録 {{ index + 1 }}</option>
              </select></label>
              <label class="text-sm">実施担当者<select v-model="session.staff_id" required :class="inputClass" @change="session.qualification = ''">
                <option value="" disabled>選択</option><option v-for="item in data.staff" :key="item.id" :value="item.id">{{ item.name }}</option>
              </select></label>
              <label class="text-sm">実施時の資格<select v-model="session.qualification" required :class="inputClass">
                <option value="" disabled>選択</option><option v-for="key in permitted(session.staff_id)" :key="key" :value="key">{{ qualifications[key] }}</option>
              </select></label>
              <label class="text-sm">実施開始<input v-model="session.start" type="time" required :class="inputClass" /></label>
              <label class="text-sm">実施終了<input v-model="session.end" type="time" required :class="inputClass" /></label>
            </div>
            <label class="block text-sm">実施時の資格確認資料（台帳名など）<input v-model="session.qualification_reference" required maxlength="250" :class="inputClass" /></label>
            <label v-if="['hoikushi', 'jidou_shidouin'].includes(session.qualification)" class="block text-sm"><input v-model="session.five_years_verified" type="checkbox" required /> 資格取得・任用後の対象実務経験が5年以上と確認した</label>
            <label class="block text-sm">実施形態<select v-model="session.delivery" required :class="inputClass">
              <option value="" disabled>選択</option><option value="individual">個別</option><option value="small_group">小集団</option><option value="combined_groups">小集団の組み合わせ</option>
            </select></label>
            <label v-if="session.delivery && session.delivery !== 'individual'" class="block text-sm"><input v-model="session.group_verified" type="checkbox" /> 個々の支援内容と実施形態に応じた職員配置を確認した</label>
            <label class="block text-sm">実施内容の要点<textarea v-model="session.content" required maxlength="3000" :class="inputClass" /></label>
            <label class="block text-sm">請求日の扱い<select v-model="session.claim_choice" :class="inputClass"><option v-for="(label, value) in choices" :key="value" :value="value">{{ label }}</option></select></label>
            <ul v-if="session.hasErrors" role="alert" class="text-sm text-red-800"><li v-for="error in session.errors" :key="error">{{ error }}</li></ul>
            <div class="flex gap-3"><button :class="buttonClass" :disabled="session.processing">実施を保存</button><button type="button" class="text-sm underline" @click="mayChangeSession() && openSession(null)">取り消す</button></div>
          </form>
        </section>

        <section class="space-y-3 rounded-lg border bg-white p-4" aria-labelledby="professional-plans">
          <h2 id="professional-plans" class="font-semibold">専門的支援実施計画</h2>
          <details v-for="item in data.plans" :key="item.id" class="rounded border p-2 text-sm">
            <summary class="cursor-pointer">{{ item.valid_from }}〜{{ item.valid_to }} ／ 同意 {{ item.consented_on }}</summary>
            <p class="mt-2">{{ item.evidence.domains.map(key => domains[key]).join('・') }}</p>
            <p class="whitespace-pre-wrap">{{ item.evidence.content }}</p>
          </details>
          <form v-if="data.editable && data.supportPlans.length" class="space-y-3 rounded border bg-slate-50 p-3" @submit.prevent="save(plan, 'plan', () => plan.reset())">
            <h3 class="font-medium">作成済みの計画を登録</h3>
            <div class="grid gap-3 sm:grid-cols-2">
              <label class="text-sm">元の個別支援計画<select v-model="plan.support_plan_id" required :class="inputClass">
                <option value="" disabled>選択</option><option v-for="item in data.supportPlans" :key="item.id" :value="item.id">{{ String(item.plan_date).slice(0, 10) }}の計画</option>
              </select></label>
              <label class="text-sm">計画作成者<select v-model="plan.staff_id" required :class="inputClass" @change="plan.qualification = ''">
                <option value="" disabled>選択</option><option v-for="item in data.staff" :key="item.id" :value="item.id">{{ item.name }}</option>
              </select></label>
              <label class="text-sm">作成時の資格<select v-model="plan.qualification" required :class="inputClass">
                <option value="" disabled>選択</option><option v-for="key in permitted(plan.staff_id)" :key="key" :value="key">{{ qualifications[key] }}</option>
              </select></label>
              <label class="text-sm">作成時の資格確認資料（台帳名など）<input v-model="plan.qualification_reference" required maxlength="250" :class="inputClass" /></label>
              <label v-for="(label, field) in { valid_from: '有効開始日', valid_to: '有効終了日', authored_on: '計画作成日', explained_on: '児童・保護者への説明日', consented_on: '同意取得日' }" :key="field" class="text-sm">{{ label }}<input v-model="plan[field]" type="date" required :class="inputClass" /></label>
            </div>
            <label v-if="['hoikushi', 'jidou_shidouin'].includes(plan.qualification)" class="block text-sm"><input v-model="plan.five_years_verified" type="checkbox" required /> 資格取得・任用後の対象実務経験が5年以上と確認した</label>
            <fieldset class="space-y-1 text-sm"><legend>重点を置く領域</legend>
              <label v-for="(label, key) in domains" :key="key" class="mr-3 inline-block"><input v-model="plan.domains" type="checkbox" :value="key" /> {{ label }}</label>
            </fieldset>
            <label class="block text-sm">専門的な評価・目標・支援内容<textarea v-model="plan.content" required maxlength="3000" :class="inputClass" /></label>
            <ul v-if="plan.hasErrors" role="alert" class="text-sm text-red-800"><li v-for="error in plan.errors" :key="error">{{ error }}</li></ul>
            <button :class="buttonClass" :disabled="plan.processing">計画を保存</button>
          </form>
          <Link v-else-if="data.editable" :href="route('children.support-plans.create', childId)" class="text-sm text-blue-800 underline">個別支援計画を作成する</Link>
        </section>
      </template>
    </main>
  </Layout>
</template>
