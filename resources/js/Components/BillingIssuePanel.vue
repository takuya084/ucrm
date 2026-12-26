<script setup>
import BillingSign from './BillingSign.vue'
import {Link} from '@inertiajs/vue3'
import {billingText} from '@/billing/text'
import GlossaryText from '@/Components/BillingGlossaryText.vue'
const props=defineProps({issue:Object,guide:Object,detail:Boolean})
const emit=defineEmits(['fix'])
const t=key=>billingText(props.guide,key)
</script>
<template>
 <section v-if="issue" class="rounded-lg border border-amber-300 border-l-4 bg-amber-50 p-4 text-sm leading-relaxed text-slate-800" data-testid="billing-issue">
  <h3 class="text-base font-semibold text-slate-900"><BillingSign kind="fix"/> {{issue.title}}</h3>
  <p class="mt-1 whitespace-pre-line">{{issue.what}}</p>
  <div v-if="issue.source_comparison" class="mt-3 rounded border bg-white p-3"><h4 class="font-medium">{{t('source_title')}}</h4><ul v-if="issue.source_comparison.labels.length" class="mt-2 list-inside list-disc"><li v-for="label in issue.source_comparison.labels" :key="label">{{label}}</li></ul><p v-else class="mt-2">{{t(issue.source_comparison.available?'source_not_identified':'source_unknown')}}</p></div>
  <section v-if="issue.certificates" class="mt-3 rounded border bg-white p-3" data-testid="certificate-comparison">
   <h4 class="font-medium">{{t('certificate_comparison')}}</h4><p class="mt-1">{{t('certificate_target_date')}}：{{issue.target_date}}</p>
   <p class="mt-2 text-xs text-slate-600">{{t('certificate_candidate_note')}}</p>
   <ul class="mt-3 space-y-3"><li v-for="(certificate,index) in issue.certificates" :key="index" class="rounded border p-3"><p class="font-medium">{{certificate.status}}</p><p class="mt-1">{{t('certificate_from')}}：{{certificate.valid_from||t('certificate_open_ended')}} ／ {{t('certificate_to')}}：{{certificate.valid_to||t('certificate_open_ended')}}</p><Link :href="certificate.href" class="mt-2 inline-block text-blue-800 underline">{{t('certificate_edit_candidate')}}</Link></li></ul>
   <p v-if="!issue.certificates.length" class="mt-3">{{t('certificate_none_nearby')}}</p>
  </section>
  <dl class="mt-3 space-y-3">
   <div v-if="issue.why && issue.why!==issue.title"><dt class="font-medium">{{t('issue_why')}}</dt><dd class="mt-1"><GlossaryText :text="issue.why" :guide="guide" /></dd></div>
   <div><dt class="font-medium">{{t('issue_fixes')}}</dt><dd><ul class="mt-2 space-y-2"><li v-for="(fix,index) in issue.fixes" :key="index" class="rounded-md border border-amber-200 bg-white p-3"><Link v-if="fix.href" :href="fix.href" class="inline-block rounded font-semibold text-blue-800 underline underline-offset-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700">{{fix.label}}</Link><button v-else type="button" class="rounded text-left font-semibold text-blue-800 underline underline-offset-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700" @click="emit('fix',fix.action)">{{fix.label}}</button><p v-if="fix.when&&fix.when!==fix.label" class="mt-1 text-sm text-slate-600">{{fix.when}}</p></li></ul></dd></div>
   <div><dt class="font-medium">{{t('issue_after')}}</dt><dd class="mt-1">{{issue.after}}</dd></div>
  </dl>
  <details :open="detail" class="mt-3"><summary class="cursor-pointer text-xs text-slate-600">{{t('issue_prevent')}}</summary><p class="mt-2 text-xs"><GlossaryText :text="issue.prevent" :guide="guide" /></p></details>
 </section>
</template>
