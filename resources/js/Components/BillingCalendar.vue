<script setup>
// Month calendar. Dates come from config/billing_workflow.php via PHP BillingFlow.
import {billingText} from '@/billing/text'
const props=defineProps({calendar:Object,guide:Object,detail:Boolean})
const t=(key,values={})=>billingText(props.guide,key,values)
const short=date=>date.slice(5).replace('-','/')
</script>
<template>
 <details :open="detail" class="rounded-xl border border-slate-200 bg-white p-4 text-sm" data-testid="billing-calendar">
  <summary class="cursor-pointer font-bold">{{t('calendar_title')}} <span class="ml-2 text-xs font-normal text-slate-500">{{t('calendar_today')}} {{short(calendar.today)}}</span></summary>
  <ol class="mt-3 space-y-1">
   <li v-for="item in calendar.items" :key="item.key" class="flex flex-wrap items-center gap-x-3 rounded px-2 py-1" :class="item.today?'bg-amber-100 font-semibold':item.passed?'text-slate-400':''" :data-calendar="item.key">
    <span class="w-12 tabular-nums">{{short(item.date)}}</span>
    <span class="flex-1">{{item.label}} <span class="text-xs text-slate-500">({{guide.stages[item.stage].title}})</span></span>
    <span class="text-xs">{{item.today?t('calendar_is_today'):item.passed?t('calendar_passed'):t('calendar_days_left',{days:item.days_left})}}</span>
   </li>
  </ol>
  <p class="mt-3 text-xs text-slate-600">{{t('calendar_note')}}</p>
  <p class="mt-1 text-xs text-slate-600">{{t('calendar_grant_note')}}</p>
 </details>
</template>
