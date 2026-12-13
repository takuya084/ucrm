<script setup>
// Flow map (P1). Stage counts and status are decided by PHP BillingFlow; this component only renders them.
import {computed} from 'vue'
import {billingText} from '@/billing/text'
import GlossaryText from '@/Components/BillingGlossaryText.vue'
const props=defineProps({flow:Array,guide:Object,selected:String,highlight:String,detail:Boolean})
const emit=defineEmits(['select'])
const t=(key,values={})=>billingText(props.guide,key,values)
const tones={complete:'border-emerald-300 bg-emerald-50 text-emerald-900',active:'border-blue-300 bg-blue-50 text-blue-900',waiting:'border-slate-300 bg-slate-50 text-slate-700',problem:'border-red-300 bg-red-50 text-red-900',upcoming:'border-slate-200 bg-white text-slate-700',none:'border-dashed border-slate-200 bg-white text-slate-600'}
const dots={complete:'bg-emerald-500',active:'bg-blue-600',waiting:'bg-slate-400',problem:'bg-red-600',upcoming:'bg-slate-200',none:'bg-slate-100'}
const chosen=computed(()=>props.flow.find(stage=>stage.key===props.selected)||null)
const stageGuide=computed(()=>chosen.value?props.guide.stages[chosen.value.key]:null)
</script>
<template>
 <section class="rounded-xl border border-slate-200 bg-white p-3" :aria-label="t('flow_title')" data-testid="billing-flow-map">
  <h2 class="text-base font-bold">{{t('flow_title')}}</h2>
  <p class="mt-1 hidden text-xs text-slate-600 sm:block">{{t('flow_hint')}}</p>
  <ol class="stage-list mt-2 grid grid-cols-2 gap-1.5 sm:grid-cols-3 2xl:grid-cols-9">
   <li v-for="(stage,index) in flow" :key="stage.key">
    <button type="button" class="flex h-full min-h-[3rem] w-full flex-col rounded-lg border px-2 py-1.5 text-left text-sm transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700" :class="[tones[stage.status],selected===stage.key?'ring-2 ring-blue-600':'',highlight===stage.key?'outline outline-2 outline-offset-2 outline-amber-400':'']" :aria-pressed="selected===stage.key" :data-stage="stage.key" :data-status="stage.status" @click="emit('select',selected===stage.key?null:stage.key)">
     <span class="flex flex-wrap items-center gap-1"><span class="inline-block h-2 w-2 shrink-0 rounded-full" :class="dots[stage.status]" aria-hidden="true"></span><span class="font-semibold" :class="{'underline underline-offset-4':selected===stage.key}">{{index+1}}. {{stage.title}}</span>
     <span v-if="stage.current" class="shrink-0 rounded bg-blue-700 px-1 text-xs text-white">{{t('flow_current')}}</span></span>
     <span class="mt-0.5 text-xs">{{t('flow_status_'+stage.status)}}<template v-if="stage.status!=='none'"> / {{t('flow_count',{done:stage.done,total:stage.total})}}</template></span>


    </button>
   </li>
  </ol>
  <div v-if="chosen" class="mt-4 rounded-lg border border-blue-200 bg-blue-50/40 p-4 text-sm" data-testid="billing-flow-stage">
   <h3 class="font-semibold">{{chosen.title}}</h3>
   <p class="mt-1"><GlossaryText :text="chosen.summary" :guide="guide" /></p>
   <p v-if="chosen.status==='none'" class="mt-2 text-slate-600">{{t('flow_none_note')}}</p>
   <details :open="detail" class="mt-3"><summary class="cursor-pointer text-blue-800">{{t('flow_stage_explain')}}</summary>
    <dl class="mt-2 space-y-2">
     <div v-for="[field,label] in [['why','stage_why'],['outside','stage_outside'],['deadline_basis','stage_deadline'],['common_mistakes','stage_mistakes']]" :key="field"><dt class="font-medium">{{t(label)}}</dt><dd class="mt-0.5 text-slate-700"><GlossaryText :text="stageGuide[field]" :guide="guide" /></dd></div>
    </dl>
   </details>
  </div>
 </section>
</template>

<style scoped>
@media (min-width: 380px) and (max-width: 639px) {
 .stage-list { grid-template-columns: repeat(3, minmax(0, 1fr)); }
 .stage-list button { padding-inline: .25rem; line-height: 1.25; }
}
</style>
