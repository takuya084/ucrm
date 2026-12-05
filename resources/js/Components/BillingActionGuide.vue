<script setup>
import {billingText} from '@/billing/text'
import GlossaryText from '@/Components/BillingGlossaryText.vue'
const props=defineProps({action:String,guide:Object,open:Boolean})
const t=key=>billingText(props.guide,key)
</script>
<template>
 <details v-if="guide?.actions?.[action]" :open="open" class="rounded border bg-white p-3 text-sm" data-testid="billing-action-guide">
  <summary class="cursor-pointer text-blue-800">{{t('action_guide')}}</summary>
  <dl class="mt-3 space-y-3"><div v-for="[field,label] in [['changes','action_changes'],['undo','action_undo'],['next_outside','action_outside'],['why_now','action_why_now']]" :key="field"><dt class="font-medium">{{t(label)}}</dt><dd class="mt-1 text-slate-600"><GlossaryText :text="guide.actions[action][field]" :guide="guide" /></dd></div></dl>
 </details>
</template>
