<script setup>
import {billingText} from '@/billing/text'
import GlossaryText from '@/Components/BillingGlossaryText.vue'
const props=defineProps({action:String,guide:Object,open:Boolean,compact:Boolean,embedded:Boolean})
const t=key=>billingText(props.guide,key)
</script>
<template>
 <component :is="embedded?'div':'details'" v-if="guide?.actions?.[action]" :open="embedded?undefined:open" :class="embedded?'text-sm':'border-y border-slate-200 py-2 text-sm'" data-testid="billing-action-guide">
  <summary v-if="!embedded" class="cursor-pointer rounded font-semibold text-blue-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700">{{t('action_guide')}}</summary>
  <dl class="mt-2 space-y-1"><div v-for="[field,label] in (compact?[]:[['changes','action_changes'],['undo','action_undo']]).concat([['next_outside','action_outside'],['why_now','action_why_now']])" :key="field" class="grid gap-x-3 sm:grid-cols-[8rem_1fr]"><dt class="font-medium text-slate-900">{{t(label)}}</dt><dd class="text-slate-700"><GlossaryText :text="guide.actions[action][field]" :guide="guide" /></dd></div></dl>
 </component>
</template>
