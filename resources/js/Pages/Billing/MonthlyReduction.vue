<script setup>
import {Link, useForm} from '@inertiajs/vue3'
import {watch} from 'vue'

const props = defineProps({copy: Object, month: String, serviceType: String, child: Number, plan: Object, history: Array, editable: Boolean, lineDifferences: Object})
const initial = () => ({
  authority: '', answered_by: '', answer_date: '', reference: '', reason: '',
  amounts: Object.fromEntries(Object.keys(props.plan?.codes ?? {}).map(code => [code, ''])),
  zero_line_actions: {},
})
const form = useForm(initial())
watch(() => [props.plan?.basis, props.plan?.revision], () => form.defaults(initial()).reset())
const submit = () => form.transform(values => ({
  ...values, month: props.month, service_type: props.serviceType, child_id: props.child,
  basis: props.plan.basis, revision: props.plan.revision,
  zero_line_actions: Object.fromEntries(Object.entries(values.zero_line_actions).filter(([code]) => values.amounts[code] === 0)),
})).post(route('billing.reductions.monthly-resolution'), {preserveScroll:true})
const input = 'mt-1 block w-full rounded border-slate-300 text-sm'
</script>

<template>
  <section id="monthly-reduction" aria-labelledby="monthly-reduction-title" class="scroll-mt-24 space-y-4 rounded-lg border bg-white p-4 text-sm">
    <h2 id="monthly-reduction-title" class="font-semibold">{{ copy.title }}</h2>
    <div v-if="lineDifferences && editable" class="space-y-2 rounded border border-amber-300 bg-amber-50 p-3">
      <p role="status">{{ copy.states.recalculate }}</p>
      <ul class="space-y-2">
        <li v-for="(difference, code) in lineDifferences" :key="code" class="tabular-nums">
          <p class="font-medium">{{ code }}</p>
          <p>{{ copy.saved_lines }}　<span v-if="!difference.saved_rows.length">{{ copy.line_missing }}</span></p>
          <ul v-if="difference.saved_rows.length">
            <li v-for="(row, index) in difference.saved_rows" :key="index">
              {{ row.units }}{{ copy.unit }} × {{ row.count }}{{ copy.count_unit }}（{{ copy.line_total }} {{ row.total }}{{ copy.unit }}）
            </li>
          </ul>
          <p>{{ copy.expected_line }}　{{ difference.units_if_recalculated === null ? copy.line_omitted : difference.units_if_recalculated + copy.unit }}</p>
          <p v-if="difference.wrong_master">{{ copy.wrong_master }}</p>
        </li>
      </ul>
      <Link :href="route('billing.workflow.index',{month,child_id:child})" class="text-blue-800 underline">{{ copy.recalculate }}</Link>
    </div>
    <template v-if="plan && plan.state !== 'none'">
      <p role="status" :class="plan.state === 'automatic' || plan.state === 'manual' ? 'text-slate-700' : 'text-amber-950'">{{ copy.states[plan.state] }}</p>
      <ul v-if="plan.state === 'ambiguous'" class="list-disc space-y-1 pl-5 text-amber-950">
        <li v-for="cause in plan.uncertainty" :key="cause">{{ copy.uncertainty[cause] }}</li>
      </ul>
      <p v-if="plan.stale" class="text-amber-950">{{ copy.recheck }}</p>
      <div v-if="Object.keys(plan.rows).length" class="space-y-1">
        <p class="font-medium">{{ copy.expected_rows }}</p>
        <ul><li v-for="(row,code) in plan.rows" :key="code">{{ row.name }}（{{ code }}） {{ row.units }}{{ copy.unit }}</li></ul>
      </div>
      <div v-if="plan.base_impact" class="space-y-1">
        <p class="font-medium">月単位減算による基本報酬の変化（参考）</p>
        <p class="tabular-nums">適用前 {{ plan.base_impact.before_yen.toLocaleString('ja-JP') }}円 → 適用後 {{ plan.base_impact.after_yen.toLocaleString('ja-JP') }}円（{{ plan.base_impact.difference_yen.toLocaleString('ja-JP') }}円減）</p>
        <p class="text-slate-600">対象の基本報酬のみを単価で換算した金額です。加算や利用者負担額を含む請求全体は、再計算後の明細で確認してください。</p>
      </div>
      <div v-if="plan.candidates.length" class="space-y-3">
        <p class="text-slate-700">{{ copy.candidate_help }}</p>
        <details class="rounded border p-3">
          <summary class="cursor-pointer font-medium">{{ copy.base_sum }} {{ plan.base_units }}{{ copy.unit }}</summary>
          <table class="mt-2 w-full text-left tabular-nums">
            <thead><tr><th scope="col">{{ copy.date }}</th><th scope="col">{{ copy.code }}</th><th scope="col" class="text-right">{{ copy.base }}</th></tr></thead>
            <tbody>
              <tr v-for="day in plan.days" :key="day.date">
                <td>{{ day.date }}</td>
                <td>
                  {{ day.code }}
                  <span v-if="day.ordinary_code" class="block text-slate-600">{{ copy.ordinary_code }} {{ day.ordinary_code }}</span>
                </td>
                <td class="text-right">{{ day.units }}{{ copy.unit }}</td>
              </tr>
            </tbody>
          </table>
        </details>
        <div class="flex flex-wrap gap-x-5 gap-y-2">
          <p v-for="(range, code) in plan.differences" :key="code">{{ plan.codes[code].label }} {{ code }}　{{ copy.difference }} {{ range.max - range.min }}{{ copy.unit }}</p>
        </div>
        <details v-for="(candidate, index) in plan.candidates" :key="index" class="rounded border p-3" :open="plan.candidates.length===1">
          <summary class="cursor-pointer font-medium">{{ copy.candidate }} {{ index + 1 }}　{{ copy.bases[candidate.basis] }} ／ {{ copy.roundings[candidate.rounding] }}</summary>
          <p class="mt-2 text-slate-600">{{ copy.step }}　{{ candidate.equivalent }}通りで同じ単位数</p>
          <ol class="mt-1 list-decimal space-y-1 pl-5 tabular-nums">
            <li v-for="step in candidate.steps" :key="step.code">
              {{ plan.codes[step.code].label }}（{{ step.code }}・{{ step.percent }}%）
              {{ copy.before }} {{ step.before }} → {{ copy.after }} {{ step.after }} ／ {{ copy.deduction }} {{ step.before - step.after }}{{ copy.unit }}
            </li>
          </ol>
          <div v-if="candidate.approaches.length > 1" class="mt-2 text-slate-600">
            <p>{{ copy.approaches }}</p>
            <ul><li v-for="(approach,i) in candidate.approaches" :key="i">{{ copy.bases[approach.basis] }} ／ {{ copy.roundings[approach.rounding] }}</li></ul>
          </div>
        </details>
      </div>
      <form v-if="editable && ['ambiguous','manual'].includes(plan.state)" class="grid gap-3 rounded border bg-slate-50 p-3 sm:grid-cols-2" @submit.prevent="submit">
        <label>{{ copy.authority }}<select v-model="form.authority" :class="input" required><option value="" disabled></option><option v-for="(name,key) in copy.authorities" :key="key" :value="key">{{ name }}</option></select></label>
        <label>{{ copy.answer_date }}<input v-model="form.answer_date" :class="input" type="date" required /></label>
        <label>{{ copy.answer_from }}<input v-model="form.answered_by" :class="input" minlength="3" maxlength="200" required /></label>
        <label>{{ copy.reference }}<input v-model="form.reference" :class="input" minlength="5" maxlength="500" required /></label>
        <label class="sm:col-span-2">{{ copy.reason }}<textarea v-model="form.reason" :class="input" rows="2" minlength="12" maxlength="1000" required /></label>
        <p class="text-slate-700 sm:col-span-2">{{ copy.units_help }}</p>
        <div v-for="(entry,code) in plan.codes" :key="code" class="space-y-2">
          <label>{{ entry.label }}（{{ code }}）<input v-model="form.amounts[code]" :class="input" type="number" min="0" step="1" required /></label>
          <label v-if="form.amounts[code] === 0">{{ copy.zero_line_action }}（{{ code }}）
            <select v-model="form.zero_line_actions[code]" :class="input" required>
              <option value="" disabled></option>
              <option value="omit">{{ copy.zero_line_actions.omit }}</option>
              <option value="include">{{ copy.zero_line_actions.include }}</option>
            </select>
          </label>
        </div>
        <ul v-if="form.hasErrors" role="alert" class="text-red-800 sm:col-span-2"><li v-for="error in form.errors" :key="error">{{ error }}</li></ul>
        <button class="justify-self-start rounded bg-blue-800 px-4 py-2 font-semibold text-white disabled:opacity-50" :disabled="form.processing">{{ copy.record }}</button>
      </form>
    </template>
    <details v-if="history.length" :open="history.some(entry => entry.used_at_confirmation)" class="rounded border p-3">
      <summary class="cursor-pointer font-medium">{{ copy.history }}（{{ history.length }}件）</summary>
      <p v-if="!editable && !history.some(entry => entry.used_at_confirmation)" class="mt-2 text-slate-600">
        {{ copy.historical_answer_missing }}
      </p>
      <ol class="mt-2 divide-y">
        <li v-for="entry in history" :id="'monthly-answer-'+entry.id" :key="entry.id" class="scroll-mt-24 space-y-1 py-2">
          <p>{{ entry.at }} ／ {{ entry.reviewer }} ／ {{ entry.used_at_confirmation ? copy.used_at_confirmation : entry.current ? copy.current : copy.previous }}</p>
          <p>{{ entry.answer_date }}　{{ copy.authorities[entry.authority] }}　{{ entry.answered_by }}</p>
          <p class="whitespace-pre-wrap">{{ entry.reference }}</p>
          <p class="whitespace-pre-wrap">{{ entry.reason }}</p>
          <ul>
            <li v-for="(units,code) in entry.amounts" :key="code">
              {{ code }}　{{ units }}{{ copy.unit }}
              <span v-if="units === 0">（{{ copy.zero_line_actions[entry.zero_line_actions?.[code] ?? 'unrecorded'] }}）</span>
            </li>
          </ul>
        </li>
      </ol>
    </details>
  </section>
</template>
