<script setup>
// After-action guidance (L2). Stays until the reader closes it.
import {ref,watch} from 'vue'
import {billingText} from '@/billing/text'
import GlossaryText from '@/Components/BillingGlossaryText.vue'
defineEmits(['revisit'])
const props=defineProps({result:Object,guide:Object,revisit:Boolean})
const t=key=>billingText(props.guide,key)
const visible=ref(true)
watch(()=>props.result,()=>{visible.value=true})
</script>
<template>
 <section v-if="result&&visible" role="status" class="flex flex-wrap items-center gap-x-3 py-1 text-sm text-emerald-900" data-testid="billing-done">
  <span class="font-semibold" :data-stage="result.stage"><span aria-hidden="true">✓ </span>{{result.done}}</span>
  <button v-if="revisit" type="button" class="min-h-[44px] underline" @click="$emit('revisit')">{{t('ledger_changes')}}</button>
  <details v-if="result.outside||(result.next&&result.next!==result.done)">
   <summary class="cursor-pointer py-2 text-blue-900 underline"><span class="sr-only">{{result.stage_title}}</span>{{t('ledger_details')}}</summary>
   <GlossaryText v-if="result.outside" :text="result.outside" :guide="guide" />
   <p v-if="result.next&&result.next!==result.done">{{result.next}}</p>
  </details>
  <button type="button" class="ml-auto h-11 w-11 text-xl text-slate-700" :aria-label="t('done_close')" @click="visible=false">×</button>
 </section>
</template>
