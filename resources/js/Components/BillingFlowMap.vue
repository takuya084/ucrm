<script setup>
// Flow map (P1). Stage counts and status are decided by PHP BillingFlow; this component only renders them.
import BillingSign from './BillingSign.vue'
import {computed} from 'vue'
import {billingText} from '@/billing/text'
import GlossaryText from '@/Components/BillingGlossaryText.vue'
const props=defineProps({flow:Array,guide:Object,selected:String,held:Number,helpOnly:Boolean,detail:Boolean})
const emit=defineEmits(['select'])
const t=(key,values={})=>billingText(props.guide,key,values)
const chosen=computed(()=>props.flow.find(stage=>stage.key===props.selected)||null)
const stageGuide=computed(()=>chosen.value?props.guide.stages[chosen.value.key]:null)
</script>
<template>
 <section v-if="!helpOnly" class="billing-flow" :aria-label="t('flow_title')" data-testid="billing-flow-map">
  <h2 class="sr-only">{{t('flow_title')}}</h2>
  <p class="sr-only">{{t('flow_hint')}}</p>
  <ol class="stage-list">
   <li v-for="(stage,index) in flow" :key="stage.key">
    <button type="button" class="stage" :aria-pressed="selected===stage.key" :title="stage.title"
     :data-stage="stage.key" :data-status="stage.status" @click="emit('select',stage.key)">
     <span class="stage-name">
      <span class="stage-number">{{index+1}}<span class="sr-only">.</span></span>
      <span class="sr-only">{{stage.title}}</span>
      <span aria-hidden="true">{{guide.ui.stage_short[stage.key]||stage.title}}</span>
     </span>
     <span class="stage-meta">
      <span v-if="selected===stage.key" class="sr-only">{{t('flow_current')}}</span>
      <span v-if="stage.outside">{{t('flow_outside')}}</span>
      <template v-else-if="stage.status==='none'">
       <span v-if="!stage.alerts">{{t('flow_status_none')}}</span>
      </template>
      <template v-else>
       <BillingSign v-if="stage.status==='complete'" kind="checked"/>
       <template v-if="stage.status==='waiting'"><BillingSign kind="waiting"/><span class="sr-only">{{t('flow_status_waiting')}}</span></template>
       <span v-else-if="stage.status==='problem'&&!stage.alerts" class="text-red-900">{{t('flow_status_problem')}}</span>
       <span v-else-if="stage.status==='active'" class="sr-only">{{t('flow_status_active')}}</span>
       <span class="sr-only">{{t('flow_count_'+stage.key,{done:stage.done,total:stage.total})}}</span>
       <span aria-hidden="true">{{stage.done}}/{{stage.total}}</span>
      </template>
      <strong v-if="stage.key==='actual'&&held" class="text-amber-900">{{t('ui_670ec25af8')}} {{held}}</strong>
      <strong v-if="stage.alerts" class="text-red-900"><BillingSign kind="fix"/><span :class="{'sr-only':stage.status!=='none'}">{{t('sheet_warn',{count:stage.alerts})}}</span><span v-if="stage.status!=='none'" aria-hidden="true">{{stage.alerts}}</span></strong>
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
.billing-flow {container-type:inline-size}
.stage-list {display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:3px}
.stage {
 display:flex;align-items:center;justify-content:space-between;gap:.2rem .4rem;
 flex-wrap:wrap;width:100%;height:100%;min-height:44px;padding:.375rem .625rem;
 color:var(--bill-ink);border-bottom:2px solid var(--bill-line);overflow-wrap:anywhere;
}
.stage:hover {background:var(--bill-soft)}
.stage-name,.stage-meta {display:flex;align-items:center;gap:.2rem;font-size:.875rem}
.stage-name {font-weight:600;line-height:1.4;min-width:0}
.stage-number {font-size:.8rem;color:var(--bill-muted);font-variant-numeric:tabular-nums}
.stage-meta {flex-wrap:wrap;justify-content:center;font-size:.8125rem;color:var(--bill-muted);font-variant-numeric:tabular-nums}
.stage-meta .text-red-900 {color:var(--bill-error)}
.stage[data-status=complete] .stage-meta {color:var(--bill-ok)}
.stage[aria-pressed=true] {color:var(--bill-action);background:#e1f4e3;border-color:currentColor}
.stage[aria-pressed=true] .stage-number {color:inherit}
.stage[aria-pressed=true] .stage-name span:last-child {text-decoration:underline;text-underline-offset:3px}
@container (min-width:52rem) {
 .stage-list {grid-template-columns:repeat(9,minmax(0,1fr))}
}
@container (min-width:52rem) or (max-width:40rem) {
 .stage {flex-direction:column;flex-wrap:nowrap;justify-content:start;padding:.375rem .125rem}
 .stage-name {font-size:.8125rem}
 .stage-meta {margin-top:auto}
}
@container (max-width:40rem) {
 .stage {padding-block:.125rem;row-gap:0;justify-content:center}
 .stage-meta {margin-top:0;line-height:1.3}
}
@container (max-width:21rem) {
 .stage-name {font-size:.75rem}
 .stage-number {font-size:.6875rem}
}
@media (forced-colors:active) {
 .stage[aria-pressed=true] {border-bottom:3px solid Highlight}
}
</style>
