<script setup>
import {computed} from 'vue'
import {billingText} from '@/billing/text'
const props=defineProps({board:Object,disabled:Boolean})
defineEmits(['begin'])
const t=(key,values)=>billingText(props.board.guide,key,values)
const plan=computed(()=>props.board.agenda)
const now=computed(()=>plan.value.current)
const stage=task=>props.board.flow.find(s=>s.key===task.stage)
const title=task=>[task.month!==props.board.month?task.month:null,task.name,task.title].filter(Boolean).join('　')
const queues=computed(()=>[
 ['plan_later',plan.value.pending.filter(task=>!task.critical&&!task.urgent)],
 ['work_external',plan.value.waiting.filter(task=>task.wait==='external')],
 ['work_date',plan.value.waiting.filter(task=>task.wait==='date')],
].filter(([,tasks])=>tasks.length))
const warnings=computed(()=>plan.value.alerts.filter(task=>task.key!==now.value?.key||task.child!==now.value?.child))
</script>
<template>
 <section class="overflow-hidden rounded-xl border border-blue-300 bg-white shadow-sm" id="plan" tabindex="-1" data-testid="billing-agenda" :aria-label="t('ui_7dc1044afe')">
  <div class="border-l-4 border-blue-700 bg-blue-50 px-4 py-4 sm:px-5">
   <div class="flex flex-wrap items-center justify-between gap-1 text-sm">
    <span class="sr-only">{{t('ui_7dc1044afe')}}</span>
    <h2 class="font-bold text-blue-900">{{t('plan_now')}}</h2>
    <span v-if="now" class="text-slate-700">{{now.month}}　{{stage(now)?.title}}</span>
   </div>
   <div v-if="now" class="mt-2 flex flex-wrap items-center gap-3">
    <div class="min-w-0 flex-1 basis-64">
     <h3 class="break-words text-lg font-bold text-slate-950">{{title(now)}} <span v-if="now.ids" class="text-sm">{{t('plan_count',{count:now.ids.length})}}</span></h3>
     <p class="mt-1 text-sm leading-relaxed text-slate-800">{{now.why}}</p>
     <a v-if="now.download" class="inline-block py-2 font-medium text-blue-900 underline" :href="now.download">{{t('plan_zip')}}</a>
     <p v-if="now.due"  class="mt-1 text-xs" :class="now.urgent?'font-bold text-red-900':'text-slate-700'">{{t('plan_due')}} {{now.due}}</p>
    </div>
    <button type="button" class="min-h-[46px] w-full rounded-lg bg-blue-800 px-4 py-3 text-sm font-bold text-white hover:bg-blue-900 disabled:opacity-50 sm:w-auto" :disabled="disabled" data-testid="start-current" @click="$emit('begin',now)">{{now.button}}</button>
   </div>
   <p v-else class="mt-1 font-semibold">{{t(plan.waiting.length?'plan_no_action':board.rows.length?'plan_finished':'plan_empty')}}</p>
  </div>
  <div class="flex flex-wrap gap-x-5 px-4 py-1 text-sm">
   <details v-for="[label,tasks] in queues" :key="label" :open="!now && label==='work_external'" class="open:w-full">
    <summary class="cursor-pointer py-3 font-medium text-blue-900">{{t(label)}} · {{tasks.length}}</summary>
    <ol class="list-decimal divide-y pl-6">
     <li v-for="task in tasks" :key="task.child+'-'+task.key" class="py-2">
      <span>{{title(task)}}</span>
      <button v-if="task.button && (task.mode!=='action'||task.wait)" type="button" :disabled="disabled" class="ml-2 py-1 text-blue-800 underline" @click="$emit('begin',task)">{{task.wait?task.button:t('plan_view')}}</button>
      <p v-if="task.wait" class="text-slate-600">{{task.why}}</p>
     </li>
    </ol>
   </details>
   <p class="py-3 text-slate-700">{{t('plan_done',{count:plan.complete})}}</p>
  </div>
  <div v-if="warnings.length" class="space-y-1 border-t border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-950" data-testid="plan-alerts">
   <h3 class="font-bold">{{t('plan_alerts',{count:warnings.length})}}</h3>
   <div v-for="task in warnings" :key="task.child+'-'+task.key" class="flex flex-wrap items-center justify-between gap-x-4">
    <span>{{title(task)}}　{{task.due||''}} {{task.wait?t('work_'+task.wait):''}}</span>
    <button type="button" v-if="task.button && (!task.wait || task.month!==board.month)" class="py-2 font-semibold underline" :disabled="disabled" @click="$emit('begin',task)">{{task.month===board.month?t('plan_view'):task.button}}</button>
   </div>
  </div>
 </section>
</template>
