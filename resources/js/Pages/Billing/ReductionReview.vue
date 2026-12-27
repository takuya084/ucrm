<script setup>
import {useBillingDraft} from '@/billing/useBillingDraft'
import Layout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import MonthlyReduction from './MonthlyReduction.vue'
import NewDesignationRate from './NewDesignationRate.vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch, nextTick } from 'vue'

const props = defineProps({overview:Boolean, month: String, serviceType: String, labels: Object, children: Array, review: Object, impact: Object, evidence: Object, editable: Boolean, scopeEditable: Boolean, selected: Number, status: Object, monthlyOpen: Array, monthlyCopy: Object, designationOptions: Object, designationHistory: Object})
const month = ref(props.month)
const type = ref(props.serviceType)
const overview = props.overview
const child = ref(overview?'':props.selected ?? '')
const monthlyDifferences = computed(() => props.status?.editable
  ? props.status.decision?.missing?.[props.month]?.monthly_lines
  : null)
const filter = () => router.get(route('billing.reductions.index'), {month: month.value, service_type: type.value, child_id: child.value || undefined})
const inputClass = 'mt-1 block w-full rounded border-slate-300 text-sm'
const button = 'rounded bg-blue-800 px-4 py-2 text-sm font-medium text-white disabled:opacity-50'
const scopeValues = () => ({designation: 'unknown', units: '', capacity: '', open_days: '', complete: false, reference: '', ...props.review.profile})
const scope = useForm(scopeValues())
const editing = ref(null)
const confirmation = useForm({result: '', reason: '', reference: ''})
const finding = useForm({
  kind: '', child_id: null, state: 'unknown', first_month: '', resolved_month: '', reference: '',
  staff_kind: '', required_fte: '', actual_fte: '', staff_exception: 'unknown',
})
const ordered=computed(()=>props.review.findings.filter(r=>!props.selected||props.overview||!r.scope_id||r.scope_id===props.selected)
  .sort((a,b)=>Number(!!a.scope_id)-Number(!!b.scope_id)||Number(b.unknown)-Number(a.unknown)))
const officeMissing=computed(()=>ordered.value.filter(r=>!r.scope_id&&r.unknown))
// この利用月・サービス種別で不足している根拠を1か所にまとめる（各欄の判定値をそのまま数えるだけ）
const childMissing=computed(()=>ordered.value.filter(r=>r.scope_id&&r.unknown))
const gaps=computed(()=>[
  props.review.gaps?.scope&&{key:'scope',label:'当月の指定・実績 1件',href:'#reduction-scope'},
  props.review.gaps?.rolling&&{key:'capacity',label:'前3か月 '+missingMonths.value.length+'か月分＋期間判定 1件',href:'#reduction-capacity'},
  officeMissing.value.length&&{key:'office',label:'事業所の項目 '+officeMissing.value.length+'件',href:'#reduction-office'},
  childMissing.value.length&&{key:'children',label:'児童別 '+childMissing.value.length+'件',href:'#reduction-office'},
].filter(Boolean))
const missingMonths=computed(()=>Object.keys(props.review.gaps??{}).filter(k=>/^rolling_\d{4}-\d{2}$/.test(k)).map(k=>k.slice(8)))
const name = id => props.children.find(child => child.id === Number(id))?.name ?? '対象児童'
const formatNumber = number => new Intl.NumberFormat('ja-JP').format(number)
const save = (form, operation, onSuccess) => form
  .transform(values => ({...values, month: props.month, service_type: props.serviceType}))
  .post(route('billing.reductions.' + operation), {preserveScroll: true, onSuccess})
const findingStatus = row => row.unknown ? '根拠未登録' : row.rate ? '減算対象' : '当月の減算なし'
let originalFinding
const mayChangeFinding=useBillingDraft(()=>editing.value&&JSON.stringify(finding.data())!==originalFinding,()=>finding.processing)
useBillingDraft(()=>scope.isDirty||confirmation.isDirty,()=>scope.processing||confirmation.processing)
function edit(row) {
  if(!mayChangeFinding())return
  editing.value = row
  finding.reset()
  finding.clearErrors()
  Object.assign(finding, {kind: row.kind, child_id: row.scope_id || null, ...row.fact})
  originalFinding=JSON.stringify(finding.data())
  nextTick(()=>document.querySelector('#finding-edit select')?.focus())
}
watch(() => [props.month, props.serviceType, props.selected], () => {
  scope.defaults(scopeValues()).reset()
  editing.value = null
  confirmation.reset()
  confirmation.clearErrors()
})
function submitConfirmation() {
  confirmation.transform(values => ({...values, month: props.month, service_type: props.serviceType, child_id: props.selected, basis: props.status.basis}))
    .post(route('billing.reductions.confirm'), {preserveScroll: true, onSuccess: () => confirmation.reset()})
}
const designation = {
  standard: '通常類型', center: '児童発達支援センター', severe: '主として重症心身障害児を通わせる事業所',
  medical: '医療型・旧医療型等', multi_functional: '多機能型', other: 'その他', unknown: '未確認',
}
const source = {
  staff: '指定上の必要数、資格、常勤換算と勤務実績を確認してください。シフト上の出勤人数は参考情報です。',
  manager: '指定上の児発管の任用、配置、欠如の発生月と解消月を確認してください。',
  plan: '児発管の指揮と作成手続、説明・同意を確認してください。',
  bcp: '感染症・災害の計画と、計画に沿った措置の実施を確認してください。',
  abuse: '委員会、研修、担当者配置を確認してください。',
  restraint: '必要な記録、委員会、指針、研修を確認してください。',
  evaluation: '自己評価と保護者評価の公表および指定権者への届出を確認してください。',
  programme: '事業所全体の5領域の支援プログラムの公表と、指定権者への届出を確認してください。',
  publication: '障害児通所支援の情報公表制度への報告状況を確認してください。',
}
</script>

<template>
  <Head title="減算の確認" />
  <Layout has-board-link>
    <template #header="{boardReturn}">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h1 class="text-xl font-bold">減算の確認</h1>
        <Link v-if="!boardReturn" :href="route('billing.workflow.index', {month: props.month})" class="text-sm text-blue-800 underline">請求ボードへ戻る</Link>
      </div>
    </template>
    <main class="mx-auto max-w-6xl space-y-5 px-4 py-5">
      <FlashMessage />
      <form class="flex flex-wrap items-end gap-3 rounded-lg border bg-white p-4" @submit.prevent="filter">
        <label class="text-sm">利用月<input v-model="month" type="month" required :class="inputClass" /></label>
        <label class="text-sm">サービス種別<select v-model="type" :class="inputClass">
          <option value="houday">放課後等デイサービス</option><option value="jidou">児童発達支援</option>
        </select></label>
        <label class="text-sm">児童<select v-model="child" :class="inputClass">
          <option value="">一覧</option><option v-for="item in children" :key="item.id" :value="item.id">{{ item.name }}</option>
        </select></label>
        <button :class="button">表示する</button>
      </form>

      <section v-if="monthlyOpen.length" class="rounded-lg border bg-white p-4">
        <h2 class="font-semibold">{{ monthlyCopy.open }}</h2>
        <ul class="mt-2 space-y-2 text-sm">
          <li v-for="item in monthlyOpen" :key="item.id">
            <Link :href="route('billing.reductions.index',{month:props.month,service_type:serviceType,child_id:item.id})+(item.state === 'designation' ? '#new-designation-rate' : '#monthly-reduction')" class="font-medium text-blue-800 underline">{{ item.name }}</Link>
            <p class="text-slate-700">{{ monthlyCopy.states[item.state] }}</p>
          </li>
        </ul>
      </section>
      <NewDesignationRate v-if="review.new_designation"
        :key="[month, serviceType, selected, review.new_designation.revision, status?.designation_rate?.revision, status?.designation_rate?.basis].join(':')"
        :month="props.month" :service-type="serviceType" :child="selected" :office="review.new_designation"
        :child-rate="status?.designation_rate" :options="designationOptions" :history="designationHistory"
        :editable="editable" :child-editable="status?.editable" />
      <MonthlyReduction v-if="status && (status.monthly?.state && !['none','designation'].includes(status.monthly.state) || status.monthly_history.length || monthlyDifferences)"
        :key="month+'-'+serviceType+'-'+selected" :copy="monthlyCopy" :month="props.month" :service-type="serviceType" :child="selected"
        :plan="status.monthly?.state === 'designation' ? null : status.monthly" :history="status.monthly_history" :editable="status.editable"
        :line-differences="monthlyDifferences" />

      <section v-if="status" class="space-y-3 rounded-lg border bg-white p-4">
        <h2 class="font-semibold">{{ name(selected) }}の請求前確認</h2>
        <p class="text-sm" role="status">{{ !Object.keys(status.unknowns).length ? '自動判定済み' : status.valid ? '担当者確認済み' : status.history.length ? '判定根拠が変わったため再確認が必要' : '判定不能' }}</p>
        <ul v-if="Object.keys(status.unknowns).length" class="space-y-1 text-sm text-amber-900">
          <li v-for="(reason, key) in status.unknowns" :key="key">
            <Link v-if="key.startsWith('rolling_')" :href="route('billing.reductions.index',{month:key.slice(8),service_type:serviceType})+'#reduction-scope'" class="underline">{{ reason }}</Link>
            <a v-else :href="key === 'scope' || key === 'rolling' ? '#reduction-scope' : '#reduction-finding-'+key+(key === 'plan' ? '-'+selected : '-0')" class="underline">{{ reason }}</a>
          </li>
        </ul>
        <ul v-if="status.decision?.missing && Object.keys(status.decision.missing).length" class="space-y-1 rounded bg-amber-50 p-3 text-sm text-amber-950">
          <li v-for="(item, date) in status.decision.missing" :key="date">
            {{ date }}　<a v-if="item.monthly_lines && monthlyDifferences" href="#monthly-reduction" class="underline">{{ monthlyCopy.expected_rows }}</a>
            <a v-else-if="item.state === 'designation'" href="#new-designation-rate" class="underline">{{ monthlyCopy.states.designation }}</a>
            <template v-else>{{ item.state === 'recalculate' ? '明細の再計算が必要です。'+(item.expected ? '対象コード '+item.expected : '') : item.state === 'monthly_review' ? monthlyCopy.monthly_pending : item.state === 'scope' ? '不足は確認されています。指定類型・提供単位に対応する減算と正式コードを確認するまで確定できません。' : 'この減算に対応する正式な請求コードを照合できません。確定は保留されます。' }}</template>
          </li>
        </ul>
        <form v-if="status.editable && Object.keys(status.unknowns).length && !status.valid" class="space-y-3 rounded border bg-slate-50 p-3" @submit.prevent="submitConfirmation">
          <label class="block text-sm">確認結果<select v-model="confirmation.result" required :class="inputClass">
            <option value="" disabled>結果を選択</option><option value="no_additional_reduction">未判定の項目について、追加の減算は不要と資料で確認した</option>
          </select></label>
          <p class="text-sm text-slate-700">資料で減算対象と確認できた項目に、不足と発生月を登録します。</p>
          <label class="block text-sm">判断根拠<textarea v-model="confirmation.reason" required minlength="12" maxlength="1000" :class="inputClass" /></label>
          <label class="block text-sm">参照資料（資料名・年月・照会記録など）<input v-model="confirmation.reference" required minlength="5" maxlength="500" :class="inputClass" /></label>
          <ul v-if="confirmation.hasErrors" role="alert" class="text-sm text-red-800"><li v-for="error in confirmation.errors" :key="error">{{ error }}</li></ul>
          <button :class="button" :disabled="confirmation.processing">確認根拠を記録</button>
        </form>
        <details v-if="status.history.length" class="text-sm">
          <summary class="cursor-pointer font-medium">確認履歴（{{ status.history.length }}件）</summary>
          <ol class="mt-2 divide-y rounded border">
            <li v-for="row in status.history" :key="row.id" class="space-y-1 p-3">
              <p>{{ row.at }} ／ {{ row.reviewer }} ／ 追加減算不要</p>
              <p>判断根拠　{{ row.reason }}</p><p>参照資料　{{ row.reference }}</p>
              <ul class="text-xs text-slate-700"><li v-for="(gap,key) in row.unknowns" :key="key">{{ gap }}</li></ul>
            </li>
          </ol>
        </details>
      </section>

      <nav v-if="gaps.length" aria-label="未登録の根拠" data-testid="reduction-gaps" class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-950">
        <strong>未登録の根拠 · 共通 {{Object.keys(review.gaps??{}).length+officeMissing.length}}件</strong>
        <a v-for="gap in gaps" :key="gap.key" :href="gap.href" class="py-1 underline underline-offset-4">{{gap.label}}</a>
      </nav>
      <section id="reduction-scope" class="scroll-mt-24 space-y-3 rounded-lg border bg-white p-4">
        <h2 class="font-semibold">指定内容と利用実績</h2>
        <p v-if="!review.supported" class="text-sm text-amber-900">{{review.gaps?.scope||'対象年度・指定類型・単位・定員を確認してください。'}}</p>
        <form v-if="scopeEditable" class="space-y-3" @submit.prevent="save(scope, 'scope')">
          <label class="block text-sm">指定類型<select v-model="scope.designation" :class="inputClass">
            <option v-for="(label, value) in designation" :key="value" :value="value">{{ label }}</option>
          </select></label>
          <div v-if="scope.designation !== 'unknown'" class="grid gap-3 sm:grid-cols-2">
            <label class="text-sm">サービス提供単位数<input v-model="scope.units" type="number" min="1" :required="scope.designation === 'standard'" :class="inputClass" /></label>
            <label class="text-sm">指定定員<input v-model="scope.capacity" type="number" min="1" required :class="inputClass" /></label>
            <label class="text-sm">月間の開所日数<input v-model="scope.open_days" type="number" min="0" max="31" required :class="inputClass" /></label>
            <label class="block text-sm sm:col-span-2"><input v-model="scope.complete" type="checkbox" /> 月終了後に、営業日と全利用者の出席実績を照合した</label>
          </div>
          <label class="block text-sm">確認資料（指定通知・開所日台帳など）<input v-model="scope.reference" required maxlength="500" :class="inputClass" /></label>
          <ul v-if="scope.hasErrors" role="alert" class="text-sm text-red-800"><li v-for="error in scope.errors" :key="error">{{ error }}</li></ul>
          <button :class="button" :disabled="scope.processing">指定内容を保存</button>
        </form>
        <p v-else-if="review.profile" class="text-sm text-slate-600">指定定員 {{ review.profile.capacity ?? '未確認' }} ／ 開所 {{ review.profile.open_days ?? '未確認' }}日 ／ {{ review.profile.reference }}</p>
      </section>

      <section id="reduction-capacity" class="scroll-mt-24 space-y-3 rounded-lg border bg-white p-4">
        <h2 class="font-semibold">定員の超過と減算の判定</h2>
        <details class="text-sm text-slate-700">
          <summary class="cursor-pointer">基準の計算方法</summary>
          <p class="mt-1">日別は定員50人以下で定員の150%、51人以上で「定員＋25＋（定員−50）×25%」を超えた日が対象です。</p>
          <p>直近3か月は、定員11人以下で「（定員＋3）×開所日数」、12人以上で「定員×開所日数×125%」を延べ利用人数が上回ると当月が対象です。</p>
        </details>
        <p v-if="review.rolling" class="text-sm">過去3か月（{{ review.rolling.months.join('、') }}）の延べ利用 {{ review.rolling.attendance }}人 ／ 上限 {{ review.rolling.limit }}人 ／ {{ review.rolling.applied ? '当月の減算対象' : '当月の減算なし' }}</p>
        <p v-else class="text-sm text-amber-900">前3か月の根拠不足 · {{missingMonths.join("、")}} の指定定員・開所日・出席数を確認</p>
        <div v-if="review.dayRows.length" class="overflow-x-auto">
          <table class="w-full text-left text-sm">
            <thead class="bg-slate-50"><tr><th class="p-2">利用日</th><th class="p-2">出席</th><th class="p-2">定員</th><th class="p-2">定員の超過</th><th class="p-2">日別減算の基準</th><th class="p-2">日別判定</th></tr></thead>
            <tbody class="divide-y"><tr tabindex="-1" :id="'reduction-'+row.date" v-for="row in review.dayRows" :key="row.date">
              <th scope="row" class="p-2 font-medium">{{ row.date }}</th><td class="p-2">{{ row.attendance }}人</td><td class="p-2">{{ row.capacity ?? '未確認' }}</td>
              <td class="p-2">{{ row.above_capacity === null ? '未確認' : row.above_capacity ? '超過あり' : '超過なし' }}</td>
              <td class="p-2">{{ row.limit === null ? '未確認' : row.limit + '人を超える' }}</td>
              <td class="p-2">{{ row.applied === null ? '未確認' : row.applied ? '減算対象' : '減算なし' }}</td>
            </tr></tbody>
          </table>
        </div>
      </section>

      <section id="reduction-office" class="scroll-mt-24 space-y-3 rounded-lg border bg-white p-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h2 class="font-semibold">事業所共通 · 未登録 {{officeMissing.length}}件</h2>
          <Link :href="route('operation-records.index')" class="text-sm text-blue-800 underline">運営記録を開く</Link>
        </div>
        <details class="text-sm text-slate-700">
          <summary class="cursor-pointer">UCRM内の参考記録</summary>
          <ul class="mt-2 space-y-1">
            <li>BCP策定日 {{ Object.values(evidence.bcp).map(date => String(date).slice(0, 10)).join('、') || '記録なし' }}</li>
            <li>直近1年の委員会・研修 {{ evidence.committees.reduce((sum, row) => sum + Number(row.total), 0) }}件</li>
            <li>自己評価公表日 {{ evidence.evaluation?.published_at?.slice(0, 10) || '記録なし' }}</li>
          </ul>
        </details>
        <ul class="divide-y">
          <li v-for="(row,i) in ordered"  :key="row.kind + ':' + row.scope_id" :id="'reduction-finding-'+row.kind+'-'+row.scope_id" class="scroll-mt-24 grid gap-2 py-3 text-sm sm:grid-cols-[minmax(0,1fr)_12rem_auto]">
            <div>
              <h3 v-if="row.scope_id&&!ordered[i-1]?.scope_id" class="mb-2 font-bold">児童別</h3>
              <p class="font-medium">{{ labels[row.kind] }}<span v-if="row.scope_id"> ／ {{ name(row.scope_id) }}</span></p>

              <p v-if="row.fact?.reference" class="mt-1 whitespace-pre-wrap text-xs text-slate-600">{{ row.fact.reference }}</p>
            </div>
            <div><p :class="row.unknown || row.rate ? 'text-amber-900' : 'text-slate-700'">{{ findingStatus(row) }}<span v-if="row.rate"> ／ 基本報酬 {{ row.rate }}%</span></p>
              <p v-if="row.start" class="text-xs text-slate-600">{{ row.start }}〜{{ row.end ?? '解消月未確認' }}</p></div>
            <button v-if="editable" type="button" class="justify-self-start text-blue-800 underline" @click="edit(row)">確認を記録</button>
          </li>
        </ul>
        <form id="finding-edit" v-if="editing" class="space-y-3 rounded border bg-slate-50 p-3" @submit.prevent="save(finding, 'finding', () => editing = null)">
          <h3 class="font-medium">{{ labels[editing.kind] }}<span v-if="editing.scope_id"> ／ {{ name(editing.scope_id) }}</span></h3>
          <p class="text-sm text-slate-700">{{source[editing.kind]}}</p>
          <label class="block text-sm">根拠確認の結果<select v-model="finding.state" :class="inputClass">
            <option value="unknown">判定不能</option><option value="compliant">当月の要件を満たす</option><option value="deficient">不足・未実施を確認した</option>
          </select></label>
          <div v-if="finding.state === 'deficient'" class="grid gap-3 sm:grid-cols-2">
            <label class="text-sm">不足・未実施の発生月<input v-model="finding.first_month" type="month" required :class="inputClass" /></label>
            <label class="text-sm">解消月（解消済みのとき）<input v-model="finding.resolved_month" type="month" :class="inputClass" /></label>
            <template v-if="editing.kind === 'staff'">
              <label class="text-sm">不足した要件<select v-model="finding.staff_kind" required :class="inputClass">
                <option value="" disabled>選択</option><option value="count">員数</option><option value="assignment">常勤・専従など配置要件</option>
              </select></label>
              <template v-if="finding.staff_kind === 'count'">
                <label class="text-sm">欠如発生月の必要数（1.00人＝100）<input v-model="finding.required_fte" type="number" min="1" required :class="inputClass" /></label>
                <label class="text-sm">欠如発生月の実績（1.00人＝100）<input v-model="finding.actual_fte" type="number" min="0" required :class="inputClass" /></label>
                <label class="text-sm">1割以内の欠如に係る猶予特例<select v-model="finding.staff_exception" :class="inputClass">
                  <option value="unknown">未確認</option><option value="standard">通常の取扱いを確認</option><option value="granted">猶予適用を資料で確認</option>
                </select></label>
              </template>
            </template>
          </div>
          <label class="block text-sm">確認資料・判断理由<textarea v-model="finding.reference" required maxlength="500" :class="inputClass" /></label>
          <ul v-if="finding.hasErrors" role="alert" class="text-sm text-red-800"><li v-for="error in finding.errors" :key="error">{{ error }}</li></ul>
          <div class="flex gap-3"><button :class="button" :disabled="finding.processing">確認結果を保存</button><button type="button" class="text-sm underline" @click="mayChangeFinding() && (editing = null)">取り消す</button></div>
        </form>
      </section>

      <section v-if="Object.keys(review.affected).length" class="space-y-3 rounded-lg border bg-white p-4">
        <h2 class="font-semibold">請求への影響</h2>
        <p class="text-sm text-slate-600">確認済みの減算による基本報酬の概算です。正式額は当月のサービスコードと明細で照合します。</p>
        <div v-for="(days, child) in review.affected" :key="child" class="border-t pt-3 text-sm">
          <h3 class="font-medium">{{ name(child) }}</h3>
          <p v-if="impact[child]">日別コード分の概算 {{ formatNumber(impact[child].units) }}単位減（約 {{ formatNumber(Math.floor(impact[child].yen)) }}円）</p>
          <p v-else>比較できる請求明細がありません。</p>
          <ul class="mt-1 space-y-1">
            <li v-for="(day, date) in days" :key="date">
              {{ date }}　{{ Object.entries(day.causes).map(([kind, rate]) => labels[kind] + ' 基本報酬' + rate + '%').join('、') }}
              <span v-if="day.alternatives.length" class="text-amber-900"> ／ 同率の重複は一方を請求に適用</span>
              <span v-if="impact[child]?.days[date]" class="block text-xs text-slate-600">基本 {{ impact[child].days[date].before }}単位 × {{ Object.values(impact[child].days[date].rates).map(rate => rate+'%').join(' × ') }} → 約{{ impact[child].days[date].after }}単位（割合を掛けるたびに四捨五入）</span>
            </li>
          </ul>
        </div>
      </section>
    </main>
  </Layout>
</template>
