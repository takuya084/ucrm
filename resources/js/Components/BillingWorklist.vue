<script setup>
// Per-stage work list. Grouping, status and order come from PHP BillingWorklist; this component only renders and navigates.
import {findingCount,matchingGroup,stageTotal} from '@/billing/coach.mjs'
import BillingSign from './BillingSign.vue'
import {groupTitle,listedAtSource} from '@/billing/indicators.mjs'
import {computed,ref} from 'vue'
const props=defineProps({deadline:String,tip:Object,work:Object,guide:Object,disabled:Boolean,groupTask:Object,showGroup:Boolean,canReviewHousehold:Boolean,visiblePartnerTasks:Map})
const emit=defineEmits(['begin','visit','household'])
const copy=computed(()=>props.guide.ui.worklist)
const w=(key,values={})=>String(key.split('.').reduce((o,k)=>o?.[k],copy.value)??'').replace(/\{(\w+)\}/g,(_,n)=>values[n]??'')
const primary=computed(()=>matchingGroup(props.work,props.tip?.action))
// The first action owns its whole group, including all other affected children.
// Held records already have a dedicated filter and an individual reason in the ledger.
const held=item=>item.stage==='actual'&&!item.blocks&&item.action?.task?.key==='held'
const covered=item=>item===primary.value || held(item) || listedAtSource(item,props.visiblePartnerTasks)
const summary=computed(()=>stageTotal(props.work))
const sections=computed(()=>[
 ['blocking',props.work.blocking.filter(i=>!covered(i))],
 ['advisory',props.work.advisory.filter(i=>i.status!=='system'&&!covered(i))],
 ['system',props.work.advisory.filter(i=>i.status==='system')],
 ['waiting',props.work.waiting.filter(i=>!covered(i))]
].filter(([,list])=>list.length))
const openKey=ref(null)

function run(item,child=null){
 if(props.disabled)return
 const action=item.action
 if(!action)return
 if(action.household)return emit('household',action.household)
 if(child?.task)return emit('begin',child.task)
 if(action.href)return emit('visit',action.href,item)
 if(action.task)return emit('begin',action.task)
}
// Keep each child’s own destination when a group spans multiple children.
const subject=item=>findingCount(item)
</script>
<template>
 <section v-if="work" id="stage-findings" tabindex="-1" class="worklist" data-testid="billing-worklist" :aria-label="w('advisory')">
  <p v-if="summary" data-testid="finding-total" :class="{'sr-only':work.blocking.length+work.advisory.filter(item=>!held(item)).length+work.waiting.length<=1}" class="text-sm font-medium text-slate-700" role="status">{{summary}}</p>
  <div class="priority">
   <slot :primary="primary"/>
   <template v-if="primary && (primary.children.length>1||primary.count>1)">
    <button v-if="primary.children.length>1" type="button" class="link" :aria-expanded="openKey===primary.key"
     :aria-label="primary.title+'　'+findingCount(primary)" @click="openKey=openKey===primary.key?null:primary.key">{{findingCount(primary)}}</button>
    <span v-else>{{findingCount(primary)}}</span>
   </template>
  </div>
  <ul v-if="primary && openKey===primary.key" class="children">
   <li v-for="child in primary.children" :key="child.id">
    <button v-if="child.task" class="link" type="button" :disabled="disabled" @click="run(primary,child)">{{child.name}} · {{findingCount({count:child.count})}}</button>
    <span v-else>{{child.name}}</span>
   </li>
  </ul>
  <p v-if="showGroup&&groupTask?.due&&groupTask.due!==deadline" :class="groupTask.urgent?'font-semibold text-red-900':'text-sm'">{{guide.ui.plan_due}} {{groupTask.due}}</p>
  <div v-for="[key,list] in sections" :key="key" class="group" :data-section="key">
   <h3 :class="key==='blocking'?'blockers':'sr-only'">{{w(key)}}</h3>
   <ul>
    <li v-for="item in list" :key="item.key" :data-scope="item.scope">
     <span class="chip" :data-status="item.status"><BillingSign v-if="['fix','confirm','system','waiting'].includes(item.status)" :kind="item.status==='confirm'?'human':item.status"/><span :class="{'sr-only':item.status==='fix'}">{{w('status.'+item.status)}}</span></span>
     <span class="title">{{groupTitle(item)}}<span v-if="item.due&&item.due!==deadline" class="ml-2 text-red-900">{{guide.ui.plan_due}} {{item.due}}</span></span>
     <span class="subject">
      <button v-if="item.children.length>3 || (item.children.length>1 && item.children.some(c=>c.task))" :aria-label="item.title+'　'+subject(item)" type="button" class="link" :aria-expanded="openKey===item.key" @click="openKey=openKey===item.key?null:item.key">{{subject(item)}}</button>
      <template v-else>{{item.subject}}<span v-if="item.children.length&&item.count>1">{{findingCount(item)}}</span></template>
      <span v-if="!item.subject || (item.scope==='partner' && item.subject!==w('scope.'+item.scope))" class="scope">{{w('scope.'+item.scope)}}</span>
     </span>
     <button v-if="item.action&&(!item.action.household||canReviewHousehold)" type="button" class="act" :disabled="disabled" @click="run(item)">{{item.action.label}}</button>
     <ul v-if="openKey===item.key" class="children">
      <li v-for="child in item.children" :key="child.id"><button type="button" class="link" :disabled="disabled||!item.action||item.action?.household&&!canReviewHousehold" @click="run(item,child)">{{child.name}}<span v-if="child.count>1" class="text-slate-500"> · {{findingCount({count:child.count})}}</span></button></li>
     </ul>
    </li>
   </ul>
  </div>
 </section>
</template>
<style scoped>
.priority {display:flex;gap:.75rem;align-items:center;flex-wrap:wrap;font-size:.875rem}
.priority :deep([data-testid=coach]) {flex:1 1 20rem;border:0}
.priority>.link {min-height:44px}
.priority:empty {display:none}
@media(max-width:639px){
 .priority {column-gap:.5rem;row-gap:0}
 .priority :deep([data-testid=coach]) {flex-basis:14rem}
}
.group>ul>li:has(.act) {min-height:44px}
.group>ul>li {min-height:44px}
.group>ul>li>.act {grid-column:4}
.children .link {min-height:44px}
.group>ul>li>.children {padding:0}


.worklist{display:grid;align-items:center;gap:.125rem .875rem;container-type:inline-size}
@media(min-width:1100px){
 .worklist:has(>[data-testid=finding-total]:not(.sr-only)):has(>.priority [data-testid=coach]) {grid-template-columns:auto minmax(0,1fr)}
 .worklist> :not(.priority,[data-testid=finding-total]) {grid-column:1/-1}
}
@container(min-width:970px){
 .group:not([data-section=blocking])>ul {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));column-gap:1.25rem}
 .group:not([data-section=blocking])>ul>li {padding-inline:0;gap:.25rem .5rem}
 .group>ul>li:only-child,.group>ul>li:has(ul.children){grid-column:1/-1}
 .group>ul>li>.act,.group>ul>li>.subject {max-width:12rem;white-space:normal;overflow-wrap:anywhere}
}
.group h3{font-size:.8125rem;font-weight:600;color:#475569;padding:0 .25rem .25rem}
.group .blockers {color:var(--bill-error)}
.group>ul{border-top:1px solid #e2e8f0;background:#fff}
.group>ul>li{display:grid;grid-template-columns:auto minmax(0,1fr) auto auto;align-items:center;gap:.25rem .75rem;padding:.125rem .625rem;border-top:1px solid #f1f5f9;font-size:.875rem}
.group>ul>li:first-child{border-top:0}
.title{font-weight:500;color:#0f172a}
.subject{color:#475569;display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;justify-content:flex-end}
.scope{font-size:.75rem;color:#475569}
.chip{display:inline-block;border-radius:999px;padding:.0625rem .5rem;font-size:.75rem;font-weight:600;white-space:nowrap;background:#f1f5f9;color:#334155}
.chip[data-status=fix]{background:#fee2e2;color:#991b1b}
.chip[data-status=confirm]{background:#fef3c7;color:#92400e}
.chip[data-status=waiting]{background:#e0e7ff;color:#3730a3}
.chip[data-status=system]{background:#e2e8f0;color:#334155}
.act{min-height:44px;padding:.25rem .5rem;text-decoration:underline;text-underline-offset:4px;color:var(--bill-action);font-weight:600;background:#fff;overflow-wrap:anywhere}
.act:hover{background:#f8fafc}
.link{color:var(--bill-action);text-decoration:underline;text-underline-offset:3px;min-height:32px}
.children{grid-column:1/-1;display:flex;flex-wrap:wrap;gap:.25rem 1rem;padding:.25rem 0 .25rem 2.5rem}

@media (max-width:639px){
 .group>ul>li{grid-template-columns:auto minmax(0,1fr) auto;gap:0 .375rem;padding:.125rem 0}
 .subject{grid-column:3;justify-content:flex-end;max-width:8rem;overflow-wrap:anywhere}
 .group>ul>li:has(.act)>.subject {grid-column:2;grid-row:2;justify-content:flex-start;max-width:none}
 .group>ul>li>.act{grid-column:3;grid-row:1/3;max-width:7rem}
 .subject button{min-height:44px}
 .chip{padding-inline:.25rem}
}
@media(max-width:639px){
 .priority:has(>.link) {display:grid;grid-template-columns:minmax(0,1fr) auto}
 .priority:has(>.link) :deep([data-testid=coach]) {display:contents}
 .priority:has(>.link) :deep([data-testid=coach] p) {grid-column:1/-1}
 .priority:has(>.link) :deep([data-testid=coach] button) {justify-self:start}
}
@media(min-width:375px) and (max-width:639px){
 .group>ul>li:has(.act) {grid-template-columns:auto minmax(0,1fr) auto minmax(0,7.75rem);gap:.25rem}
 .group>ul>li:has(.act)>.subject {grid-column:3;grid-row:1;max-width:6rem}
 .group>ul>li>.act {grid-column:4;grid-row:1;max-width:none;padding:.125rem;line-height:1.4}
}
</style>
