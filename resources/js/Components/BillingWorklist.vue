<script setup>
// Per-stage work list. Grouping, status and order come from PHP BillingWorklist; this component only renders and navigates.
import {findingCount,matchingGroup,stageTotal} from '@/billing/coach.mjs'
import {computed,ref} from 'vue'
const props=defineProps({tip:Object,work:Object,guide:Object,disabled:Boolean,groupTask:Object,showGroup:Boolean,canReviewHousehold:Boolean})
const emit=defineEmits(['begin','visit','household'])
const copy=computed(()=>props.guide.ui.worklist)
const w=(key,values={})=>String(key.split('.').reduce((o,k)=>o?.[k],copy.value)??'').replace(/\{(\w+)\}/g,(_,n)=>values[n]??'')
const primary=computed(()=>matchingGroup(props.work,props.tip?.action))
function covered(item){
 if(item!==primary.value)return false
 // The agenda identifies the household or gives the count of pending days.
 // The individual day links stay in the child table.
 return item.scope==='household'||(item.children.length<=1&&item.count===1)
  ||(item.scope==='day'&&props.tip.action?.task?.key?.startsWith('guardian:'))
}
const summary=computed(()=>stageTotal(props.work))
const sections=computed(()=>[
 ['blocking',props.work.blocking.filter(i=>!covered(i))],
 ['advisory',props.work.advisory.filter(i=>i.status!=='system'&&!covered(i))],
 ['system',props.work.advisory.filter(i=>i.status==='system')],
 ['waiting',props.work.waiting]
].filter(([,list])=>list.length))
const openKey=ref(null)
const LIMIT=6
const shown=ref({})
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
  <p v-if="summary" data-testid="finding-total" class="text-sm font-medium text-slate-700" role="status">{{summary}}</p>
  <slot/>
  <p v-if="showGroup&&groupTask?.due" :class="groupTask.urgent?'font-semibold text-red-900':'text-sm'">{{guide.ui.plan_due}} {{groupTask.due}}</p>
  <div v-for="[key,list] in sections" :key="key" class="group" :data-section="key">
   <h3>{{w(key==='blocking'&&list.length<work.blocking.length?'blocking_more':key)}} <span class="count">{{list.length}}</span></h3>

   <ul>
    <li v-for="item in list.slice(0,shown[key]?undefined:LIMIT)" :key="item.key" :data-scope="item.scope">
     <span class="chip" :data-status="item.status">{{w('status.'+item.status)}}</span>
     <span class="title">{{item.title}}</span>
     <span class="subject">
      <button v-if="item.children.length>3 || (item.children.length>1 && item.children.some(c=>c.task))" :aria-label="item.title+'　'+subject(item)" type="button" class="link" :aria-expanded="openKey===item.key" @click="openKey=openKey===item.key?null:item.key">{{subject(item)}}</button>
      <template v-else>{{item.subject}}<span v-if="item.children.length&&item.count>1">{{findingCount(item)}}</span></template>
      <span v-if="item.subject!==w('scope.'+item.scope)" class="scope">{{w('scope.'+item.scope)}}</span>
     </span>
     <button v-if="item.action&&item!==primary&&(!item.action.household||canReviewHousehold)" type="button" class="act" :disabled="disabled" @click="run(item)">{{item.action.label}}</button>
     <ul v-if="openKey===item.key" class="children">
      <li v-for="child in item.children" :key="child.id"><button type="button" class="link" :disabled="disabled||!item.action||item.action?.household&&!canReviewHousehold" @click="run(item,child)">{{child.name}}<span v-if="child.count>1" class="text-slate-500"> · {{findingCount({count:child.count})}}</span></button></li>
     </ul>
    </li>
   </ul>
   <button v-if="list.length>LIMIT&&!shown[key]" type="button" class="link more" @click="shown[key]=true">{{w('more',{count:list.length-LIMIT})}}</button>
  </div>
 </section>
</template>
<style scoped>
.worklist{display:grid;gap:.375rem}
.group h3{font-size:.8125rem;font-weight:600;color:#475569;padding:0 .25rem .25rem}
.count{margin-left:.25rem;font-weight:500;color:#475569}
.group>ul{border-top:1px solid #e2e8f0;background:#fff}
.group>ul>li{display:grid;grid-template-columns:auto minmax(0,1fr) auto auto;align-items:center;gap:.25rem .75rem;padding:.375rem .75rem;border-top:1px solid #f1f5f9;font-size:.875rem}
.group>ul>li:first-child{border-top:0}
.title{font-weight:500;color:#0f172a}
.subject{color:#475569;display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;justify-content:flex-end}
.scope{font-size:.75rem;color:#475569}
.chip{display:inline-block;border-radius:999px;padding:.0625rem .5rem;font-size:.75rem;font-weight:600;white-space:nowrap;background:#f1f5f9;color:#334155}
.chip[data-status=fix]{background:#fee2e2;color:#991b1b}
.chip[data-status=confirm]{background:#fef3c7;color:#92400e}
.chip[data-status=waiting]{background:#e0e7ff;color:#3730a3}
.chip[data-status=system]{background:#e2e8f0;color:#334155}
.act{min-height:44px;padding:.25rem .75rem;border:1px solid #cbd5e1;border-radius:.5rem;color:var(--bill-action);font-weight:600;background:#fff;overflow-wrap:anywhere}
.act:hover{background:#f8fafc}
.link{color:var(--bill-action);text-decoration:underline;text-underline-offset:3px;min-height:32px}
.children{grid-column:1/-1;display:flex;flex-wrap:wrap;gap:.25rem 1rem;padding:.25rem 0 .25rem 2.5rem}
.more{margin:.25rem .5rem;font-size:.875rem}
@media (max-width:639px){
 .group>ul>li{grid-template-columns:auto minmax(0,1fr)}
 .subject{grid-column:2;justify-content:flex-start}
 .act{grid-column:1/-1;justify-self:start}
}
</style>
