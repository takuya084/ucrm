<script setup>
import Layout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { Head, Link, router, useForm } from '@inertiajs/vue3'
import { computed, ref, watch } from 'vue'

const props = defineProps({month: String, copy: Object, children: Array, selected: Object})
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
const groups = computed(() => [
  ...(props.selected?.monthly?.length ? [{heading: props.copy.monthly, findings: props.selected.monthly}] : []),
  ...(props.selected?.days ?? []).map(day => ({heading: day.date, ...day})),
])
const firstFinding=computed(()=>{
  const priority=['blocked','review','unknown']
  return groups.value.flatMap((group,g)=>group.findings.map((finding,i)=>({group,g,finding,i})))
    .filter(({finding})=>priority.includes(finding.level))
    .sort((a,b)=>priority.indexOf(a.finding.level)-priority.indexOf(b.finding.level))[0]
})
function showFinding({g,i}){
  const target=document.getElementById('finding-'+g+'-'+i)
  target.closest('details').open=true
  target.scrollIntoView({block:'center'})
  target.focus({preventScroll:true})
}
</script>

<template>
  <Head :title="copy.title" />
  <Layout>
    <template #header><h1 class="text-xl font-bold">{{ copy.title }}</h1></template>
    <div class="mx-auto max-w-5xl space-y-4 px-4 py-6 sm:px-6">
      <FlashMessage />
      <div class="flex flex-wrap items-center gap-x-4 gap-y-2 rounded-lg border bg-white p-4">
        <label class="text-sm">{{ copy.month }} <input v-model="monthInput" type="month" class="ml-2 rounded border-slate-300" @change="monthInput && router.get(href(selected?.id, monthInput))" /></label>
        <Link v-if="selected" :href="href()" class="text-sm text-blue-800 underline">{{ copy.children }}</Link>
        <p class="basis-full text-sm text-slate-600">{{ copy.intro }}</p>
      </div>
      <ul v-if="!selected && children.length" class="divide-y rounded-lg border bg-white">
        <li v-for="child in children" :key="child.id">
          <Link :href="href(child.id)" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 hover:bg-blue-50">
            <span class="font-medium text-blue-800 underline">{{ child.name }}</span>
            <span v-if="child.past" class="text-sm text-slate-600">{{ copy.historical }}</span>
            <span v-else class="rounded px-2 py-1 text-sm" :class="statusClass[child.level]">{{ copy.statuses[child.level] }}<span v-if="child.count"> · {{ count(copy.count, child.count) }}</span></span>
          </Link>
        </li>
      </ul>
      <p v-else-if="!selected" class="rounded-lg border bg-white p-4 text-sm text-slate-600">{{ copy.child_empty }}</p>
      <template v-else>
        <h2 class="text-lg font-semibold">{{ selected.name }}</h2>
        <p v-if="selected.past" class="rounded-lg border bg-white p-4 text-sm text-slate-600">{{ selected.has_result ? copy.historical : copy.historical_missing }}</p>
        <template v-if="selected.has_result">
          <div v-if="firstFinding && !selected.past" class="rounded-lg border-l-4 border-blue-800 bg-blue-50 p-4">
            <p class="font-semibold">{{ copy.first_check }}　{{ firstFinding.group.heading }}　{{ firstFinding.finding.area }}</p>
            <button class="mt-2 rounded bg-blue-800 px-4 py-3 text-sm font-medium text-white" type="button" @click="showFinding(firstFinding)">{{ copy.show_check }}</button>
          </div>
          <section class="rounded-lg border bg-white p-4" aria-labelledby="preflight-areas">
            <h3 id="preflight-areas" class="font-semibold">{{ copy.areas_heading }}</h3>
            <ul class="mt-3 grid gap-x-5 gap-y-2 sm:grid-cols-2">
              <li v-for="area in selected.areas" :key="area.key" class="flex flex-wrap items-center justify-between gap-2 rounded border px-3 py-2 text-sm">
                <Link :href="area.href" class="text-blue-800 underline">{{ area.label }}</Link>
                <span class="rounded px-2 py-1" :class="statusClass[area.level]">{{ copy.statuses[area.level] }}</span>
              </li>
            </ul>
          </section>
          <section class="space-y-2 rounded-lg border bg-white p-4" aria-labelledby="preflight-daily">
            <h3 id="preflight-daily" class="font-semibold">{{ copy.daily }}</h3>
            <p v-if="!selected.days.length" class="text-sm text-slate-600">{{ copy.daily_empty }}</p>
            <div v-for="(group,g) in groups" :key="group.heading" class="rounded border">
              <details v-if="group.findings.length" :open="!group.date || group.level === 'blocked'">
                <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm font-medium">
                  <span>{{ group.heading }}</span>
                  <span v-if="group.level" class="rounded px-2 py-1" :class="statusClass[group.level]">{{ copy.statuses[group.level] }}</span>
                </summary>
                <ul class="divide-y border-t px-3 text-sm">
                  <li v-for="(finding, i) in group.findings" :key="i" :id="'finding-'+g+'-'+i" tabindex="-1" class="space-y-1 py-2 focus:ring-2" >
                    <span class="font-medium">{{ finding.area }}</span>
                    <span class="ml-2 rounded px-2 py-1" :class="statusClass[finding.level]">{{ copy.statuses[finding.level] }}</span>
                    <p>{{ finding.message }}</p>
                    <p v-if="finding.reason && finding.reason !== finding.message" class="text-slate-700">{{ finding.reason }}</p>
                    <p class="text-slate-700">{{ finding.fix }}</p>
                    <Link :href="finding.href" class="inline-block text-blue-800 underline">{{ copy.open_source }}</Link>
                  </li>
                </ul>
              </details>
              <div v-else class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                <span>{{ group.heading }}</span>
                <span class="rounded px-2 py-1" :class="statusClass.clear">{{ copy.statuses.clear }}</span>
              </div>
            </div>
          </section>
          <form v-if="selected.can_record" class="space-y-2 rounded-lg border bg-white p-4" @submit.prevent="record">
            <p class="text-sm text-slate-700">{{ copy.record_hint }}</p>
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
