<script setup>
// After-action guidance (L2). Stays until the reader closes it.
import {ref,watch} from 'vue'
import {billingText} from '@/billing/text'
import GlossaryText from '@/Components/BillingGlossaryText.vue'
const props=defineProps({result:Object,guide:Object})
const t=key=>billingText(props.guide,key)
const visible=ref(true)
watch(()=>props.result,()=>{visible.value=true})
</script>
<template>
 <section v-if="result&&visible" role="status" class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-sm text-slate-800" data-testid="billing-done">
  <div class="flex items-start justify-between gap-3">
   <h2 class="font-bold text-emerald-900">{{t('done_title')}}</h2>
   <button type="button" class="text-xs text-slate-600 underline" @click="visible=false">{{t('done_close')}}</button>
  </div>
  <p class="mt-1 font-medium">{{result.done}}</p>
  <dl class="mt-3 grid gap-2 sm:grid-cols-3">
   <div><dt class="text-xs text-slate-600">{{t('done_stage')}}</dt><dd class="mt-0.5 font-medium" :data-stage="result.stage">{{result.stage_title}}</dd></div>
   <div><dt class="text-xs text-slate-600">{{t('done_outside')}}</dt><dd class="mt-0.5"><GlossaryText :text="result.outside" :guide="guide" /></dd></div>
   <div><dt class="text-xs text-slate-600">{{t('done_next')}}</dt><dd class="mt-0.5">{{result.next||t('done_no_next')}}</dd></div>
  </dl>
 </section>
</template>
