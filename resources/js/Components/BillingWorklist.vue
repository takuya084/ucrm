<script setup>
// Per-stage work list. Grouping, status and order come from PHP BillingWorklist; this component only renders and navigates.
import {computed,ref} from 'vue'
const props=defineProps({previous:String,work:Object,guide:Object,disabled:Boolean,groupTask:Object,showGroup:Boolean,names:Array,doneText:String,lead:Object})
const emit=defineEmits(['begin','visit','household'])
const copy=computed(()=>props.guide.ui.worklist)
const next=computed(()=>props.work?.next)
const fixNext=computed(()=>next.value?.kind==='fix'?props.work.blocking[0]:null)
const w=(key,values={})=>String(key.split('.').reduce((o,k)=>o?.[k],copy.value)??'').replace(/\{(\w+)\}/g,(_,n)=>values[n]??'')
// A problem shown as the next action is not repeated in the list.
const groupShown=computed(()=>!props.lead&&props.showGroup&&props.groupTask)
const sameAsGroup=item=>groupShown.value&&item.action?.task?.key===props.groupTask.key&&!item.children?.length
// The server's current task is shown as the next action; its own line is not repeated below.
const sameAsLead=item=>props.lead&&item.children?.length===1&&item.children[0].id===props.lead.child&&item.children[0].task?.key===props.lead.key
const sections=computed(()=>[['blocking',(props.work?.blocking??[]).slice(fixNext.value&&!groupShown.value&&!props.lead?1:0).filter(item=>!sameAsGroup(item)&&!sameAsLead(item))],['advisory',props.work?.advisory?.filter(i=>i.status!=='system')??[]],['system',props.work?.advisory?.filter(i=>i.status==='system')??[]],['waiting',props.work?.waiting??[]]].filter(([,list])=>list.length))
// Keep the grouped finding (all affected children) when it already
// offers the same action as the single-child recommendation.
const repeatedLead=computed(()=>props.lead&&sections.value.some(([,items])=>
 items.some(i=>i.action&&i.children?.some(c=>c.id===props.lead.child&&c.task?.key===props.lead.key))))
const showNext=computed(()=>{
 if(repeatedLead.value)return false
 if(groupShown.value)return !props.groupTask.ids?.length||props.groupTask.due||props.groupTask.unverified
 return props.lead||next.value?.kind!=='waiting'
})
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
// Up to three children are named; more are counted and listed on demand.
const subject=item=>item.children?.length>3?w('children',{count:item.children.length}):item.subject
</script>
<template>
 <section v-if="work" id="stage-findings" tabindex="-1" class="worklist" data-testid="billing-worklist" :aria-label="w('next')">
  <div v-if="showNext" class="next" :data-kind="lead?'fix':groupShown?'action':next?.kind||'none'">
   <div class="min-w-0 flex-1">
    <p class="eyebrow">{{w('next')}}</p>
    <template v-if="lead">
     <p class="headline">{{lead.title}}</p>
     <p class="meta"><span>{{lead.subject}}</span></p>
    </template>
    <template v-else-if="groupShown">
     <p class="headline">{{groupTask.title}}</p>
     <p class="meta"><span v-if="names?.length&&names.length<=3">{{names.join('、')}}</span><span v-else-if="groupTask.ids">{{w('children',{count:groupTask.ids.length})}}</span><span v-if="groupTask.due" :class="groupTask.urgent?'text-red-800 font-semibold':''">{{guide.ui.plan_due}} {{groupTask.due}}</span><span v-if="groupTask.unverified" class="text-amber-900">{{w('unverified',{count:groupTask.unverified})}}</span></p>
    </template>
    <template v-else-if="fixNext">
     <p class="headline"><span class="chip" data-status="fix">{{w('status.'+fixNext.status)}}</span>{{fixNext.title}}</p>
     <p class="meta"><span>{{subject(fixNext)}}</span><span v-if="work.blocking.length>1">{{w('more',{count:work.blocking.length-1})}}</span></p>
    </template>
    <p v-else-if="next?.kind==='done'" class="headline text-emerald-800">{{doneText||w('done')}}</p>
    <p v-else-if="previous" class="headline text-slate-700">{{w('previous')}}</p>
    <p v-else class="headline text-slate-700">{{w('none')}}</p>
   </div>
   <slot name="action">
    <button v-if="fixNext&&!groupShown&&!lead&&fixNext.action" type="button" class="primary" :disabled="disabled" @click="run(fixNext)">{{fixNext.action.label}}</button>
   </slot>
  </div>
  <div v-for="[key,list] in sections" :key="key" class="group" :data-section="key">
   <h3>{{key==='blocking'&&(lead||fixNext&&!groupShown)?w('blocking_more'):w(key)}} <span class="count">{{list.length}}</span></h3>
   <p v-if="key==='waiting'&&next?.kind==='waiting'" class="meta">{{w('waiting_only')}}</p>
   <ul>
    <li v-for="item in list.slice(0,shown[key]?undefined:LIMIT)" :key="item.key" :data-scope="item.scope">
     <span class="chip" :data-status="item.status">{{w('status.'+item.status)}}</span>
     <span class="title">{{item.title}}</span>
     <span class="subject">
      <button v-if="item.children?.length>3" type="button" class="link" :aria-expanded="openKey===item.key" @click="openKey=openKey===item.key?null:item.key">{{subject(item)}}</button>
      <template v-else>{{item.subject}}</template>
      <span v-if="item.subject!==w('scope.'+item.scope)" class="scope">{{w('scope.'+item.scope)}}</span>
     </span>
     <button v-if="item.action" type="button" class="act" :disabled="disabled" @click="run(item)">{{item.action.label}}</button>
     <ul v-if="openKey===item.key" class="children">
      <li v-for="child in item.children" :key="child.id"><button type="button" class="link" :disabled="disabled||!child.task&&!item.action" @click="run(item,child)">{{child.name}}<span v-if="child.count>1" class="text-slate-500"> · {{w('days',{count:child.count})}}</span></button></li>
     </ul>
    </li>
   </ul>
   <button v-if="list.length>LIMIT&&!shown[key]" type="button" class="link more" @click="shown[key]=true">{{w('more',{count:list.length-LIMIT})}}</button>
  </div>
 </section>
</template>
<style scoped>
.worklist{display:grid;gap:.75rem}
.next{display:flex;flex-wrap:wrap;align-items:center;gap:.75rem 1.25rem;padding:1rem 1.25rem;border-top:1px solid #dbe3f0;background:#fff}
.next[data-kind=fix]{border-color:#f3c7c2;background:#fffaf9}
.eyebrow{font-size:.75rem;font-weight:600;letter-spacing:.02em;color:#64748b}
.headline{margin-top:.125rem;font-size:1.0625rem;font-weight:700;color:#0f172a;display:flex;flex-wrap:wrap;align-items:center;gap:.5rem}
.meta{margin-top:.25rem;display:flex;flex-wrap:wrap;gap:.75rem;font-size:.875rem;color:#475569}
.primary{min-height:44px;border-radius:.5rem;background:#1e40af;padding:.5rem 1rem;font-weight:700;color:#fff}
.primary:disabled{opacity:.5}
.group h3{font-size:.8125rem;font-weight:600;color:#475569;padding:0 .25rem .25rem}
.count{margin-left:.25rem;font-weight:500;color:#94a3b8}
.group>ul{border:1px solid #e2e8f0;border-radius:.625rem;background:#fff}
.group>ul>li{display:grid;grid-template-columns:auto minmax(0,1fr) auto auto;align-items:center;gap:.25rem .75rem;padding:.375rem .75rem;border-top:1px solid #f1f5f9;font-size:.875rem}
.group>ul>li:first-child{border-top:0}
.title{font-weight:500;color:#0f172a}
.subject{color:#475569;display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;justify-content:flex-end}
.scope{font-size:.75rem;color:#94a3b8}
.chip{display:inline-block;border-radius:999px;padding:.0625rem .5rem;font-size:.75rem;font-weight:600;white-space:nowrap;background:#f1f5f9;color:#334155}
.chip[data-status=fix]{background:#fee2e2;color:#991b1b}
.chip[data-status=confirm]{background:#fef3c7;color:#92400e}
.chip[data-status=waiting]{background:#e0e7ff;color:#3730a3}
.chip[data-status=system]{background:#e2e8f0;color:#334155}
.act{min-height:40px;padding:.25rem .75rem;border:1px solid #cbd5e1;border-radius:.5rem;color:#1e3a8a;font-weight:600;background:#fff;white-space:nowrap}
.act:hover{background:#f8fafc}
.link{color:#1e3a8a;text-decoration:underline;text-underline-offset:3px;min-height:32px}
.children{grid-column:1/-1;display:flex;flex-wrap:wrap;gap:.25rem 1rem;padding:.25rem 0 .25rem 2.5rem}
.more{margin:.25rem .5rem;font-size:.875rem}
@media (max-width:639px){
 .group>ul>li{grid-template-columns:auto minmax(0,1fr)}
 .subject{grid-column:2;justify-content:flex-start}
 .act{grid-column:1/-1;justify-self:start}
}
</style>
