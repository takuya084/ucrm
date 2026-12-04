<script setup>
import {Link} from '@inertiajs/vue3'
import {billingText} from '@/billing/text'
const props=defineProps({issue:Object,guide:Object})
const emit=defineEmits(['fix'])
const t=key=>billingText(props.guide,key)
</script>
<template>
 <section v-if="issue" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-slate-800" data-testid="billing-issue">
  <h3 class="font-semibold">{{issue.title}}</h3>
  <p class="mt-1 whitespace-pre-line">{{issue.what}}</p>
  <dl class="mt-3 space-y-3">
   <div><dt class="font-medium">{{t('issue_why')}}</dt><dd class="mt-1">{{issue.why}}</dd></div>
   <div><dt class="font-medium">{{t('issue_fixes')}}</dt><dd><ul class="mt-2 space-y-2"><li v-for="(fix,index) in issue.fixes" :key="index"><Link v-if="fix.href" :href="fix.href" class="font-medium text-blue-800 underline">{{fix.label}}</Link><button v-else type="button" class="text-left font-medium text-blue-800 underline" @click="emit('fix',fix.action)">{{fix.label}}</button><p class="mt-1 text-xs text-slate-600">{{fix.when}}</p></li></ul></dd></div>
   <div><dt class="font-medium">{{t('issue_after')}}</dt><dd class="mt-1">{{issue.after}}</dd></div>
  </dl>
  <details class="mt-3"><summary class="cursor-pointer text-xs text-slate-600">{{t('issue_prevent')}}</summary><p class="mt-2 text-xs">{{issue.prevent}}</p></details>
 </section>
</template>
