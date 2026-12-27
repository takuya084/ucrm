<script setup>
// Flow map (P1). Stage counts and status are decided by PHP BillingFlow; this component only renders them.
import BillingSign from './BillingSign.vue'
import {computed} from 'vue'
import {billingText} from '@/billing/text'
import GlossaryText from '@/Components/BillingGlossaryText.vue'
const props=defineProps({flow:Array,guide:Object,selected:String,held:Number,helpOnly:Boolean,detail:Boolean})
import {phrases} from '@/billing/indicators.mjs'
const emit=defineEmits(['select'])
const t=(key,values={})=>billingText(props.guide,key,values)
const chosen=computed(()=>props.flow.find(stage=>stage.key===props.selected)||null)
const stageGuide=computed(()=>chosen.value?props.guide.stages[chosen.value.key]:null)
</script>
<template>
 <section v-if="!helpOnly" class="billing-flow" :aria-label="t('flow_title')" data-testid="billing-flow-map">
  <h2 class="sr-only">{{t('flow_title')}}</h2>
  <p class="sr-only">{{t('flow_hint')}}</p>
  <ol class="stage-list grid grid-cols-2 gap-1 sm:grid-cols-3 xl:grid-cols-9 xl:gap-0">
   <li v-for="(stage,index) in flow" :key="stage.key">
    <button type="button" class="stage flex h-full min-h-[3rem] w-full flex-col text-left text-sm" :aria-pressed="selected===stage.key" :data-stage="stage.key" :data-status="stage.status" @click="emit('select',stage.key)">
     <span class="flex w-full flex-wrap items-center gap-1"><span class="font-medium" :class="{'underline underline-offset-4':selected===stage.key}"><span class="hug-number">{{index+1}}<span class="sr-only">.</span></span> <span v-for="(part,i) in phrases(stage.title)" :key="i" class="stage-phrase">{{part}}</span></span>
     </span>
     <span class="stage-meta">
      <span v-if="selected===stage.key" class="sr-only">{{t('flow_current')}}</span>
      <span v-if="stage.outside">{{t('flow_outside')}}</span>
      <span v-else-if="stage.status==='none'"><BillingSign kind="outside"/><span class="sr-only">{{t('flow_status_none')}}</span></span>
      <template v-else>
       <span v-if="stage.status==='waiting'" class="flex items-center"><BillingSign kind="waiting"/> {{t('flow_status_waiting')}}</span>
       <span v-else-if="stage.status==='problem'&&!stage.alerts" class="text-red-900">{{t('flow_status_problem')}}</span>
       <span v-else-if="stage.status==='active'" class="sr-only">{{t('flow_status_active')}}</span>
       <span class="progress"><span :class="{'sr-only':selected!==stage.key}">{{t('flow_count_'+stage.key,{done:stage.done,total:stage.total})}}</span><span v-if="selected!==stage.key" aria-hidden="true">{{stage.done}}/{{stage.total}}</span></span>
      </template>
      <strong v-if="stage.key==='actual'&&held" class="text-amber-900">{{t('ui_670ec25af8')}} {{held}}</strong>
      <strong v-if="stage.alerts" class="text-red-900"><BillingSign kind="fix"/><span class="sr-only">{{t('sheet_warn',{count:stage.alerts})}}</span><span aria-hidden="true">{{stage.alerts}}</span></strong>
      <strong v-if="stage.other_months" class="text-amber-900">{{t('sheet_other_count',{count:stage.other_months})}}</strong>
     </span>

    </button>
   </li>
  </ol>
 </section>
  <div v-else-if="chosen" class="mt-4 rounded-lg border border-blue-200 bg-blue-50/40 p-4 text-sm" data-testid="billing-flow-stage">
   <h3 class="font-semibold">{{chosen.title}}</h3>
   <p class="mt-1"><GlossaryText :text="chosen.summary" :guide="guide" /></p>
   <p v-if="chosen.status==='none'" class="mt-2 text-slate-600">{{t('flow_none_note')}}</p>
   <details :open="detail" class="mt-3"><summary class="cursor-pointer text-blue-800">{{t('flow_stage_explain')}}</summary>
    <dl class="mt-2 space-y-2">
     <div v-for="[field,label] in [['why','stage_why'],['outside','stage_outside'],['deadline_basis','stage_deadline'],['common_mistakes','stage_mistakes']]" :key="field"><dt class="font-medium">{{t(label)}}</dt><dd class="mt-0.5 text-slate-700"><GlossaryText :text="stageGuide[field]" :guide="guide" /></dd></div>
    </dl>
   </details>
  </div>
</template>

<style scoped>
.stage {padding:.375rem .75rem; border-inline-start:3px solid transparent; border-radius:.35rem; color:var(--bill-ink)}
.stage:hover {background:var(--bill-soft)}
.stage[aria-pressed=true] {background:#eef4ff;border-color:var(--bill-action);color:var(--bill-action)}
.stage-meta {display:flex;flex-wrap:wrap;align-items:center;gap:.125rem .5rem;margin-top:auto;padding-top:.25rem;font-variant-numeric:tabular-nums}
.progress {overflow-wrap:anywhere}
.stage .font-medium {line-height:1.45;text-wrap:balance;line-break:strict}
.stage-phrase {display:inline-block;max-inline-size:100%;overflow-wrap:anywhere}
.stage-meta {font-size:.8125rem;line-height:1.5;color:var(--bill-muted)}
.stage-meta strong {font-weight:600}
.stage-meta .text-red-900 {color:var(--bill-error)}
.stage[data-status=complete] .stage-meta {color:var(--bill-ok)}
@media (forced-colors:active) {.stage[aria-pressed=true] {border-color:Highlight}}

/* Wide screens: the nine stages form one bar (position, progress and warnings only; explanations live in the supplements). */
@media (min-width:1280px){
 .stage-list{border:1px solid #e2e8f0;border-radius:.625rem;background:#fff;overflow:hidden}
 .stage-list>li+li{border-inline-start:1px solid #f1f5f9}
 .stage{border-inline-start:0;border-bottom:3px solid transparent;border-radius:0;padding:.375rem .5rem;min-height:3.25rem}
 .stage[aria-pressed=true]{border-bottom-color:var(--bill-action)}
 .stage .font-medium{font-size:.8125rem}
 .stage-meta{font-size:.75rem}
}
@media (min-width: 380px) and (max-width: 639px) {
 .stage-list { grid-template-columns: repeat(3, minmax(0, 1fr)); }
 .stage-list button { padding-inline: .25rem; line-height: 1.25; }
}
@media(min-width:1280px){
 :global(.billing-ui .billing-flow .stage-list button.stage) {padding:.375rem .375rem;border-radius:.625rem}
 .stage-meta {column-gap:.25rem;padding-top:.125rem}
}
</style>
