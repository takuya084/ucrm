<script setup>
import {useBillingDraft} from '@/billing/useBillingDraft'
import Layout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'

const props = defineProps({month: String, focus: Number, selected: Number, rows: Array, children: Array, staffing: Object, qualifications: Object})
const monthInput = ref(props.month)
const chosen = computed(() => props.rows.find(row => row.usage_id === props.selected))
const sideLabels = {before:'基本支援の前', after:'基本支援の後'}
const activeSides = computed(() => Object.keys(sideLabels).filter(side => chosen.value?.[side] > 0))
const field = 'mt-1 block w-full rounded border-slate-300 text-sm'
const time = minutes => [Math.floor(minutes / 60), minutes % 60].map(value => String(value).padStart(2, '0')).join(':')
const displayTime = value => value?.slice(0, 5)
const duration = value => value == null ? '未確認' : `${value}分`
const range = (start, end) => start && end ? `${displayTime(start)}〜${displayTime(end)}` : '未確認'
const href = (child = null, record = null, month = props.month) => route('billing.extension-support.index', {month, child_id:child || undefined, usage_id:record || undefined, overview:record?1:undefined}) + (record ? '#extension-staffing' : '')
const freshSegment = () => ({staff_id:'', from:'', to:'', required:false, nurse:false})
const values = () => ({
  basis:props.staffing?.basis ?? '', revision:props.staffing?.revision ?? 0, source:props.staffing?.source ?? '',
  sides:Object.fromEntries(activeSides.value.map(side => {
    const saved = props.staffing?.sides?.[side]
    return [side, {start:saved?.start ?? '', end:saved?.end ?? '', segments:saved?.segments.map(({staff_id, from, to, required, nurse}) => ({staff_id, from, to, required, nurse})) ?? [freshSegment()]}]
  })),
})
const form = useForm(values())
useBillingDraft(()=>form.isDirty,()=>form.processing)
watch(() => [props.month, props.selected, props.staffing], () => { monthInput.value = props.month; form.defaults(values()).reset(); form.clearErrors() })
const save = () => form.post(route('billing.extension-support.staffing', props.selected), {preserveScroll:true})
const person = id => props.staffing?.staff.find(staff => staff.id === Number(id))
const shift = id => person(id)?.shift.map(item => [item.work_type, displayTime(item.start)].filter(Boolean).join(' ')).join('、') || '予定の登録なし'
const qualificationsFor = id => person(id)?.qualifications.map(code => props.qualifications[code] ?? code).join('、') || '資格台帳の登録なし'
</script>

<template>
  <Head title="延長支援加算の確認" />
  <Layout>
    <template #header><h1 class="text-xl font-bold">延長支援加算の確認</h1></template>
    <div class="mx-auto max-w-6xl space-y-4 px-4 py-6">
      <FlashMessage />
      <div class="space-y-3 rounded-lg border bg-white p-4 text-sm">
        <label>利用月 <input v-model="monthInput" type="month" class="ml-2 rounded border-slate-300" @change="monthInput && router.get(href(null, null, monthInput))" /></label>
        <p class="text-slate-600">来所・退所を基に延長の候補を表示します。日別実績で、送迎を除いた延長支援の実施と請求対象を確認してください。</p>
        <nav v-if="children.length" aria-label="児童の絞り込み" class="flex flex-wrap gap-2">
          <Link :href="href()" :aria-current="!focus ? 'page' : undefined" class="rounded border px-3 py-2 text-blue-800">全児童</Link>
          <Link v-for="child in children" :key="child.id" :href="href(child.id)" :aria-current="focus === child.id ? 'page' : undefined" class="rounded border px-3 py-2 text-blue-800" :class="{'bg-blue-50 font-semibold':focus===child.id}">{{ child.name ?? '児童名を確認' }}</Link>
        </nav>
      </div>
      <p v-if="!rows.length" class="rounded-lg border bg-white p-4 text-sm text-slate-600">この利用月に確認対象の延長支援はありません。</p>
      <article v-for="(row, index) in rows" tabindex="-1" :id="'extension-'+row.child_id+'-'+(row.date||month)" :key="row.usage_id ?? `claim-${index}`" class="space-y-3 rounded-lg border bg-white p-4 text-sm" :class="{'border-amber-300':row.issues.length}">
        <div class="flex flex-wrap justify-between gap-2">
          <h2 class="font-semibold">{{ row.status === 'aggregate_mismatch' ? '利用月全体' : row.date ?? '利用日を確認' }}　{{ row.name ?? '児童名を確認' }}</h2>
          <span v-if="row.historical" class="text-slate-600">過去の請求記録</span>
        </div>
        <dl v-if="row.usage_id" class="grid grid-cols-2 gap-3 rounded bg-slate-50 p-3 sm:grid-cols-4">
          <div><dt>サービス・日区分</dt><dd>{{ row.service_type === 'jidou' ? '児童発達支援' : row.service_type === 'houday' ? (row.school === null ? '放デイ・日区分未確認' : row.school ? '放デイ・学校日' : '放デイ・学校休業日') : '種別未確認' }}</dd></div>
          <div><dt>基本支援の基準</dt><dd class="font-semibold">{{ duration(row.base_limit) }}</dd></div>
          <div><dt>基本支援の計画</dt><dd>{{ range(row.plan_start, row.plan_end) }}（{{ duration(row.plan_minutes) }}）</dd></div>
          <div><dt>来所・退所</dt><dd>{{ range(row.check_in, row.check_out) }}（{{ duration(row.elapsed) }}）</dd></div>
          <div><dt>計画した延長時間</dt><dd>前 {{ duration(row.planned_before) }}・後 {{ duration(row.planned_after) }}</dd></div>
          <div><dt>記録した延長時間</dt><dd>前 {{ duration(row.before) }}・後 {{ duration(row.after) }}</dd></div>
          <div><dt>計画への保護者同意日</dt><dd>{{ row.agreement_date ?? '未確認' }}</dd></div>
          <div><dt>延長支援の請求コード</dt><dd>{{ row.claimed_codes.join('、') || '明細なし' }}<span v-if="row.expected_code">（算定候補 {{ row.expected_code }}）</span></dd></div>
        </dl>
        <ul v-if="row.issues.length" class="space-y-1 text-amber-950"><li v-for="issue in row.issues" :key="issue">{{ issue }}</li></ul>
        <p v-else-if="row.status === 'uncalculated'" class="text-slate-600">請求計算前</p>
        <p v-else class="text-emerald-800">延長支援の記録と請求コードを照合済み</p>
        <div class="flex flex-wrap gap-4 text-blue-800">
          <Link v-if="row.date" :href="route('usage-records.index',{date:row.date,billing_month:month})" class="underline">日別実績を開く</Link>
          <Link v-if="row.plan_id" :href="route('children.support-plans.show',[row.child_id,row.plan_id])" class="underline">有効な支援計画を確認</Link>
          <Link v-if="row.detail_id" :href="route('billing.details.show',row.detail_id)" class="underline">請求明細を開く</Link>
          <Link v-if="row.status === 'aggregate_mismatch'" :href="route('billing.workflow.index',{month,child_id:row.child_id})" class="underline">請求ボードで再計算</Link>
          <Link v-if="row.usage_id && row.requested" :href="href(row.child_id,row.usage_id)" class="underline">実配置を確認</Link>
        </div>
      </article>
      <section v-if="selected && chosen" id="extension-staffing" class="scroll-mt-20 space-y-4 rounded-lg border bg-white p-4 text-sm" aria-labelledby="extension-staffing-title">
        <h2 id="extension-staffing-title" class="text-base font-semibold">{{ chosen.date }}　{{ chosen.name }}の実配置</h2>
        <p v-if="!staffing">日別実績で実施時間・算定条件を確認してください。</p>
        <template v-else>
          <p v-if="staffing.current && staffing.passes" class="text-emerald-800">延長時間帯の実配置を確認済み</p>
          <p v-else-if="!staffing.current" class="text-amber-950">現在の計画・実績に対応する実配置の記録が必要です。</p>
          <dl v-for="(check,side) in staffing.checks" :key="side" class="rounded border p-3">
            <dt class="font-semibold">{{ sideLabels[side] }}（必要人数 {{ check.required }}人）</dt>
            <dd v-if="check.window_invalid">実施の開始・終了が日別実績の延長分数または計画の時間帯と一致しません。</dd>
            <dd v-else-if="check.passes">記録された時間帯全体で配置を確認できました。</dd>
            <dd v-for="gap in check.gaps" :key="gap.from" class="text-amber-950">{{ time(gap.from) }}〜{{ time(gap.to) }}　従事 {{ gap.count }}人、基準職員 {{ gap.qualified }}人、看護職員 {{ gap.nurses }}人</dd>
          </dl>
          <form v-if="staffing.editable" class="space-y-4 border-t pt-4" @submit.prevent="save">
            <p class="text-slate-600">出勤簿と支援記録を照合し、延長支援に実際に従事した時間を入力してください。休憩・交代・送迎で外れた時間は区切って記録します。</p>
            <label class="block">確認した資料と根拠<textarea v-model="form.source" :class="field" rows="2" maxlength="1000" required /></label>
            <fieldset v-for="side in activeSides" :key="side" class="space-y-2 rounded border p-3">
              <legend class="px-1 font-medium">{{ sideLabels[side] }}（実績 {{ chosen[side] }}分）</legend>
              <div class="grid gap-2 sm:grid-cols-2">
                <label>延長支援の開始<input v-model="form.sides[side].start" :class="field" type="time" required /></label>
                <label>延長支援の終了<input v-model="form.sides[side].end" :class="field" type="time" required /></label>
              </div>
              <div v-for="(entry, index) in form.sides[side].segments" :key="index" class="space-y-2 rounded bg-slate-50 p-3">
                <div class="grid items-end gap-2 sm:grid-cols-[2fr_1fr_1fr_auto]">
                  <label>従事した職員<select v-model.number="entry.staff_id" :class="field" required><option value="" disabled>選択してください</option><option v-for="option in staffing.staff" :key="option.id" :value="option.id">{{ option.name }}</option></select></label>
                  <label>従事開始<input v-model="entry.from" :class="field" type="time" required /></label>
                  <label>従事終了<input v-model="entry.to" :class="field" type="time" required /></label>
                  <button type="button" :aria-label="`従事記録${index+1}を削除`" class="px-2 py-2 text-blue-800 underline" @click="form.sides[side].segments.splice(index, 1)">削除</button>
                </div>
                <p v-if="entry.staff_id" class="text-slate-600">勤務シフト {{ shift(entry.staff_id) }}　／　{{ qualificationsFor(entry.staff_id) }}</p>
                <div class="flex flex-wrap gap-4"><label><input v-model="entry.required" type="checkbox" /> 基準職員として配置</label><label><input v-model="entry.nurse" type="checkbox" /> 看護職員として配置</label></div>
              </div>
              <button type="button" class="rounded border px-3 py-2 text-blue-800" @click="form.sides[side].segments.push(freshSegment())">従事した職員を追加</button>
            </fieldset>
            <ul v-if="form.hasErrors" class="space-y-1 text-red-800" role="alert"><li v-for="(error, key) in form.errors" :key="key">{{ error }}</li></ul>
            <button type="submit" :disabled="form.processing" class="rounded bg-blue-800 px-4 py-2 font-semibold text-white disabled:opacity-50">実配置を保存</button>
          </form>
          <details v-if="staffing.history.length" class="border-t pt-3">
            <summary class="cursor-pointer text-blue-800">確認履歴（{{ staffing.history.length }}件）</summary>
            <ul class="mt-2 space-y-3">
              <li v-for="entry in staffing.history" :key="entry.id" class="border-l-2 pl-3">
                <p>{{ entry.at }}　{{ entry.actor ?? '担当者情報なし' }}</p><p class="whitespace-pre-wrap break-words">{{ entry.source }}</p>
                <div v-for="(side, key) in entry.sides" :key="key">
                  <p>{{ sideLabels[key] }} {{ range(side.start,side.end) }}</p>
                  <ul class="text-slate-600">
                    <li v-for="(person, index) in side.segments" :key="index">{{ person.name }} {{ range(person.from,person.to) }} ／ 勤務シフト {{ person.shift.map(x=>[x.work_type,displayTime(x.start)].filter(Boolean).join(' ')).join('、') || '予定の登録なし' }}</li>
                  </ul>
                </div>
              </li>
            </ul>
          </details>
        </template>
      </section>
    </div>
  </Layout>
</template>
