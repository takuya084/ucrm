<script setup>
import Layout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'

const props = defineProps({month: String, copy: Object, children: Array, selected: Object, common: Array, configured:Boolean, pendingHouseholds:Array, officeBlocked:Boolean, submissionIssues:[Object,Array]})
const monthInput = ref(props.month)
const href = (child = null, month = props.month) => route('billing.board.preflight', {month, child_id: child ?? undefined})
const form = useForm({month: props.month, basis: props.selected?.basis})
watch(() => [props.month, props.selected?.basis], () => {
  monthInput.value = props.month
  form.defaults({month: props.month, basis: props.selected?.basis}).reset()
  form.clearErrors()
})
const record = () => form.post(route('billing.board.preflight.record', props.selected.id), {preserveScroll: true})
const count = (template, value) => template.replace('{count}', value)
const statusClass = {
  clear: 'bg-emerald-50 text-emerald-800',
  review: 'bg-amber-50 text-amber-950',
  unknown: 'bg-slate-100 text-slate-800',
  blocked: 'bg-red-50 text-red-900',
}
const commonScope = f=>['facility','month','system'].includes(f.scope)
const groups = computed(()=>{
  const all=[{heading:props.copy.monthly,findings:props.selected?.monthly??[]},
    ...(props.selected?.days??[]).map(day=>({heading:day.date,...day}))]
  return all.map(group=>{
    const findings=group.findings.filter(f=>props.selected.past||!commonScope(f))
    const level=['blocked','review','unknown'].find(l=>findings.some(f=>f.level===l))
    return {...group,findings,level}
  }).filter(g=>g.findings.length).sort((a,b)=>Number(b.level==='blocked')-Number(a.level==='blocked'))
})
const issues=id=>props.submissionIssues?.[id]??[]
const priority=c=>issues(c.id).length||c.personalLevel==='blocked'?2:affected.value.includes(c.id)?1:0
const individual = computed(()=>props.children.slice().sort((a,b)=>priority(b)-priority(a)||b.personal-a.personal))
const personalLabel=child=>child.past?props.copy.historical:affected.value.includes(child.id)?'上限管理待ち':child.personal?
 (child.personalLevel==='blocked'?'提出保留':'要確認')+' '+child.personal+'件':child.count?'共通項目のみ':'個別の指摘なし'
const affected=computed(()=>props.pendingHouseholds??[])
const capHref=computed(()=>route('billing.workflow.index',{month:props.month,resume_stage:'cap'})+'#households')
const statusLabel=(level)=>({blocked:'提出保留',review:'要確認',unknown:'資料不足',clear:'指摘なし'})[level]
const showAll=ref(false)
watch(()=>[props.month,props.selected?.id],()=>{showAll.value=false})
</script>

<template>
  <Head :title="copy.title" />
  <Layout>
    <template #header><h1 class="text-xl font-bold">{{ copy.title }}</h1></template>
    <div class="mx-auto max-w-5xl space-y-4 px-4 py-6 sm:px-6">
      <FlashMessage />
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <label class="text-sm">{{ copy.month }} <input v-model="monthInput" type="month" class="ml-2 rounded border-slate-300" @change="monthInput && router.get(href(selected?.id, monthInput))" /></label>
        <Link v-if="selected" :href="href()" class="text-sm text-blue-800 underline">{{ copy.children }}</Link>
        <strong v-if="selected">{{selected.name}}</strong>
      </div>
      <section v-if="officeBlocked" role="alert" class="border-l-4 border-red-700 bg-red-50 p-3">
        事業所の問題で提出保留
        <Link class="ml-2 text-blue-900 underline" :href="route('billing.workflow.index',{month,resume_stage:'submission'})+'#billing-blockers'">対応する</Link>
      </section>
      <section v-if="affected.length" role="alert" class="flex flex-wrap items-center justify-between gap-2 border-l-4 border-amber-600 bg-amber-50 p-3">
        <strong>上限管理を確認するまで個別請求を保留 · {{affected.length}}名</strong>
        <Link class="text-blue-900 underline" :href="capHref">世帯を確認</Link>
      </section>
      <section v-if="common?.length" aria-label="事業所と利用月の共通項目" class="divide-y rounded-lg border bg-white text-sm">
        <div v-for="g in common" :key="g.key" class="flex items-center justify-between gap-4 px-4 py-3">
          <div>
            <span class="mr-2 text-slate-600">{{g.system?'連携':g.service==='houday'?'放デイ':'児発'}}</span>
            <strong>{{g.system?(!configured?'P-YOYAKU 未連携':'予約の照合が未完了'):'減算の根拠 '+Object.keys(g.items).length+'件'}}</strong>
            <p class="mt-1 text-slate-700">{{g.blocks?'提出保留':g.system?'予約との比較のみ未確認。実績は変更されません。':'事業所・月の資料を確認。個別の算定結果は別途照合します。'}}</p>
          </div>
          <Link class="shrink-0 py-2 text-blue-800 underline" :href="g.href">{{g.system?'接続状況':'不足一覧'}}</Link>
        </div>
      </section>
      <div v-if="selected && issues(selected.id).length" class="border-l-4 border-red-700 bg-red-50 p-3">
        <div v-for="(issue,i) in issues(selected.id)" :key="i" class="flex flex-wrap justify-between gap-2">
          <strong>提出保留 · {{issue.label}}</strong>
          <Link :href="issue.href" class="text-blue-900 underline">{{issue.direct?'入力欄へ':'確認する'}}</Link>
        </div>
      </div>
      <ul v-if="!selected && children.length" class="divide-y rounded-lg border bg-white">
        <li v-for="child in individual" :key="child.id">
          <Link :href="href(child.id)" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 hover:bg-blue-50">
            <span class="font-medium text-blue-800">{{ child.name }}</span>
            <span v-if="issues(child.id).some(r=>r.direct)" class="text-red-800">提出保留 {{issues(child.id).length}}件</span>
            <span v-else-if="issues(child.id).length" class="text-red-800">提出保留 · {{issues(child.id)[0].label}} {{issues(child.id).length>1?'ほか'+(issues(child.id).length-1)+'件':''}}</span>
            <span v-else class="rounded px-2 py-1 text-sm" :class="child.personal?statusClass[child.personalLevel]:'text-slate-600'">{{personalLabel(child)}}</span>
          </Link>
          <Link v-for="(issue,i) in issues(child.id).filter(r=>r.direct)" :key="i" :href="issue.href" class="block pb-3 px-4 text-right text-blue-800 underline">{{issue.label}} · 入力欄へ</Link>
        </li>
      </ul>
      <p v-else-if="!selected" class="rounded-lg border bg-white p-4 text-sm text-slate-600">{{ copy.child_empty }}</p>
      <template v-else>

        <p v-if="selected.past" class="rounded-lg border bg-white p-4 text-sm text-slate-600">{{ selected.has_result ? copy.historical : copy.historical_missing }}</p>
        <template v-if="selected.has_result">
          <section class="rounded-lg border bg-white p-4" aria-labelledby="preflight-daily">
            <h2 id="preflight-daily" class="mb-2 font-semibold">個別の確認事項</h2>
            <p v-if="!groups.length" class="text-sm text-slate-600">{{selected.days.length?'個別の指摘なし':copy.daily_empty}}</p>
            <div v-for="group in groups" :key="group.heading" class="border-t">
              <details :open="!group.date || group.level==='blocked'">
                <summary class="flex cursor-pointer flex-wrap justify-between gap-2 py-3 text-sm"><span>{{group.heading}}</span><span class="text-amber-900">{{statusLabel(group.level)}} {{group.findings.length}}件</span></summary>
                <ul class="divide-y text-sm">
                  <li v-for="(finding,i) in group.findings" :key="i" class="py-2">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                      <strong>{{finding.area}} <span v-if="finding.level==='blocked'" class="text-red-800">提出保留</span></strong>
                      <Link :href="finding.href" class="py-2 text-blue-800 underline">{{copy.open_source}}</Link>
                    </div>
                    <p>{{finding.reason||finding.message}}</p>
                    <details class="mt-1 text-slate-700"><summary class="cursor-pointer">理由と対応方法</summary>
                      <p v-if="finding.reason&&finding.reason!==finding.message">{{finding.message}}</p><p>{{finding.fix}}</p>
                    </details>
                  </li>
                </ul>
              </details>
            </div>
          </section>
          <section class="text-sm" aria-labelledby="preflight-areas">
            <h3 id="preflight-areas" class="font-medium">{{copy.areas_heading}}</h3>
            <ul class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
              <li v-for="area in selected.areas" :key="area.key" v-show="showAll || area.level!=='clear' || (area.key==='cap' && affected.length)" class="flex">
                <Link v-if="area.level!=='clear'||showAll" :href="area.href" class="rounded border bg-white px-2 py-2 text-blue-800">
                  {{area.label}} · {{area.key==='cap' && affected.length?'世帯確認待ち':statusLabel(area.level)}}
                </Link>
                <span v-else class="text-sm text-slate-500">{{area.label}} · {{area.key==='cap'&&affected.length?'世帯確認待ち':'指摘なし'}}</span>
              </li>
            </ul>
            <button type="button" class="py-2 text-blue-800" :aria-expanded="showAll" @click="showAll=!showAll">{{showAll?'指摘のある分野のみ':'全分野を見る'}}</button>
          </section>
          <form v-if="selected.can_record" class="space-y-2 rounded-lg border bg-white p-4" @submit.prevent="record">
            <p class="text-sm text-slate-700">照合した履歴を残します。未解決の指摘は残ります。</p>
            <p v-if="form.errors.preflight" role="alert" class="text-sm text-red-900">{{ form.errors.preflight }}</p>
            <button type="submit" :disabled="form.processing" class="rounded bg-blue-800 px-4 py-2 text-sm font-medium text-white disabled:opacity-50">{{ copy.record }}</button>
          </form>
        </template>
        <section class="space-y-2 rounded-lg border bg-white p-4" aria-labelledby="preflight-history">
          <h3 id="preflight-history" class="font-semibold">{{ copy.history }}</h3>
          <p v-if="!selected.history.length" class="text-sm text-slate-600">{{ copy.history_empty }}</p>
          <details v-for="entry in selected.history" :key="entry.id" class="rounded border p-3 text-sm">
            <summary class="cursor-pointer">
              {{ entry.at }}　{{ entry.actor ?? copy.actor_missing }}　{{ copy.history_kinds[entry.kind] }}
              <span class="rounded px-2 py-1" :class="statusClass[entry.level]">{{ copy.statuses[entry.level] }}</span>
            </summary>
            <div class="mt-2 space-y-2">
              <p>{{ count(copy.checked_days, entry.days) }}　{{ entry.findings.length ? count(copy.count, entry.findings.length) : copy.findings_empty }}</p>
              <div v-if="entry.monthly_reduction">
                <p class="font-medium">{{ copy.monthly_reduction }}　{{ entry.monthly_reduction.status }}</p>
                <ul v-if="entry.monthly_reduction.rows.length" class="tabular-nums">
                  <li v-for="row in entry.monthly_reduction.rows" :key="row.code">
                    {{ row.code }}
                    <span v-if="row.zero_line_action">{{ row.zero_line_action }}</span>
                    <span v-else>{{ row.units }}{{ copy.unit }}</span>
                  </li>
                </ul>
                <a v-if="entry.monthly_reduction.answer_href" :href="entry.monthly_reduction.answer_href" class="text-blue-800 underline">
                  {{ copy.open_confirmed_reduction_answer }}
                </a>
              </div>
              <div v-if="entry.new_designation" class="space-y-2">
                <p class="font-medium">{{ copy.designation.title }}　{{ entry.new_designation.status }}</p>
                <p v-if="entry.new_designation.configured_date">
                  {{ copy.designation.configured_date }}　{{ entry.new_designation.configured_date }}
                </p>
                <p v-if="entry.new_designation.office_month">
                  {{ copy.designation.office_month }}　{{ entry.new_designation.office_month }}
                </p>
                <template v-for="(evidence, scope) in entry.new_designation.evidence" :key="scope">
                  <p class="font-medium">{{ copy.designation.scopes[scope] }}</p>
                  <dl class="space-y-1">
                    <template v-for="(label, field) in copy.designation.fields" :key="field">
                      <div v-if="evidence[field]" class="flex flex-wrap gap-x-2">
                        <dt>{{ label }}</dt>
                        <dd class="break-all">{{ evidence[field] }}</dd>
                      </div>
                    </template>
                  </dl>
                </template>
              </div>
              <ul v-if="entry.findings.length" class="space-y-2">
                <li v-for="(finding, i) in entry.findings" :key="i">
                  <p class="font-medium">{{ finding.date ?? copy.monthly }}　{{ finding.area }}　{{ copy.statuses[finding.level] }}</p>
                  <p>{{ finding.message }}</p><p v-if="finding.reason && finding.reason !== finding.message">{{ finding.reason }}</p>
                </li>
              </ul>
            </div>
          </details>
        </section>
      </template>
    </div>
  </Layout>
</template>
