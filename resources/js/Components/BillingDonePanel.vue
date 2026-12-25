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
 <section v-if="result&&visible" role="status" class="flex flex-wrap items-center gap-x-3 py-1 text-sm text-emerald-900" data-testid="billing-done">
  <span :data-stage="result.stage">{{result.done}}</span>
  <details v-if="result.outside||(result.next&&result.next!==result.done)">
   <summary class="cursor-pointer py-2 text-blue-900 underline">{{result.stage_title}}</summary>
   <GlossaryText v-if="result.outside" :text="result.outside" :guide="guide" />
   <p v-if="result.next&&result.next!==result.done">{{result.next}}</p>
  </details>
  <button type="button" class="ml-auto px-2 py-2 text-slate-700 underline" @click="visible=false">{{t('done_close')}}</button>
 </section>
</template>
