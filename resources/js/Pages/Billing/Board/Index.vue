<script setup>
import {monthLink} from '@/billing/monthLink.mjs'
import TaskArt from '@/Components/TaskArt.vue'

import {useBillingDraft} from '@/billing/useBillingDraft'
import {billingText} from '@/billing/text'
import BillingCheckGuide from '@/Components/BillingCheckGuide.vue'
import {scopeLabel} from '@/billing/indicators.mjs'
import {coach,prerequisite} from '@/billing/coach.mjs'
import BillingSign from '@/Components/BillingSign.vue'
import {acknowledgement,currentWork} from '@/billing/boardSummary.mjs'
import {legend as signs} from '@/billing/indicators.mjs'
import Coach from '@/Components/BillingCoach.vue'
import StageCells from '@/Components/BillingStageCells.vue'
import {conflicts,columns,changedColumns,stageTasks,actionStage,dayColumn} from '@/billing/stageSheet.mjs'
import DaySheet from '@/Components/BillingDaySheet.vue'
import {locate,useBoardVisit} from '@/billing/boardVisit'
import Layout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import WorkflowTask from '@/Components/BillingWorkflowTask.vue'
import NoticePanel from '@/Components/BillingNoticePanel.vue'
import IssuePanel from '@/Components/BillingIssuePanel.vue'
import ActionGuide from '@/Components/BillingActionGuide.vue'
import TimeInput from '@/Components/TimeInput.vue'
import FlowMap from '@/Components/BillingFlowMap.vue'
import BillingCalendar from '@/Components/BillingCalendar.vue'
import DonePanel from '@/Components/BillingDonePanel.vue'
import HouseholdReview from './HouseholdReview.vue'
import Worklist from '@/Components/BillingWorklist.vue'
import {Head,Link,router,usePage} from '@inertiajs/vue3'
import {useSheetTop} from '@/billing/useSheetTop'
import {provide,computed,reactive,ref,watch,nextTick,onMounted,onUnmounted} from 'vue'
const props=defineProps({board:Object,guideDetail:{type:Boolean,default:true},focusChildId:Number});
const t=(key,values={})=>billingText(props.board.guide,key,values);
const page=usePage()
const month=ref(props.board.month),filter=ref('all'),search=ref(''),expanded=ref(null),selected=ref([]),busy=ref(false)
const focusId=ref(props.focusChildId)
const focusedRow=computed(()=>props.board.rows.find(row=>row.child_id===focusId.value))
const practiceScenario={actual:'basics',ready:'ordinary',prepared:'ordinary',rejected:'rejected',resubmission:'rejected',resubmission_wait:'rejected',invoice_correction:'guardian_correction',held:'late'}
const targetQuery=ref('')
const targetList=computed(()=>targets.value.filter(r=>r.display_name.includes(targetQuery.value.trim())))
const dialog=ref(null),operation=ref(null),targets=ref([]),localError=ref('')
const data=reactive({date:new Date().toLocaleDateString('sv-SE',{timeZone:'Asia/Tokyo'}),reason:'',amount:0,receipt_status:'',export_id:'',reference:''})
const delivery=computed(()=>['deliver','proxy'].includes(operation.value))
const grantDifference=computed(()=>operation.value==='grant' && data.amount!=='' &&
 Number(data.amount)!==Number(targets.value[0]?.insurance))
const roles=reactive({}),editing=reactive({}),payments=reactive({})
watch(()=>props.focusChildId,(id)=>{focusId.value=id;expanded.value=id},{immediate:true})
watch(()=>props.board,()=>{selected.value=[];busy.value=false;nextTick(openNoticeAnchor)})
function openNotices(){
 const box=document.getElementById('billing-notices')
 if(!box)return
 box.open=true
 box.querySelector('summary').focus({preventScroll:true})
 box.scrollIntoView({block:'start'})
}
function openNoticeAnchor(){
 if(window.location.hash==='#billing-notices'&&keyNow.value==='submission')openNotices()
}
const money=v=>v==null?'—':Number(v).toLocaleString()+t('ui_08002c6675')
const resumeStage=new URLSearchParams(page.url.split('?')[1]).get('resume_stage')
// Only a navigation hint survives a login. No names, drafts, or authority.
const resumeKey=page.props.auth?.user?.id&&page.props.auth?.facility?.id?
 'billing.stage.'+page.props.auth.user.id+'.'+page.props.auth.facility.id:null
const lastVisit=ref(null)
onMounted(()=>{
 if(!resumeKey)return
 try{
  const prior=JSON.parse(localStorage.getItem(resumeKey))
  if(prior&&/^\d{4}-(0[1-9]|1[0-2])$/.test(prior.month)&&Date.now()-prior.at<30*86400000&&props.board.flow.some(s=>s.key===prior.key))lastVisit.value=prior
 }catch{}
})
function savePosition(key){
 if(!resumeKey||!key)return
 try{localStorage.setItem(resumeKey,JSON.stringify({key,month:props.board.month,at:Date.now()}))}catch{}
}
const stageFilter=ref(typeof window!=='undefined'&&window.location.hash==='#billing-notices'?'submission':props.board.flow.find(item=>item.key===resumeStage)?.key??null)

const returnedId=ref(null),originCell=ref(null),activeTarget=ref(null),capDirty=ref(false)
const editError=ref('')
const chosen=computed(()=>props.board.rows.find(r=>r.child_id===expanded.value))
const defaultRole=row=>row.role.role==='self'?'self':String(row.role.manager_id||'')
let initialEdit='',dialogOriginal=''
const dirty=computed(()=>{
 const id=expanded.value
 if(!chosen.value)return false
 if(editing[id])return JSON.stringify(editing[id])!==initialEdit
 return capDirty.value || !!(payments[id]?.amount||payments[id]?.date) ||
  (roles[id]!=null && roles[id]!==defaultRole(chosen.value))
})
const isEditing=computed(()=>!!Object.keys(editing).length||dirty.value||!!household.value?.dirty)
const household=ref(null)
const householdGroup=row=>props.board.reviewHousehold&&props.board.households?.find(h=>h.child_id===row.child_id)?.group
const detailPanel=ref(null)
// Native scroll anchoring may follow the next child when the panel expands.
function togglePanel(name,event){
 const trigger=event.currentTarget
 const top=trigger.getBoundingClientRect().top
 detailPanel.value=detailPanel.value===name?null:name
 nextTick(()=>{
  if(!trigger.isConnected)return
  const shift=trigger.getBoundingClientRect().top-top
  if(shift)window.scrollBy({top:shift,behavior:'instant'})
 })
}
const hasDiagnosis=row=>row.state!=='actual'&&row.diagnostics.some(issue=>!row.on_hold||issue.code!=='state_held')
watch(expanded,id=>{
 const row=id&&props.board.rows.find(r=>r.child_id===id)
 detailPanel.value=row&&keyNow.value!=='actual'&&row.kind==='fix'?'diagnosis':null
},{flush:'sync'})
const savedHousehold=ref([])
function savedMembers(ids){
 savedHousehold.value=ids
 const row=props.board.rows.find(r=>ids.includes(r.child_id))
 if(!row)return
 returnedId.value=row.child_id
 nextTick(()=>{
  const target=document.getElementById('row-'+row.child_id)??document.getElementById('households')
  target?.focus({preventScroll:true})
  const rect=target?.getBoundingClientRect()
  if(rect&&(rect.top<ledgerBottom()||rect.bottom>innerHeight-80))target.scrollIntoView({block:'center',behavior:'instant'})
 })
}

const changed=()=>household.value?.dirty || dirty.value || (dialog.value?.open && JSON.stringify(data)!==dialogOriginal)
const allowLeave=useBillingDraft(changed,()=>busy.value)
const batch=ref(false)
const {review,rememberTask,previousMonth,restoring,restoreFailed}=useBoardVisit(props,{batch,expanded,filter,stageFilter,search,focusId,selected,returnedId,originCell})
provide('billingSheet',computed(()=>({
 stage:(props.board.flow.indexOf(stage.value)+1)+'. '+stage.value.title,
 child:chosen.value?.display_name,date:editing[expanded.value]?.date,
 back:()=>returnToRow(chosen.value)
})))
function capture(row,node,column){
 lastSave.value=null
 const id=row.child_id
 const cell=node||document.getElementById(column==null?'row-'+id:'cell-'+keyNow.value+'-'+id+'-'+column)
 originCell.value={id:cell?.id,offset:cell?.getClientRects().length?cell.getBoundingClientRect().top:originCell.value?.offset}
}
function clearDraft(){
 household.value?.discard()
 const id=expanded.value
 delete editing[id]
 delete roles[id]
 delete payments[id]
 editError.value=''
 capDirty.value=false
 activeTarget.value=null
 originCell.value=null
}
function finishRow(row){
 const prior=originCell.value
 clearDraft()
 expanded.value=null
 returnedId.value=row.child_id
 nextTick(()=>requestAnimationFrame(()=>{
  const dest=document.getElementById(prior?.id)||document.getElementById('row-'+row.child_id)
  if(!dest)return locate('plan')
  locate(dest.id,false)
  const offset=prior?.offset
  const box=dest.getBoundingClientRect()
  const top=ledgerBottom()+4
  if(offset>=top-4&&offset+box.height<=window.innerHeight-75)window.scrollBy({top:box.top-offset,behavior:'instant'})
  else if(box.top<top||box.bottom>window.innerHeight-75)dest.scrollIntoView({block:'center',behavior:'instant'})
 }))
}
function returnToRow(row){
 if(!allowLeave())return
 review.value=null
 finishRow(row)
}
function cancelAction(){
 if(!allowLeave())return
 dialog.value.close()
 if(operation.value==='hold'&&detailPanel.value==='exception'&&chosen.value){
  detailPanel.value=null
  nextTick(()=>document.getElementById('exception-'+chosen.value?.child_id)?.focus({preventScroll:true}))
  return
 }
 if(chosen.value||originCell.value)finishRow(targets.value[0])
}
function saveOptions(row){
 const before=props.board
 // The editor may have scrolled since the issue was opened. Keep the visible
 // source cell anchored, falling back to the launch position on small screens.
 const source=originCell.value
 if(source?.id){
  const box=document.getElementById(source.id)?.getBoundingClientRect()
  if(box&&box.top>=ledgerBottom()&&box.bottom<=innerHeight-75)source.offset=box.top
 }
 stageFilter.value=keyNow.value
 busy.value=true
 function failed(reason){
  editError.value=reason&&/[\u3040-\u9fff]/.test(reason)?t('work_failed_short')+reason:t('work_failed')
  nextTick(()=>locate('edit-error'))
 }
 return {preserveScroll:true,preserveState:true,
  onSuccess:p=>{
   if(p.props.billingIssue)return failed(p.props.billingIssue.what)
   highlightAfterSave(before,[row])
   finishRow(row)
  },
  onError:errors=>failed(Object.values(errors)[0]),onFinish:()=>busy.value=false}
}
function capEditors(row){
 const open=row.tasks.filter(t=>!t.done&&t.action!=='setup'&&(t.can_record||t.stale))
 const target=activeTarget.value
 if(target==='role')return []
 return target?.startsWith('cap-')?open.filter(t=>'cap-'+t.key===target):open.slice(0,1)
}
function visitCheck(row,item){
 capture(row,null,dayColumn(item))
 rememberTask({child:row.child_id,name:row.display_name,title:item.title,item,key:item.key})
 router.visit(monthLink(item.href))
}
function toggleRow(row){
 if(busy.value)return
 if(expanded.value===row.child_id)return returnToRow(row)
 if(isEditing.value)return
 clearDraft()
 capture(row)
 review.value=null
 expanded.value=row.child_id
 nextTick(()=>locate((keyNow.value==='actual'?'actual-':'work-')+row.child_id,false))
}

function refreshDate(){
 if(document.hidden||props.board.close_available||busy.value||dialog.value?.open||isEditing.value)return
 const today=new Date().toLocaleDateString('sv-SE',{timeZone:'Asia/Tokyo'})
 if(today>=props.board.close_from)router.reload({only:['board']})
}
let timer
onMounted(()=>{timer=setInterval(refreshDate,60000);document.addEventListener('visibilitychange',refreshDate)})
onUnmounted(()=>{clearInterval(timer);document.removeEventListener('visibilitychange',refreshDate)})
const stage=computed(()=>props.board.flow.find(s=>stageFilter.value?s.key===stageFilter.value:s.current)||props.board.flow[0])
const keyNow=computed(()=>stage.value.key)
const complete=computed(()=>stage.value.done===stage.value.total)
const nextStage=computed(()=>props.board.flow.slice(props.board.flow.indexOf(stage.value)+1).find(s=>s.total>s.done))
const stageIds=computed(()=>new Set(stage.value.scope_ids))
const doneIds=computed(()=>new Set(stage.value.completed_ids))
const inStage=row=>stageIds.value.has(row.child_id)||(keyNow.value==='actual'&&(row.on_hold||row.state==='no_claim'))
// BillingWorkflow supplies one monthly roster (kana/name, then ID).
// A task's urgency determines the next action, never a child's position.
const scoped=computed(()=>props.board.rows.filter(inStage))
// Do not offer a mostly empty detail screen for a later stage.
const canInspect=row=>{
 switch(keyNow.value){
 case 'actual':return true
 case 'calculation':return row.actual.done||row.calculated||isHere(row)
 case 'cap':return row.tasks.length||isHere(row)
 case 'submission':return row.calculated||row.finalized||isHere(row)
 case 'acceptance':return row.acceptance.needed||row.finalized&&row.detail_id
 case 'guardian_invoice':return !!row.invoice_id
 case 'guardian_payment':return !!row.invoice_id&&(!stageTasks(row,keyNow.value).some(t=>t.key==='payment')||!!row.overpayment)
 case 'grant':return row.submitted&&!stageTasks(row,keyNow.value).some(t=>t.key==='grant')
 case 'proxy':return !!row.invoice_id&&(row.proxy_ready||row.proxy_delivered)
 }
}
const workFor=row=>stageTasks(row,keyNow.value).map(t=>t.item).filter(Boolean)
const isHere=row=>row.flow_stage===keyNow.value&&!(row.acceptance.needed&&keyNow.value==='guardian_invoice')||row.on_hold&&keyNow.value==='actual'||keyNow.value==='proxy'&&row.state==='complete'
const finished=row=>doneIds.value.has(row.child_id)
const matches=(row,group)=>{
 if(group==='all')return true
 if(group==='guardian')return guardianPending(row)
 if(group==='held')return row.on_hold
 if(row.on_hold||row.state==='no_claim')return false
 const tasks=stageTasks(row,keyNow.value)
 if(group==='done')return finished(row)
 if(finished(row))return false
 const repair=tasks.some(t=>!t.wait&&(t.item?.kind==='fix'||t.item?.blocking||t.mode==='issue'))
 if(keyNow.value==='actual'){
  const issue=repair||row.actual.snapshot[0].some(d=>conflicts(d).length)||!!row.actual.issues.length||!!row.guardian_dispute_date
  const waiting=!issue&&(!props.board.close_available||tasks.some(t=>t.wait&&t.key==='opening'))
  return group===(issue?'attention':waiting?'waiting':'pending')
 }
 if(repair&&keyNow.value!=='cap')return group==='repair'
 if(['calculate','invoice','deliver','proxy'].includes(row.action)&&actionStage[row.action]===keyNow.value)return group==='pending'
 const attention=(row.household_pending&&['cap','submission'].includes(keyNow.value))||tasks.some(t=>!t.wait&&(t.item?.kind==='fix'||t.item?.blocking||t.mode==='issue'||t.key==='preflight'))||isHere(row)&&row.filter_group==='attention'&&row.kind!=='date'
 const waiting=!attention&&(tasks.some(t=>t.wait)||isHere(row)&&row.filter_group==='waiting')
 return group===(attention?'attention':waiting?'waiting':'pending')
}
const guardianPending=row=>!row.finalized&&stageTasks(row,'actual').some(task=>task.key.startsWith('guardian:')&&!task.item?.blocking)
const guardianRows=computed(()=>scoped.value.filter(guardianPending))
const filters=computed(()=>({
 ...(filter.value==='pending'||scoped.value.some(r=>matches(r,'pending'))?{pending:props.board.guide.ui.stage_pending[keyNow.value]}:{}),
 ...(filter.value==='repair'||scoped.value.some(r=>matches(r,'repair'))?{repair:t('stage_fixed')}:{}),
 ...(filter.value==='attention'||scoped.value.some(r=>matches(r,'attention'))?{attention:t(keyNow.value==='actual'?'stage_fixed':'ui_568bbd01e3')}:{}),
 ...(filter.value==='waiting'||scoped.value.some(r=>matches(r,'waiting'))?{waiting:t(keyNow.value==='actual'?'stage_review':'ui_8db6a77ac3')}:{}),
 ...(filter.value==='done'||scoped.value.some(finished)?{done:t('result_'+keyNow.value)}:{}),
 ...(keyNow.value==='actual'&&(guardianRows.value.length||filter.value==='guardian')?{guardian:t('ledger_guardian')}:{}),
 ...(keyNow.value==='actual'&&props.board.filter_counts.held?{held:t('ui_670ec25af8')}:{}),
 all:t('ui_b55eb06d25')
}))
const counts=computed(()=>Object.fromEntries(Object.keys(filters.value).map(k=>[k,k==='all'?props.board.rows.length:scoped.value.filter(r=>matches(r,k)).length])))
const rows=computed(()=>scoped.value.filter(r=>(matches(r,filter.value)||returnedId.value===r.child_id||expanded.value===r.child_id)&&(!search.value||r.name.includes(search.value))))
// Display-only rows must not change the server's scope, action targets or denominator.
const ledgerRows=computed(()=>{
 const eligible=new Set(rows.value.map(row=>row.child_id))
 return props.board.rows.filter(row=>eligible.has(row.child_id)||
  (filter.value==='all'&&!inStage(row)&&(!search.value||row.name.includes(search.value))))
})
const inView=computed(()=>ledgerRows.value.length)
const previousByChild=computed(()=>new Map(scoped.value.map(row=>[
 row.child_id,prerequisite(props.board.flow,stage.value,[row])?.title
])))
const stageName=row=>props.board.flow.find(f=>f.key===row.flow_stage)?.title
const lastSave=ref(null)
const revisit=ref(null)
function showChanges(){
 const saved=revisit.value
 if(!saved||!selectStage(saved.stage))return
 nextTick(()=>{
  lastSave.value=saved
  nextTick(()=>{
   const first=document.querySelector('[data-saved] .saved-cell, [data-saved]')
   if(first)locate(first.querySelector('.saved-cell')?.id||first.id)
   else locate('plan')
  })
 })
}
const inlineAction=ref(null)
watch([keyNow,()=>props.board.month],()=>{savedHousehold.value=[]})
function highlightAfterSave(before,targets,source=keyNow.value){
 const ids=targets.map(r=>r.child_id)
 const columns=changedColumns(before,props.board,source,ids)
 const saved={ids,columns,stage:source}
 revisit.value=saved
 if(source!==keyNow.value)return
 lastSave.value=saved
 const result=props.board.last_action
 if(ids.length===1 && ['receipt','payment','grant','deliver','proxy'].includes(result?.action) &&
    ledgerRows.value.some(r=>r.child_id===ids[0]))inlineAction.value=result
}
const savedRow=row=>lastSave.value?.ids.includes(row.child_id)
const inlineResult=computed(()=>inlineAction.value && inlineAction.value===props.board.last_action)
const allDone=computed(()=>props.board.flow.every(s=>s.done===s.total))
// Keep recheck evidence for repairs and returns from other screens. A routine
// receipt or payment already has its own status and amount in the row.
const showReview=computed(()=>review.value && !expanded.value &&
 (!review.value.saved || review.value.pending.length || !['acceptance','guardian_payment','grant','guardian_invoice','proxy'].includes(keyNow.value)))
watch([keyNow,search,filter,()=>props.board.month],()=>{lastSave.value=null},{flush:'sync'})
watch(()=>props.board,()=>{revisit.value=null;lastSave.value=null},{flush:'sync'})
onMounted(()=>{if(focusedRow.value&&!resumeStage&&!restoring.value)nextTick(()=>locate('row-'+focusId.value))})
// Retain the overview when a partner action is unavailable in the current row.
const visiblePartnerTasks=computed(()=>{
 const result=new Map()
 if(keyNow.value==='cap'){
  for(const row of rows.value){
   if(expanded.value!==row.child_id)result.set(row.child_id,stageTasks(row,'cap'))
  }
 }
 return result
})
const tasks=computed(()=>[props.board.agenda.current,...props.board.agenda.pending].filter(t=>t?.stage===keyNow.value))
const visibleTask=t=>t.ids?t.ids.every(id=>rows.value.some(r=>r.child_id===id)):!t.child||rows.value.some(r=>r.child_id===t.child)
const current=computed(()=>tasks.value.find(visibleTask))
const groupTask=computed(()=>tasks.value.find(t=>t.key!=='office'&&['action','exports','notices'].includes(t.mode)))
const across=computed(()=>[...new Map([...props.board.agenda.alerts,...tasks.value,...props.board.agenda.waiting]
 .filter(t=>t.stage===keyNow.value&&(t.month!==props.board.month||/^(return|claim)-/.test(t.key)))
 .map(t=>[t.key,t])).values()])
const sheetTop=useSheetTop()
const grid=computed(()=>({'--count':columns[keyNow.value].length,'--sheet-top':sheetTop.value+'px'}))
const backStage=computed(()=>prerequisite(props.board.flow,stage.value,rows.value))
const dockVisible=computed(()=>selectedRows.value.length||(!batch.value&&(groupTask.value&&(!focusedRow.value||visibleTask(groupTask.value))||keyNow.value==='actual'&&!props.board.close_available&&scoped.value.some(r=>r.action==='close'))))
function focusAction(){
 const dock=document.getElementById('stage-actions')
 if(!dock)return
 const target=dock.querySelector('button:enabled')??dock
 target.focus()
}
const manual=computed(()=>!focusedRow.value&&primary.value.action==='prepare'&&actionStage[primary.value.action]===keyNow.value&&primary.value.action!==groupTask.value?.key)
function selectStage(key){
 if(!allowLeave())return
 clearDraft()
 returnedId.value=null
 savePosition(key)
 lastVisit.value=null
 stageFilter.value=key
 expanded.value=null
 review.value=null
 filter.value='all'
 search.value=''
 return true
}
function showHeld(){
 if(!selectStage('actual'))return
 filter.value='held'
 nextTick(()=>locate('plan'))
}
function setDetail(detail){if(isEditing.value||busy.value)return;router.patch(route('billing.board.guide-mode'),{detail},{preserveScroll:true,preserveState:true})}
const selectedRows=computed(()=>props.board.rows.filter(r=>selected.value.includes(r.child_id)))
const omitted=computed(()=>operation.value==='prepare'?props.board.rows.filter(r=>!r.finalized&&!r.on_hold&&!r.cap_allocation_review&&!r.guardian_dispute_date&&!r.reduction_unready&&r.state!=='no_claim'&&r.action!=='prepare'&&!targets.value.some(t=>t.child_id===r.child_id)):[])
const conflictsInTargets=computed(()=>targets.value.flatMap(r=>r.actual.snapshot[0].filter(d=>conflicts(d).length).map(d=>r.display_name+'　'+d.date+'　'+conflicts(d).join(' ／ '))))
const showExcluded=ref(false)
const excluded=computed(()=>['close','calculate','prepare','send','invoice','deliver','proxy'].includes(operation.value)?scoped.value.filter(r=>!targets.value.some(t=>t.child_id===r.child_id)):[])
const missingEvidence=computed(()=>targets.value.reduce((sum,row)=>sum+Number(row.guardian_unconfirmed||0),0))
const guardianUnconfirmed=computed(()=>props.board.rows.reduce((sum,row)=>sum+row.guardian_unconfirmed,0))
const guardianDisputes=computed(()=>props.board.rows.filter(row=>row.guardian_dispute_date).length)
const guardianHref=(childId)=>route('billing.daily-records.index',{overview:1,month:props.board.month,child_id:childId,guardian:'pending'})+'#guardian-confirmations'
const professionalAlerts=computed(()=>props.board.rows.reduce((sum,row)=>sum+row.professional_alerts,0))
const extensionAlerts=computed(()=>props.board.rows.reduce((sum,row)=>sum+row.extension_alerts,0))
const extensionHref=childId=>route('billing.extension-support.index',{overview:1,month:props.board.month,child_id:childId})
const transportAlerts=computed(()=>props.board.rows.reduce((sum,row)=>sum+row.transport_alerts,0))
const interofficeHref=childId=>route('billing.interoffice-review.index',{month:props.board.month,child_id:childId})
const reservationHref=childId=>route('billing.reservation-review.index',{overview:1,month:props.board.month,child_id:childId})
const transportHref=(childId)=>route('billing.daily-records.index',{overview:1,month:props.board.month,child_id:childId})+'#transport-reconciliation'
const w=(key,values={})=>String(props.board.guide.ui.worklist?.[key]??'').replace(/\{(\w+)\}/g,(_,n)=>values[n]??'')
const acknowledged=ref(false)
const outcomeUnknown=ref(false)
const batchReview=computed(()=>acknowledgement(targets.value))
const pendingOutside=computed(()=>props.board.rows.filter(r=>!r.finalized&&!r.on_hold&&r.state!=='no_claim'&&!targets.value.some(t=>t.child_id===r.child_id)&&!omitted.value.includes(r)))
const targetUnverified=computed(()=>batchReview.value.total)
const prepareChecks=computed(()=>Object.entries(batchReview.value.areas).map(([key,{total,shared}])=>{
 const split=shared&&shared<total?t('mixed_parts',{shared,local:total-shared}):''
 return {key,text:props.board.guide.ui.preflight.areas[key]+' '+total+w('unit')+split}
}))
const omittedBlocked=computed(()=>omitted.value.some(row=>!row.can_hold&&!row.invoice_correction?.open&&!row.invoice_correction?.closed))
const matchingExports=computed(()=>pendingExports.value.filter(file=>
 file.child_ids?.length===targets.value.length&&targets.value.every(row=>file.child_ids.includes(row.child_id))))
const pendingExports=computed(()=>props.board.exports.filter(e=>!e.is_submitted))
const primary=computed(()=>{
 if(props.board.primary.action==='send'){
  const file=pendingExports.value.find(e=>e.child_ids?.length&&e.child_ids.every(id=>props.board.rows.find(r=>r.child_id===id)?.action==='send'))
  if(file)return {...props.board.primary,ids:file.child_ids,export_id:file.id}
 }
 return props.board.primary
})
const labels={close:t('ui_0e066a6038'),calculate:t('ui_36621d7431'),prepare:t('ui_e540762a27'),send:t('ui_2980656b4d'),invoice:t('ui_3b52a58d91'),hold:t('ui_e06a1f4599'),release:t('ui_f91f57b1c2'),receipt:t('ui_96a219cb09'),grant:t('ui_d5f282a925'),deliver:t('ui_bf338987d4'),proxy:t('ui_3338004dc9')}
function inspection(row,short=false){
 if(expanded.value===row.child_id)return t('ui_322134e6c3')
 if(keyNow.value==='actual')return t('ledger_details')
 if(row.overpayment&&keyNow.value==='guardian_payment')return t('ui_d5765b3ddc')
 if(isHere(row)&&rowAction[row.action])return rowAction[row.action]
 return t(short?'sheet_detail_short':'sheet_detail')
}
const rowAction={invoice_correction:t('correction_title'),calculate:t('ui_4217608556'),prepare:t('ui_99a1464430'),send:t('ui_6cee75b34e'),invoice:t('ui_30c14603ae'),detail:t('ui_ab9bfa0188'),review:t('sheet_days'),payment:t('ui_af24deee0d'),grant:t('ui_48aac200c6'),deliver:t('ui_eb4543bb80'),proxy:t('ui_ff9cfb786f'),release:t('ui_e05600f15b'),correction:t('ui_f0c26c4679')}
const tone=r=>keyNow.value==='guardian_payment'&&r.overpayment?'bg-amber-50 text-amber-900':r.state==='complete'?'bg-emerald-50 text-emerald-800':r.state==='ready'?'bg-blue-50 text-blue-800':r.state.includes('error')||r.state==='rejected'?'bg-red-50 text-red-800':'bg-slate-100 text-slate-700'
function start(action,ids,extra={}){
 if(outcomeUnknown.value||busy.value||dialog.value?.open)return
 if(isEditing.value){editError.value=t('work_editing');nextTick(()=>locate('edit-error'));return}
 if(action==='close'&&!props.board.close_available)return
 lastSave.value=null
 review.value=null
 if(expanded.value&&ids.length===1&&ids[0]===expanded.value)stageFilter.value=keyNow.value
 else if(expanded.value){clearDraft();expanded.value=null}
 if(action==='hold'&&ids.length===1&&!batch.value){
  stageFilter.value=keyNow.value
  capture(props.board.rows.find(r=>r.child_id===ids[0]))
 }
 data.receipt_status=''
 data.date=new Date().toLocaleDateString('sv-SE',{timeZone:'Asia/Tokyo'})
 acknowledged.value=false
 targetQuery.value='';localError.value='';operation.value=action;targets.value=props.board.rows.filter(r=>ids.includes(r.child_id));data.reason='';data.reference='';data.export_id=extra.export_id||'';data.amount=targets.value[0]?.insurance||0
 dialogOriginal=JSON.stringify(data)
 showExcluded.value=false
 nextTick(()=>{
  const guide=dialog.value.querySelector('[data-testid="billing-action-guide"]')
  if(guide)guide.open=false
  dialog.value.showModal()
  dialog.value.scrollTop=0
  dialog.value.querySelector('h2').focus({preventScroll:true})
 })
}
function submit(){
 if(outcomeUnknown.value||busy.value||!operation.value||!targets.value.length||targetQuery.value.trim())return
 const action=operation.value;const payload={}
 const before=props.board
 const sourceStage=keyNow.value
 if(targets.value.length===1&&originCell.value)rememberTask({child:targets.value[0].child_id})
 if(['send','receipt','grant','deliver','proxy'].includes(action))payload.date=data.date
 if(action==='hold'||grantDifference.value||action==='prepare')payload.reason=data.reason
 if(action==='prepare'&&targetUnverified.value){
  if(!acknowledged.value)return
  payload.acknowledged=targetUnverified.value
  payload.ack_basis=Object.fromEntries(targets.value.filter(r=>r.preflight).map(r=>[r.child_id,r.preflight.basis]))
 }
 if(action==='prepare'&&omitted.value.length)payload.defer_tokens=Object.fromEntries(omitted.value.map(r=>[r.child_id,r.token]))
 if(action==='send')payload.export_id=Number(data.export_id)
 if(action==='receipt')payload.receipt_status=data.receipt_status
 if(action==='grant')payload.amount=Number(data.amount)
 if(['deliver','proxy'].includes(action))payload.reference=data.reference
 let answered=false
 const endpoint=route('billing.board.action')
 const stop=router.on('exception',event=>{
  const error=event.detail.exception
  if(error?.isAxiosError&&!error.response&&error.config?.url&&new URL(error.config.url,location.href).href===new URL(endpoint,location.href).href)event.preventDefault()
 })
 busy.value=true
 router.post(endpoint,{month:props.board.month,action,child_ids:targets.value.map(r=>r.child_id),tokens:Object.fromEntries(targets.value.map(r=>[r.child_id,r.token])),confirmed:true,data:payload},{preserveScroll:true,onSuccess:p=>{
   answered=true
   if(p.props.billingIssue){acknowledged.value=false;localError.value=p.props.billingIssue.what||t('work_failed');dialog.value.scrollTop=0;return}
   // The last delivery can make the server point back to step 1 for held
   // children. Keep the recorded notices in view until the user moves on.
   const stayOnNotices=sourceStage==='proxy'&&action==='proxy'
   if(stayOnNotices)stageFilter.value=sourceStage
   savePosition(stayOnNotices?sourceStage:props.board.flow.find(s=>s.current)?.key)
   dialog.value.close()
   if(stayOnNotices&&complete.value&&filter.value!=='all'){
    filter.value='all'
    nextTick(()=>highlightAfterSave(before,targets.value))
   }else highlightAfterSave(before,targets.value,sourceStage)
   if(expanded.value||originCell.value)finishRow(chosen.value||targets.value[0])
   else if(!stayOnNotices&&stageFilter.value&&complete.value){stageFilter.value=null;filter.value='all';nextTick(()=>locate('plan'))}
   else nextTick(()=>locate('plan'))
  },onError:errors=>{answered=true;acknowledged.value=false;localError.value=errors['data.acknowledged']||t('work_failed');dialog.value.scrollTop=0},onFinish:()=>{
   stop()
   busy.value=false
   if(!answered){
    outcomeUnknown.value=true
    acknowledged.value=false
    localError.value=t('outcome_unknown')
    if(dialog.value)dialog.value.scrollTop=0
   }
  }})
}
function navigatePrimary(href){
 if(href.endsWith('#billing-notices'))return openNotices()
 const fix=props.board.office_issues[0]?.issue?.fixes[0]?.href
 if(fix && fix.split('#')[0]===href)href=fix
 router.visit(monthLink(href))
}
function fixIssue(action,row=null,issue=page.props.billingIssue){
 if(action==='reload'){router.reload();return}
 if(action==='hold'&&row?.can_hold){start('hold',[row.child_id]);return}
 if(!row && issue?.code?.startsWith('notice_'))return openNotices()
 if(!row)row=props.board.rows.find(r=>r.child_id===expanded.value)
 if(!row){document.querySelector('main article button')?.focus();return}
 if(row.on_hold&&issue?.code==='state_held')return openWork(row,{target:'hold'})
 if(issue?.code?.startsWith('grant_'))return openWork(row,{target:'grant'})
 const item=row.work.find(w=>row.state==='cap_wait'?w.key.startsWith('cap:'):true)
 if(row.state==='actual_error' && item)return openWork(row,item)
 const target={actual:'actual',uncalculated:'execute',calculation_error:'actual',grant_wait:'grant',
  unpaid:'payment',invoice:'payment',proxy:'payment',held:'hold',certificate:'role',prepared:'exports',
  cap_wait:'role',rejected:'receipt',submitted:'payment'}[row.state]
 if(row.state==='cap_wait' && item?.key.startsWith('cap:'))return openWork(row,item)
 if(row.state==='submitted' && row.acceptance.needed)return openWork(row,{target:'receipt'})
 if(row.state==='submitted')return start('invoice',[row.child_id])
 if(row.state==='guardian_review')return openWork(row,row.work.find(w=>w.blocking)||{target:'list'})
 openWork(row,{target:target||'list'})
}
const batchAction=(r,action)=>action==='hold'?r.can_hold&&keyNow.value==='actual':
 action==='release'?r.on_hold&&keyNow.value==='actual':actionStage[action]===keyNow.value&&r.action===action&&!(r.acceptance.needed&&keyNow.value==='guardian_invoice')
const showException=row=>!batch.value&&!isEditing.value&&batchAction(row,'hold')
const operations=['close','calculate','prepare','invoice','deliver','proxy','hold','release']
const canSelect=row=>operations.some(action=>batchAction(row,action))
const selectable=computed(()=>rows.value.filter(canSelect))
function toggleAll(){selected.value=selectable.value.every(r=>selected.value.includes(r.child_id))?[]:selectable.value.map(r=>r.child_id)}
function toggleBatch(){
 if(isEditing.value)return
 if(expanded.value){clearDraft();expanded.value=null}
 selected.value=[];batch.value=!batch.value}
watch([filter,stageFilter,search,focusId,()=>props.board],()=>{selected.value=[];batch.value=false})
watch(search,()=>{returnedId.value=null;review.value=null;if(!isEditing.value){clearDraft();expanded.value=null}},{flush:'sync'})
function begin(task){
 if(!task || busy.value || isEditing.value)return
 savePosition(keyNow.value)
 review.value=null
 const row=props.board.rows.find(r=>r.child_id===task.child)
 if(task.source){clearDraft();expanded.value=null}
 if(row&&task.source){stageFilter.value=keyNow.value;capture(row,task.source)}
 const {source,...request}=task
 if(task.direct) {
  rememberTask({...request,anchor:originCell.value?.id,offset:originCell.value?.offset})
  return router.visit(monthLink(task.direct))
 }
 if(task.mode==='exports')return locate('exports')
 if(task.mode==='notices')return openNotices()
 if(task.mode==='action'){
  if(row && task.key==='send' && !task.export_id)return locate('exports')
  return start(task.key,task.ids,task)
 }
 if(task.mode==='link' || task.item?.href){
  stageFilter.value=keyNow.value
  rememberTask({...request,anchor:originCell.value?.id,offset:originCell.value?.offset})
  return router.visit(monthLink(task.href||task.item.href))
 }
 if(!row)return
 if(task.key==='receipt'){
  return start('receipt',[row.child_id])
 }
 if(!rows.value.includes(row)){
  search.value=''
  stageFilter.value=task.stage
  filter.value='all'
 }
 expanded.value=row.child_id
 review.value=null
 if(task.mode==='issue'){
  if(row.on_hold&&row.diagnostics[task.index]?.code==='state_held')return nextTick(()=>locate('reason-'+row.child_id))
  detailPanel.value='diagnosis'
  return nextTick(()=>locate('issue-'+row.child_id+'-'+task.index))
 }
 openWork(row,task.item||{target:task.target})
}
function visitWork(href){
 if(!allowLeave())return
 stageFilter.value=keyNow.value
 rememberTask({key:'worklist',stage:keyNow.value})
 router.visit(monthLink(href))
}
function openHousehold(group=null){
 if(keyNow.value!=='cap'&&!selectStage('cap'))return
 stageFilter.value='cap'
 nextTick(()=>{if(group&&household.value?.open)household.value.open(group);else locate('households')})
}
function runFix(item){
 const action=item.action
 if(action.household)return openHousehold(action.household)
 if(item.children?.length===1&&item.children[0].task)return begin(item.children[0].task)
 if(action.href)return visitWork(action.href)
 if(action.task)return begin(action.task)
}
function saveRole(row){
 if(busy.value)return
 const manager=roles[row.child_id]??defaultRole(row)
 router.post(route('billing.workflow.record'),{month:props.board.month,key:'role:'+row.child_id,token:row.role.token,revision:props.board.revision,confirmed:true,data:manager==='self'?{role:'self',persist:true}:{role:'other',manager_id:Number(manager),persist:true}},{...saveOptions(row)})
}
function openWork(row,item){
 const id=row.child_id
 const target=item.target
 const dest=item.missing||item.record||target==='actual'||target==='hold'?'actual':
  target==='role'||target?.startsWith('cap-')?'cap':target==='exports'?'submission':
  target==='receipt'?'acceptance':target==='grant'?'grant':target==='payment'?actionStage[row.action]:null
 if(dest&&dest!==keyNow.value)selectStage(dest)
 expanded.value=id
 activeTarget.value=target
 if(item.record||item.missing)capture(row,null,dayColumn(item))
 if(item.missing && !row.finalized){
  if(isEditing.value){editError.value=t('work_editing');return}
  stageFilter.value=keyNow.value
  editing[id]={missing:true,date:item.missing,status:'',token:row.token,check_in_time:'',check_out_time:''}
  editError.value=''
  initialEdit=JSON.stringify(editing[id])
  nextTick(()=>{if(locate('missing-'+id,false))frameEditor(document.getElementById('missing-'+id))})
  return
 }
 if(item.href)return router.visit(monthLink(item.href))
 const record=row.actual.snapshot[0].find(r=>r.id===item.record)
 if(record&&!row.finalized)return editRecord(row,record,item.field)
 nextTick(()=>{
  if(target==='hold'&&locate('reason-'+id))return
  if(!locate(item.target==='exports'?'exports':item.target+'-'+id))locate('work-'+id)
 })
}
function ledgerBottom(){
 const header=document.querySelector('.ledger-header')
 return sheetTop.value+(header&&getComputedStyle(header).position==='sticky'?header.offsetHeight:0)
}
// Fit the original row and the editor together when there is room.
// At high zoom keep the input visible, without trapping native scrolling.
function frameEditor(input){
 const row=input.closest('article')?.querySelector('.sheet-row')
 const form=input.closest('form')
 if(!row||!form)return
 const top=ledgerBottom()+6
 const dock=document.getElementById('stage-actions')
 const bottom=innerHeight-(dock&&getComputedStyle(dock).position==='sticky'?dock.offsetHeight:0)-10
 const start=row.getBoundingClientRect().top
 const end=form.getBoundingClientRect().bottom
 if(end-start<=bottom-top&&(start<top||end>bottom)){
  window.scrollBy({top:start-top,behavior:'instant'})
 }else{
  const box=input.getBoundingClientRect()
  if(box.top<top||box.bottom>bottom||document.elementFromPoint(box.left+8,box.top+10)!==input)
   input.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'})
 }
}
function editRecord(row,record,field=null){
 unchangedNotice.value=false
 if(row.finalized||busy.value)return
 if(!isEditing.value)expanded.value=row.child_id
 if(isEditing.value){editError.value=t('work_editing');return}
 stageFilter.value=keyNow.value
 editError.value=''
 const issues=row.work.filter(w=>w.record===record.id)
 const issue=issues.find(w=>w.field===field)
 editing[row.child_id]={...record,field,issue,missingTime:field && !record[field] && issues.length===1,originalSchool:record.school_day,token:row.token,check_in_time:record.check_in_time?.slice(0,5)||'',check_out_time:record.check_out_time?.slice(0,5)||'',school_day:record.school_day==null?'':record.school_day?'1':'0',shortening_reason:record.billing_context?.shortening_reason||'none'}
 initialEdit=JSON.stringify(editing[row.child_id])
 if(!field)capture(row,null,0)
 nextTick(()=>{
  const id=(field||'check_in_time')+'-'+row.child_id
  locate(id,false)
  requestAnimationFrame(()=>{
   const input=document.getElementById(id)
   if(!input||input!==document.activeElement)return
   frameEditor(input)
  })
 })
}
function lockedTime(record,key){
 return !!record.field && record.field!==key && record.missingTime && !!record[key]
}
const unchangedNotice=ref(false)
const unchanged=row=>!editing[row.child_id]?.missing && !editing[row.child_id]?.missingTime && JSON.stringify(editing[row.child_id])===initialEdit
function saveRecord(row){
 if(busy.value)return
 // TimeInput commits on change. Let the button take focus before comparing
 // the validated edit with its baseline. A no-op must not send a PATCH.
 unchangedNotice.value=unchanged(row)
 if(unchangedNotice.value)return
 const record=editing[row.child_id]
 busy.value=true
 if(record.missing){
  const times=record.status==='attended'?{check_in_time:record.check_in_time,check_out_time:record.check_out_time}:{}
  router.post(route('billing.board.actual.register'),{month:props.board.month,child_id:row.child_id,date:record.date,token:record.token,status:record.status,confirmed:true,...times},saveOptions(row))
  return
 }
 const school=record.school_day===''?null:record.school_day==='1'
 router.patch(route('billing.board.actual',record.id),{month:props.board.month,...(record.missingTime?{repair_time:record.field}:{}),token:record.token,child_id:row.child_id,...(row.service_type==='jidou'||school===record.originalSchool?{}:{school_day:school}),check_in_time:record.check_in_time||null,check_out_time:record.check_out_time||null,status:record.status,shortening_reason:record.shortening_reason,billing_target:record.billing_target,pickup_done:record.pickup_done,dropoff_done:record.dropoff_done},saveOptions(row))
}
function pay(row){
 if(busy.value)return
 const p=payments[row.child_id];if(!p)return
 router.post(route('billing.board.action'),{month:props.board.month,action:'payment',child_ids:[row.child_id],tokens:{[row.child_id]:row.token},confirmed:true,data:{amount:Number(p.amount),date:p.date}},{...saveOptions(row)})
}
const batchOptions=computed(()=>{
 if(!selectedRows.value.length)return []
 return operations.filter(action=>selectedRows.value.every(r=>batchAction(r,action)))
})
function follow(step){
 if(busy.value||isEditing.value||outcomeUnknown.value)return
 if(step.kind==='fix')return runFix(step.item)
 if(step.kind==='stage'){selectStage(step.key);nextTick(()=>locate('plan'));return}
 if(step.kind==='findings')return locate('stage-findings')
 if(step.kind==='dock')return focusAction()
 if(step.kind==='task'){
  const source=document.querySelector('[data-work="work-'+step.task.child+'-'+CSS.escape(step.task.key)+'"]')
  return source?source.click():begin(step.task)
 }
 if(step.kind==='day'){
  if(step.row.finalized)return toggleRow(step.row)
  expanded.value=step.row.child_id
  editRecord(step.row,step.day)
 }
}
const workNow=computed(()=>currentWork(props.board.worklist?.stages?.[keyNow.value],props.board.reservation_review))
const coachContext=computed(()=>({stage:stage.value,board:props.board,work:workNow.value,
 rows:rows.value,group:groupTask.value&&visibleTask(groupTask.value)?groupTask.value:null,
 next:nextStage.value,previous:backStage.value,editing:isEditing.value,labels,
 batch:batch.value,selected:selectedRows.value,options:batchOptions.value}))
const tip=computed(()=>coach(coachContext.value))
// The first executable command can differ from the next review. Never
// advertise it as the next step when the guide points to another child.
const afterReview=computed(()=>{
 const {action,button,message}=tip.value
 if(action?.kind==='task'){
  const child=props.board.rows.find(r=>r.child_id===action.task.child)
  return [child?.display_name,action.task.title||button].filter(Boolean).join('　')
 }
 if(button||message)return button||message
 if(action?.kind==='dock')return groupTask.value?.title||stage.value.title
 return complete.value?nextStage.value?.title||t('plan_finished'):stage.value.title
})
</script>
<template>
 <Head :title="t('ui_a0efb84a65')" />
 <Layout>
  <template #header><div class="board-title"><div><TaskArt kind="bill" class="hug-guide"/><h1 class="text-xl font-bold">{{t('ui_a0efb84a65')}}</h1><p class="mt-1 text-sm text-slate-600"><span>{{board.month_label}}</span> · {{t('plan_due')}}</p></div><label class="text-sm">{{t('ui_bca70ac01c')}}<input :value="month" type="month" class="ml-2 rounded-md border-slate-300" @change="router.get(route('billing.workflow.index'),{month:$event.target.value},{preserveState:false})" /></label>
    <Link :href="route('billing.experience',{month,resume_stage:keyNow})" data-testid="billing-experience-link" class="billing-secondary">{{t('practice_link')}}</Link>
   </div></template>
  <div class="mx-auto max-w-screen-2xl space-y-2 px-3 py-2 sm:px-4">
   <div v-if="page.props.billingIssue||Object.keys(page.props.errors||{}).length" role="alert"><IssuePanel :issue="page.props.billingIssue||board.input_issue" :guide="board.guide" @fix="fixIssue($event)" /></div>
   <p v-if="!board.available" role="alert" class="rounded border border-amber-300 bg-amber-50 p-4">{{t('ui_f709d65f54')}}</p>
   <p v-if="!board.required" class="text-sm text-amber-900">{{t('ui_d98d341aa0')}}</p>
   <Link v-if="previousMonth" :href="route('billing.workflow.index',{month:previousMonth.month,child_id:previousMonth.focus||undefined})" class="block rounded bg-blue-50 p-3 text-sm text-blue-900 underline">{{t('plan_resume',{month:previousMonth.month})}}</Link>
   <template v-if="keyNow==='submission' || board.office_issues.length || board.office_notices?.some(n=>n.blocks_submission)">
   <h2 v-if="board.office_issues.length || board.office_notices?.some(notice=>notice.blocks_submission)" id="billing-blockers" class="text-base font-bold text-red-900">{{t('notice_blockers')}}</h2>
   <div v-if="board.office_issues.length" role="alert" aria-labelledby="billing-blockers" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900"><IssuePanel v-for="issue in board.office_issues" :key="issue.code+issue.date" :issue="issue.issue" :guide="board.guide" @fix="fixIssue($event)" /></div>
   <details v-if="board.office_notices?.length" id="billing-notices" class="rounded-lg border border-amber-300 bg-amber-50 p-4"><summary class="cursor-pointer font-semibold text-amber-900">{{t('notice_title')}}（{{board.office_notices.length}}）</summary><div class="mt-4 space-y-4"><NoticePanel v-for="notice in board.office_notices" :key="notice.key+notice.event_revision" :notice="notice" :month="board.month" :guide="board.guide" /></div></details>
   </template>
   <FlashMessage v-if="!board.last_action||page.props.flash?.status!=='success'" />
   <p v-if="restoring" role="status" class="p-4">{{t(restoreFailed?'outcome_unknown':'coach_refresh')}}</p>
   <FlowMap v-if="!restoring" :held="board.filter_counts.held" :flow="board.flow" :guide="board.guide" :selected="keyNow" @select="selectStage" />
   <section v-if="!restoring" id="plan" tabindex="-1" data-testid="billing-agenda" class="billing-sheet" :aria-label="t('ui_7dc1044afe')" :data-sheet="keyNow" :style="grid">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
     <span class="sr-only">{{t('ui_7dc1044afe')}}</span>
     <button v-if="dockVisible&&!outcomeUnknown"  type="button" data-testid="skip-to-action" class="sr-only focus:not-sr-only focus:p-2" @click="focusAction">{{t('dock_label')}}</button>
     <button v-if="!complete" type="button" class="sr-only focus:not-sr-only focus:p-2" @click="locate('stage-findings')">{{t('dock_review')}}</button>
     </div>
   <DonePanel :revisit="!!revisit&&revisit.stage!==keyNow&&revisit.stage===board.last_action?.stage" @revisit="showChanges" v-if="!inlineResult&&(!stageFilter||board.last_action?.stage===keyNow)" :result="board.last_action" :guide="board.guide" />
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 pb-1">
     <h2 class="sr-only"  :data-testid="stageFilter?'billing-stage-filter':undefined">{{board.flow.indexOf(stage)+1}}. {{stage.title}}</h2>
     <template v-if="keyNow==='submission'">
      <Link class="ml-auto text-blue-800 text-sm py-2" :href="route('billing.board.preflight',{month:board.month})">{{t('focus_review')}}</Link>
      <a v-if="board.period_id" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-blue-900" :href="route('billing.official-forms',{billingPeriod:board.period_id,inspection:1})">{{t('forms_check')}}</a>
     </template>
    </div>
    <Link v-if="lastVisit&&!board.last_action&&!resumeStage&&!focusedRow&&(lastVisit.month!==board.month||lastVisit.key!==keyNow)" class="inline-block py-2 text-sm text-blue-900 underline" :href="route('billing.workflow.index',{month:lastVisit.month,resume_stage:lastVisit.key})">{{t('coach_resume',{month:lastVisit.month,stage:board.flow.find(s=>s.key===lastVisit.key)?.title})}}</Link>
    <Worklist :visible-partner-tasks="visiblePartnerTasks" :can-review-household="board.reviewHousehold" :work="workNow" :deadline="board.deadline" :guide="board.guide" :disabled="busy||isEditing||!board.available"
     :group-task="groupTask" :show-group="!!(groupTask && visibleTask(groupTask) && !batch)" :tip="tip"
     v-slot="{primary: firstGroup}" @begin="begin" @visit="visitWork" @household="openHousehold">
     <Coach :deadline="board.deadline" :primary="firstGroup" :tip="tip" :disabled="busy||outcomeUnknown||!board.available||isEditing" @follow="follow"/>
     <button v-if="allDone&&board.filter_counts.held&&filter!=='held'&&!tip.button" type="button" class="billing-secondary" :disabled="busy||isEditing" @click="showHeld">{{t('ledger_held_review',{count:board.filter_counts.held})}}</button>
     <p v-else-if="allDone&&!board.filter_counts.held&&!board.flow.some(s=>s.alerts)" class="text-emerald-900">{{t('plan_finished')}}</p>
    </Worklist>
   <HouseholdReview @saving="busy=$event" @saved="savedMembers" ref="household" v-if="keyNow==='cap'" :board="board" :stage="keyNow" :disabled="isEditing||busy" @cap="selectStage('cap');nextTick(()=>locate('households'))" />
    <div class="ledger-tools"><nav :aria-label="t('ui_343fd6093d')" class="flex flex-wrap gap-1"><button v-for="(label,key) in filters" :key="key" type="button" :aria-pressed="filter===key" class="min-h-[2.75rem] rounded-md px-3 py-2 text-sm" :class="filter===key?'border-b-2 border-blue-700 font-semibold text-blue-800':'text-slate-600 hover:bg-slate-50'" :disabled="isEditing" @click="returnedId=null;clearDraft();expanded=null;review=null;filter=key">{{label}} <span :class="key==='all'?'sr-only':'ml-1'">{{counts[key]}}</span></button></nav><label class="ml-auto text-sm"><span class="sr-only">{{t('ui_639969ccf4')}}</span><input :disabled="isEditing" v-model="search" :placeholder="t('ui_639969ccf4')" type="search" class="w-44 rounded-md border-slate-300 text-sm" /></label>
     <button v-if="selectable.length && !focusedRow" data-testid="batch-toggle" type="button" :aria-pressed="batch" :disabled="isEditing" class="billing-secondary" @click="toggleBatch">{{t(batch?'plan_exit':'plan_batch')}}</button>
    </div>
    <div v-if="focusedRow" class="flex flex-wrap items-center gap-3 border-b bg-blue-50 px-4 py-2 text-sm text-blue-900">
     <span>{{t('child_focus',{child:focusedRow.display_name})}}</span>
     <Link :href="route('billing.workflow.index',{month:board.month})" class="underline">{{t('child_focus_clear')}}</Link>
    </div>

    <div class="register">
    <div class="ledger-header">
     <div class="ledger-count text-sm" role="status" data-testid="ledger-count">
      <strong>{{stage.title}}</strong>
      <span>{{t('ledger_total',{count:board.rows.length})}}</span>
      <span v-if="inView!==board.rows.length">{{t('ledger_shown',{count:inView})}}</span>
      <span v-if="keyNow==='cap'&&!stage.total">{{t('ledger_no_cap')}}</span>
      <span v-else>{{t(keyNow==='actual'?'ledger_closing':stage.total===board.rows.length?'ledger_left':'ledger_remaining',{count:Math.max(0,stage.total-stage.done),total:stage.total})}}</span>
     </div>
    <div v-if="inView" class="sheet-header items-center bg-slate-100 px-3 py-1 text-center text-sm font-medium text-slate-700">
     <div class="flex items-center gap-2">
     <label v-if="batch" class="inline-flex min-h-[2.75rem] min-w-[44px] items-center gap-2 px-2">
      <input type="checkbox" :checked="selectable.every(r=>selected.includes(r.child_id))" @change="toggleAll" />
      <span class="lg:sr-only">{{t('ui_baa5af6315')}}</span>
     </label>
      <span class="hidden md:block">{{t('ui_8e70653d6b')}}</span>
     </div>
     <span v-for="label in columns[keyNow]" :key="label" class="hidden md:block">{{label}}</span>
    </div>
    </div>
    <template v-for="row in ledgerRows" :key="row.child_id">
    <div v-if="!inStage(row)" class="sheet-row reference-line px-3" data-testid="month-context"
         :data-ledger-child="row.child_id" :id="'row-'+row.child_id" tabindex="-1">
     <strong>{{row.display_name}}</strong>
     <div class="context-status">
      <BillingSign :kind="scopeLabel(row,keyNow).kind"/>{{scopeLabel(row,keyNow).text}}
      <span v-if="!row.on_hold&&stageName(row)">{{stageName(row)}}</span>
      <span v-if="keyNow==='cap'&&row.household_status==='excluded'">{{t('hh_none')}}</span>
      <span v-if="!row.on_hold&&row.label!==scopeLabel(row,keyNow).text">{{row.label}}</span>
     </div>
    </div>
    <article v-else :data-progression="row.state" :data-assessment="row.assessment_level" class="border-b last:border-0"  :aria-label="row.display_name+t('ui_62b141a76a')">
     <div :class="{'bg-blue-50':returnedId===row.child_id||focusId===row.child_id,'open-row':expanded===row.child_id}" :data-saved="savedRow(row)||undefined" class="sheet-row px-3" :data-ledger-child="row.child_id" :id="'row-'+row.child_id" tabindex="-1">
      <div class="col-span-full flex flex-wrap items-center gap-x-2 text-sm md:col-span-1">
       <input v-if="batch&&canSelect(row)" v-model="selected" type="checkbox" :value="row.child_id" :aria-label="row.display_name+t('ui_10dc270127')" />
       <strong class="break-words">{{row.name}}<span v-if="row.disambiguation" class="block text-xs font-normal text-slate-600">{{row.disambiguation}}</span></strong>
       <span v-if="keyNow==='cap'" class="text-sm" :class="row.household_pending||row.role?.role==='unknown'?'text-amber-900':'text-slate-600'">
        <span v-if="savedHousehold.includes(row.child_id)" class="mr-2 font-semibold text-emerald-800">{{t('ledger_saved')}}</span>
        <span v-if="row.household_status==='excluded'" class="block">{{t('hh_none')}}</span>
        <template v-if="row.household_status==='managed'">{{t('hh_registered')}}</template>
        <template v-else-if="row.household_pending||row.role?.role==='unknown'"><BillingSign kind="unknown"/> {{t(row.household_pending?'hh_unknown':row.household_status==='excluded'?'manager_unknown':'ledger_undecided')}}</template>
        <template v-else-if="row.role?.role!=='none'">{{t('ledger_in_scope')}}</template>
        <template v-else>{{t('ledger_check')}}</template>
       </span>
       <span v-if="previousByChild.get(row.child_id)&&!isHere(row)" class="text-sm text-slate-600" :title="t('ledger_wait',{stage:previousByChild.get(row.child_id)})">
        <BillingSign kind="waiting"/><span class="sr-only">{{t('ledger_wait',{stage:previousByChild.get(row.child_id)})}}</span>
       </span>
       <span v-if="savedRow(row)&&(lastSave.ids.length===1||!lastSave.columns.has(row.child_id))" role="status" class="font-semibold text-emerald-800"><BillingSign kind="checked"/>{{t('ledger_saved')}}<span v-if="inlineResult" class="sr-only">{{row.display_name}}　{{board.last_action.done}}</span></span>
       <span v-if="row.finalized&&keyNow==='actual'" class="text-xs text-slate-600">{{t('ledger_locked')}}</span>
       <div v-if="!row.on_hold&&isHere(row)&&!row.office_wait&&!editing[row.child_id]&&!row.household_pending&&!row.diagnostics.some(d=>d.direct)&&!(keyNow==='actual'&&row.action==='close')"   class="text-xs"><span class="inline-block rounded px-1 font-semibold" :class="['prepared','invoice','unpaid','grant_wait','proxy','submitted'].includes(row.state)?'sr-only':tone(row)">{{row.label}}</span></div>
       <span v-if="returnedId===row.child_id&&!matches(row,filter)" class="block text-xs">{{t('work_returned')}}</span>
       <button v-if="canInspect(row)||expanded===row.child_id" :disabled="busy||(isEditing&&expanded!==row.child_id)" type="button"
         :aria-expanded="expanded===row.child_id" :aria-controls="expanded===row.child_id?'work-'+row.child_id:undefined"
         :aria-label="inspection(row)" class="row-inspect text-left text-sm text-blue-800"
         @click="toggleRow(row)">{{inspection(row,true)}}</button>
      </div>
      <StageCells :active-cell="originCell?.id" :saved-columns="lastSave?.columns.get(row.child_id)" @inspect="editRecord(row,$event)" :stage="keyNow" :board="board" :row="row" :current="current" :disabled="busy||isEditing||!board.available" @begin="begin" />
     </div>
     <!-- A direct field repair measures the input on the first frame. Animate disclosures only. -->
     <Transition name="ledger-slide" :css="!editing[row.child_id]" @before-leave="el=>el.inert=true">
     <div v-if="expanded===row.child_id" :id="'work-'+row.child_id" tabindex="-1" role="region"
       :aria-label="row.display_name+t('ledger_details')" class="billing-editor space-y-3">
       <p v-if="editError" tabindex="-1" id="edit-error" role="alert" class="font-semibold text-red-800">{{editError}}</p>
      <section v-if="row.on_hold&&keyNow==='actual'" :id="'reason-'+row.child_id" tabindex="-1" class="hold-summary text-sm">
       <strong>{{t('ledger_hold_reason')}}</strong>
       <p>{{row.reason||t('ledger_hold_empty')}}</p>
       <button v-if="householdGroup(row)" type="button" class="text-blue-900 underline" :disabled="busy||isEditing" @click="openHousehold(householdGroup(row))">{{t('ledger_household')}}</button>
      </section>
      <div v-if="keyNow==='guardian_payment'&&row.overpayment"  role="alert" class="rounded border border-amber-300 bg-amber-50 p-3 text-sm"><p class="font-semibold">{{t('ui_da66921016')}}{{money(row.overpayment)}}{{t('ui_ee00d7d3c3')}}</p><p>{{t('ui_168f40f68c')}} {{money(row.guardian_total)}} {{t('ui_0212d8dba0')}} {{money(row.guardian_paid)}}{{t('ui_e7087497e2')}}</p><Link :href="route('billing.board.payment-review',row.invoice_id)" class="text-blue-800 underline">{{t('ui_df7d4bacbd')}}</Link></div>
      <section v-if="keyNow==='actual'" :id="'actual-'+row.child_id" tabindex="-1" data-testid="actual-review" class="space-y-2 text-sm">
       <DaySheet :reading="editing[row.child_id]?.date" :record-id="editing[row.child_id]?.id" :row="row" :board="board" @open="openWork(row,$event)" @edit="editRecord(row,$event)" @check="visitCheck(row,$event)" >
       <form v-if="editing[row.child_id]?.missing" class="record-form" @input="unchangedNotice=false" @submit.prevent="saveRecord(row)">
        <p class="font-semibold">{{row.display_name}}　{{editing[row.child_id].date}}　{{t('work_missing_attendance')}}</p>
        <p>{{t('work_register_note')}}</p>
        <label>{{t('work_register')}}
         <select required :id="'missing-'+row.child_id" v-model="editing[row.child_id].status">
          <option value="" disabled>{{t('work_choose')}}</option>
          <option v-for="(label,status) in {attended:'ui_2d2c07e090',absent:'ui_80497d75f0',absent_notice:'ui_1e0f726278',cancel:'ui_2cd0f3be87'}" :key="status" :value="status">{{t(label)}}</option>
         </select>
        </label>
        <div v-if="editing[row.child_id].status==='attended'" class="grid gap-2 sm:grid-cols-2">
         <label>{{t('ui_8229eb8028')}}<TimeInput :aria-label="t('ui_8229eb8028')" v-model="editing[row.child_id].check_in_time" /></label>
         <label>{{t('ui_b9e967f9e1')}}<TimeInput :aria-label="t('ui_b9e967f9e1')" v-model="editing[row.child_id].check_out_time" /></label>
        </div>
        <p class="text-sm">{{t('work_origin')}}</p>
        <button type="submit" :disabled="busy||!editing[row.child_id].status" class="rounded bg-blue-800 px-4 py-3 text-white disabled:opacity-50">{{t('work_register_save')}}</button>
        <button type="button" :disabled="busy" class="min-h-[44px] px-2 underline" @click="returnToRow(row)">{{t('work_cancel')}}</button>
       </form>
       <form v-else-if="editing[row.child_id]" class="record-form" @input="unchangedNotice=false" @submit.prevent="saveRecord(row)"><p class="text-sm font-semibold">{{row.display_name}}　{{String(editing[row.child_id].date).slice(0,10)}}{{t('ui_64a8d95aa3')}}</p>
        <p v-if="editing[row.child_id].issue" class="font-medium text-amber-950">{{editing[row.child_id].issue.detail}}</p>

        <div class="grid gap-3 sm:grid-cols-3"><label v-if="!editing[row.child_id].field" class="text-xs">{{t('ui_26e2b1e769')}}<select v-model="editing[row.child_id].status" class="mt-1 block w-full rounded border-slate-300 text-sm"><option value="attended">{{t('ui_2d2c07e090')}}</option><option value="absent">{{t('ui_80497d75f0')}}</option><option value="absent_notice">{{t('ui_1e0f726278')}}</option><option value="cancel">{{t('ui_2cd0f3be87')}}</option></select></label><label class="text-xs">{{t('ui_8229eb8028')}}<TimeInput :disabled="lockedTime(editing[row.child_id],'check_in_time')" :id="'check_in_time-'+row.child_id" :aria-label="t('ui_8229eb8028')" v-model="editing[row.child_id].check_in_time" /></label><label class="text-xs">{{t('ui_b9e967f9e1')}}<TimeInput :disabled="lockedTime(editing[row.child_id],'check_out_time')" :id="'check_out_time-'+row.child_id" :aria-label="t('ui_b9e967f9e1')" v-model="editing[row.child_id].check_out_time" /></label></div><template v-if="!editing[row.child_id].field"><label v-if="row.service_type!=='jidou'"  class="block text-xs">{{t('ui_20cd6d0fc6')}}<select v-model="editing[row.child_id].school_day" :aria-label="t('ui_ce4d0f2d34')" class="ml-2 rounded border-slate-300 text-sm"><option value="">{{t('ui_6213305916')}}</option><option value="1">{{t('ui_f8bc856ca9')}}</option><option value="0">{{t('ui_1bc1676e5f')}}</option></select></label><label class="block text-xs">{{t('ui_0dbddb63db')}}<select v-model="editing[row.child_id].shortening_reason" class="ml-2 rounded border-slate-300 text-sm"><option value="none">{{t('ui_74adf338ef')}}</option><option value="user">{{t('ui_00e6b5de4c')}}</option><option value="school">{{t('ui_9e2c82ca8d')}}</option><option value="traffic">{{t('ui_9fe163d394')}}</option><option value="facility">{{t('ui_902ad15dd1')}}</option></select></label><div class="flex flex-wrap gap-4 text-sm"><label><input v-model="editing[row.child_id].billing_target" type="checkbox" /> {{t('ui_3b63eac383')}}</label><label><input v-model="editing[row.child_id].pickup_done" type="checkbox" /> {{t('ui_99b30edead')}}</label><label><input v-model="editing[row.child_id].dropoff_done" type="checkbox" /> {{t('ui_05f2be09d8')}}</label></div></template>
        <p class="text-sm">{{t('work_origin')}}</p>
        <span v-if="unchangedNotice&&unchanged(row)" role="status" class="text-sm">{{t('ledger_unchanged')}}</span>
        <button type="submit" :disabled="busy" class="rounded bg-blue-800 px-4 py-3 text-sm font-semibold text-white disabled:opacity-60">{{t('ui_899855573a')}}</button>
        <button type="button" :disabled="busy" class="min-h-[44px] px-2 underline" @click="returnToRow(row)">{{t('work_cancel')}}</button>
       </form>
       </DaySheet>
       <button :id="'execute-'+row.child_id"  v-if="!batch&&!editing[row.child_id] && row.action==='close'"  type="button" :disabled="busy||(row.action==='close'&&!board.close_available)" :aria-describedby="row.action==='close'&&!board.close_available?'close-availability':undefined" class="day-close disabled:cursor-not-allowed disabled:opacity-50" @click="start(row.action,[row.child_id])">{{labels[row.action]}}</button>
      </section>
       <button :id="'execute-'+row.child_id"  v-if="!editing[row.child_id] && keyNow==='calculation'&&row.action==='calculate'"  type="button" :disabled="busy||(row.action==='close'&&!board.close_available)" :aria-describedby="row.action==='close'&&!board.close_available?'close-availability':undefined" class="rounded border bg-white px-3 py-2 text-sm text-blue-800 disabled:cursor-not-allowed disabled:opacity-50" @click="start(row.action,[row.child_id])">{{labels[row.action]}}</button>
      <p v-if="keyNow==='calculation'" v-for="task in row.tasks.filter(t=>t.stale&&t.stale_reason)" :key="task.key" class="text-sm text-amber-900">{{task.stale_reason}}</p>
      <template v-if="keyNow==='cap'">
      <div :id="'role-'+row.child_id" tabindex="-1" v-if="(row.role.role==='unknown'||!row.role.default_saved)&&!activeTarget?.startsWith('cap-')" class="rounded border bg-white p-3"><label class="text-sm">{{t('ui_10c54fb033')}}<select :aria-label="t('ui_10c54fb033')" :value="roles[row.child_id]??defaultRole(row)" @change="roles[row.child_id]=$event.target.value" class="ml-2 max-w-full rounded border-slate-300 text-sm"><option value="" disabled>{{t('ui_0de0988dea')}}</option><option value="self">{{t('ui_363d02c339')}}</option><option v-for="f in board.external_facilities" :key="f.id" :value="String(f.id)">{{f.name}}</option></select></label><button type="button" class="ml-3 text-sm text-blue-800 underline" :disabled="busy" @click="saveRole(row)">{{t('ui_04628789ec')}}</button><p class="mt-1 text-xs text-slate-500">{{t('ui_877ef1ffcb')}}</p><Link :href="route('children.show',{child:row.child_id,tab:'cert'})" class="mt-2 block text-xs text-blue-800 underline">{{t('ui_06751cde06')}}</Link></div>
      <div :id="'cap-'+task.key+'-'+row.child_id" tabindex="-1" v-for="task in capEditors(row)" :key="task.key" class="rounded border bg-white p-3"><p class="mb-2 text-xs text-slate-500">{{task.action.startsWith('list')?t('ui_a2233d4f9a')+row.list_deadline:t('ui_35babca199')+row.result_deadline}}</p><WorkflowTask @dirty="capDirty=$event" @saving="busy=$event;if($event)stageFilter=keyNow" :on-recorded="()=>finishRow(row)" :guide="board.guide" :task="task" :month="board.month" :revision="board.revision" :calculation="row.role.calculation" initial-open /><div class="mt-2 flex flex-wrap gap-4 text-xs"><a v-if="task.action==='list_sent'" :href="route('billing.cap-management.payment-list',{year_month:board.month,child_id:row.child_id})" class="text-blue-800 underline">{{t('ui_4fd0754997')}}</a><a v-if="task.action==='result_sent'" :href="route('billing.cap-management.pdf',task.management_id)" class="text-blue-800 underline">{{t('ui_dcf2f872f6')}}</a></div></div>
      <details v-if="row.tasks.some(t=>t.done)" class="rounded border bg-white p-3 text-sm"><summary class="cursor-pointer text-slate-600">{{t('ui_0ec1ffe0cc')}}{{row.tasks.filter(t=>t.done).length}}{{t('ui_98b4c196e9')}}</summary><ul class="mt-2 space-y-2"><li v-for="task in row.tasks.filter(t=>t.done)" :key="task.key"><span class="font-medium">{{task.action==='result_self'?t('ui_7f97882912'):task.label}}</span><span v-if="task.record?.date" class="ml-2 text-slate-500">{{task.record.date}}</span><p v-if="task.record?.total_amount!=null" class="text-xs text-slate-600">{{t('ui_78bbc30e55')}} {{money(task.record.total_amount)}} {{t('ui_029b97891b')}} {{money(task.record.copayment_amount)}}</p><p v-if="task.record?.reference" class="text-xs text-slate-600">{{task.record.reference}}</p></li></ul></details>
      </template>
      <div :id="'receipt-'+row.child_id" tabindex="-1" v-if="keyNow==='acceptance'&&row.acceptance.needed"  class="flex flex-wrap items-center gap-3 text-sm"><span>{{t('ui_d598892d3e')}}</span><button type="button" class="text-blue-800 underline" @click="start('receipt',[row.child_id])">{{t('ui_9660766d36')}}</button></div>
      <div :id="'payment-'+row.child_id" tabindex="-1" v-if="['guardian_invoice','guardian_payment','proxy'].includes(keyNow)&&row.invoice_id"   class="space-y-3 text-sm"><div class="flex flex-wrap gap-4"><a v-if="keyNow!=='proxy'" :href="route('billing.invoices.pdf',row.invoice_id)" class="text-blue-800 underline">{{t('ui_93da2c9b97')}}</a><button v-if="keyNow==='guardian_invoice'&&!row.acceptance.needed&&row.action==='deliver'" type="button" class="text-blue-800 underline" @click="start('deliver',[row.child_id])">{{t('ui_9b108f812e')}}</button><a v-if="keyNow==='proxy'&&(row.proxy_ready||row.proxy_delivered)&&row.detail_id" :href="route('billing.details.proxy-receipt-pdf',row.detail_id)" class="text-blue-800 underline">{{t('ui_e2e35c50cf')}}</a><button v-if="keyNow==='proxy'&&row.proxy_ready" type="button" class="text-blue-800 underline" @click="start('proxy',[row.child_id])">{{t('ui_dcb04b3b24')}}</button></div><p v-if="keyNow!=='proxy'">{{t('ui_01c07123d7')}} {{money(row.guardian_total)}} {{t('ui_3265bb56f6')}} {{money(row.guardian_paid||0)}}</p><form v-if="keyNow==='guardian_payment'&&row.action==='payment'" class="flex flex-wrap items-end gap-3" @submit.prevent="pay(row)"><label>{{t('ui_6b0a0da1f4')}}<input type="number" min="0" :max="row.guardian_total" :value="payments[row.child_id]?.amount??''" class="mt-1 block w-40 rounded border-slate-300 text-sm" required @input="payments[row.child_id]={...(payments[row.child_id]||{}),amount:$event.target.value}" /></label><label>{{t('ui_60fd86964b')}}<input type="date" :value="payments[row.child_id]?.date||''" class="mt-1 block rounded border-slate-300 text-sm" required @input="payments[row.child_id]={...(payments[row.child_id]||{}),date:$event.target.value}" /></label><button type="submit" :disabled="busy" class="rounded border bg-white px-3 py-2 text-blue-800">{{t('ui_af24deee0d')}}</button></form></div>
      <div :id="'grant-'+row.child_id" tabindex="-1" v-if="keyNow==='grant'&&row.submitted"  class="text-sm"><p>{{t('ui_0e1ffddc94')}} {{money(row.grant_amount)}}<span v-if="row.grant_date">（{{row.grant_date}}）</span></p><button v-if="!row.grant_ready" type="button" class="mt-2 text-blue-800 underline" @click="start('grant',[row.child_id])">{{t('ui_0bde8bd92e')}}</button></div>
      <div v-if="(keyNow==='guardian_payment'||keyNow==='calculation'&&row.issue?.source_comparison)&&row.invoice_id&&(row.overpayment||row.invoice_correction||row.issue?.source_comparison)" class="rounded border border-blue-200 bg-white p-3 text-sm"><p v-if="keyNow==='guardian_payment'&&row.invoice_correction?.closed" class="text-emerald-800">{{t('correction_complete')}}</p><Link :href="route('billing.board.invoice-correction',row.invoice_id)" class="text-blue-800 underline">{{t('correction_title')}}</Link></div>
      <Link v-if="keyNow==='actual'&&!isEditing&&(row.reservation_unchecked||board.reservation_review?.setup_incomplete)&&!workFor(row).some(w=>w.key.startsWith('reservation'))" :href="reservationHref(row.child_id)" class="block text-sm text-blue-800 underline">{{t('reservation_review_child')}}</Link>
      <Link v-if="keyNow==='calculation'&&row.reduction_status&&!row.reduction_unready" :href="route('billing.reductions.index',{overview:1,month:board.month,service_type:row.service_type,child_id:row.child_id})" class="inline-block text-sm text-blue-800 underline">{{t('reduction_status_'+row.reduction_status)}}</Link>
      <div v-if="['calculation','cap','submission'].includes(keyNow)" class="grid gap-3 text-sm sm:grid-cols-3"><p>{{t('ui_9ed818d809')}} <strong class="block">{{money(row.total_amount)}}</strong></p><p>{{t('ui_d27c05c7a2')}} <strong class="block">{{money(row.before_cap)}}</strong></p><p>{{t('ui_0343dc4394')}} <strong class="block">{{money(row.insurance)}}</strong></p></div>
      <div v-if="!isEditing&&(isHere(row)||showException(row))" class="detail-notes text-sm">
       <div class="detail-switches">
        <button v-if="showException(row)" :id="'exception-'+row.child_id" type="button" data-testid="hold-menu"
          :aria-label="t('work_exception')" :aria-controls="'hold-option-'+row.child_id" :aria-expanded="detailPanel==='exception'"
          @click="togglePanel('exception',$event)">{{t('sheet_exception_short')}}</button>
        <template v-if="isHere(row)">
        <button v-if="hasDiagnosis(row)" type="button" :aria-expanded="detailPanel==='diagnosis'" :aria-controls="'diagnosis-'+row.child_id" @click="togglePanel('diagnosis',$event)">{{t('plan_diagnostics')}}</button>
        <button type="button" :aria-expanded="detailPanel==='advice'" :aria-controls="'advice-'+row.child_id" @click="togglePanel('advice',$event)">{{t('plan_advice')}}</button>
        </template>
       </div>
       <section v-if="showException(row)" v-show="detailPanel==='exception'" :id="'hold-option-'+row.child_id">
        <button :disabled="busy" type="button" class="hold-action" @click="start('hold',[row.child_id])">{{t('ui_61d577f14f')}}</button>
       </section>
       <section v-if="isHere(row)&&hasDiagnosis(row)" v-show="detailPanel==='diagnosis'" :id="'diagnosis-'+row.child_id" data-testid="diagnosis">
        <template v-for="(issue,index) in row.diagnostics" :key="index">
         <div v-if="!row.on_hold||issue.code!=='state_held'" :id="'issue-'+row.child_id+'-'+index" tabindex="-1">
          <IssuePanel :issue="issue" :guide="board.guide" :detail="guideDetail" @fix="fixIssue($event,row,issue)" />
         </div>
        </template>
       </section>
       <section v-if="isHere(row)" v-show="detailPanel==='advice'" :id="'advice-'+row.child_id" data-testid="advice">
        <ActionGuide :action="row.action" :guide="board.guide" open embedded />
        <Link v-if="practiceScenario[row.state]" :href="route('billing.experience',{month,resume_stage:keyNow,scenario:practiceScenario[row.state]})" class="inline-block text-sm text-blue-800 underline">{{t('practice_related')}}</Link>
        <p v-if="!row.can_hold&&row.hold_reason&&!row.on_hold" class="text-xs text-slate-600">{{row.hold_reason}}</p>
       </section>
      </div>
      <div v-if="!isEditing&&(['calculation','submission','acceptance'].includes(keyNow)||row.on_hold)" class="flex flex-wrap gap-4 text-sm"><Link v-if="isHere(row)&&['output_error','calculation_error'].includes(row.state)" :href="route('children.show',{child:row.child_id,tab:'cert'})" class="text-blue-800 underline">{{t('ui_be69704365')}}</Link><button :id="'hold-'+row.child_id" v-if="row.on_hold&&keyNow==='actual'" type="button" class="text-blue-800 underline" @click="start('release',[row.child_id])">{{t('ui_9adc6b356a')}}</button><Link v-if="['calculation','submission'].includes(keyNow)&&row.detail_id"  :href="route('billing.details.show',row.detail_id)" class="text-slate-600 underline">{{t('ui_f6d7f8f44c')}}</Link><Link v-if="keyNow==='acceptance'&&row.finalized&&row.detail_id" :href="route('billing.error-claims.create',row.detail_id)" class="text-slate-600 underline">{{t('ui_26df06b3e8')}}</Link></div>
     </div>
     </Transition>
    </article>
    </template>
    </div>
    <section v-if="showReview" id="review-result" tabindex="-1" role="status" class="review-line text-sm">
     <strong>{{review.row.display_name}} · {{t(review.saved?'work_saved':'work_rechecked')}}</strong>
     <span v-if="review.source">{{t('review_location',{source:t('source_'+review.source)})}}</span>
     <component :is="review.cleared.length>1?'details':'span'" v-if="review.cleared.length">
      <summary v-if="review.cleared.length>1">{{t('work_cleared')}} {{t('ledger_cases',{count:review.cleared.length})}}</summary>
      <template v-else>{{t('work_cleared')}} </template>{{review.cleared.join(' / ')}}
     </component>
     <strong v-if="review.pending.length" class="text-amber-900">{{t('work_pending')}} {{review.pending.join(' / ')}}</strong>
     <span v-if="workFor(review.row).length">{{t('work_more')}} {{workFor(review.row).length}}</span>

     <span v-if="keyNow==='actual'&&!board.close_available">{{board.close_from}} {{t('work_date')}}</span>
     <span v-if="keyNow==='submission'&&review.row.reviewed">{{t('plan_history')}}</span>
     <span>{{t('work_next')}}　<span data-testid="review-next">{{afterReview}}</span></span>
    </section>
    <p v-if="!inView && !tip.empty" class="px-4 py-6 text-center text-sm">{{t(!scoped.length?'sheet_no':filter==='attention'?'ui_7998b81c43':'ui_0efb883884')}}</p>
    <div v-for="task in across" :key="task.key" class="border-t bg-amber-50 p-3 text-sm">
     <button type="button" class="text-left text-amber-950 underline" @click="begin(task)">{{task.month!==board.month?t('sheet_other'):''}}　{{task.month}}　{{task.name}}　{{task.title}}</button>
    </div>
   <div v-if="keyNow==='actual'&&!board.close_available&&board.rows.some(row=>row.action==='close')" id="close-availability" data-testid="close-availability" role="status" class="py-1 text-sm text-slate-700"><p>{{board.close_notice}}</p><p v-if="board.practice_close_hint" class="mt-2">{{board.practice_close_hint}}</p></div>
   <div v-if="keyNow==='submission'&&pendingExports.length" id="exports" tabindex="-1" class="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm"><p class="font-semibold">{{t('ui_8feb05313a')}}</p><ul class="mt-2 space-y-2"><li v-for="file in pendingExports" :key="file.id" class="flex flex-wrap items-center gap-3"><a :href="route('billing.board.download',file.id)" class="text-blue-800 underline">{{file.child_ids?.length||t('ui_b8e1cf9f89')}}{{t('ui_14ebd81073')}}</a><button v-if="batch||!dockVisible||groupTask?.key!=='send'||groupTask.export_id!==file.id||!visibleTask(groupTask)" type="button" class="text-blue-800 underline" @click="start('send',file.child_ids||[],{export_id:file.id})">{{t('ui_98c1687b6e')}}</button></li></ul><p class="mt-2 text-xs text-slate-600">{{t('ui_ce7176014b')}}</p></div>
   <details v-if="manual && visibleTask(primary)" data-testid="other-actions" class="rounded-lg border bg-white px-4 py-3 text-sm">
    <summary class="cursor-pointer font-semibold text-slate-700">{{t('plan_direct')}}</summary>
    <button v-if="primary.action" type="button" :disabled="busy||!board.available||primary.disabled" :aria-describedby="primary.action==='close'&&!board.close_available?'close-availability':undefined" class="mt-4 w-full shrink-0 rounded-lg bg-blue-700 px-5 py-3 font-semibold text-white hover:bg-blue-800 disabled:opacity-50 sm:mt-0 sm:w-auto" @click="primary.href?navigatePrimary(primary.href):start(primary.action,primary.ids,primary)">{{primary.label}}</button>
   </details>
    <p v-if="outcomeUnknown" role="alert" class="text-red-900">{{t('outcome_unknown')}}</p>
    <div v-else-if="dockVisible" id="stage-actions" tabindex="-1" class="action-dock" role="region" data-testid="stage-actions" :aria-label="t('dock_label')">
    <div v-if="selectedRows.length" class="flex flex-wrap items-center gap-3 w-full text-sm" :aria-label="t('ui_f372e7248f')"><strong>{{selectedRows.length}}{{t('ui_70310f3b92')}}</strong><span v-if="!batchOptions.length">{{t('plan_batch_none')}}</span><button v-for="action in batchOptions" :key="action" type="button" :disabled="busy||(action==='close'&&!board.close_available)" :aria-describedby="action==='close'&&!board.close_available?'close-availability':undefined" :class="action==='hold'?'border text-slate-700':'bg-blue-800 text-white'" class="rounded px-3 py-2 disabled:cursor-not-allowed disabled:opacity-50" @click="start(action,selected)">{{labels[action]}}</button><button type="button" class="ml-auto text-slate-600 underline" @click="selected=[]">{{t('ui_3f5c403e6f')}}</button></div>
     <template v-else>
      <button v-if="board.worklist?.stages?.[keyNow]?.blocking?.length" type="button" class="text-red-800 underline" @click="locate('stage-findings')">{{w('blocking_total',{count:board.worklist.stages[keyNow].blocking.length})}}</button>
      <span v-if="groupTask?.ids?.length&&visibleTask(groupTask)" class="text-sm">{{t('focus_target',{count:groupTask.ids.length})}}</span>
      <button v-if="groupTask && visibleTask(groupTask) && !batch" :data-testid="groupTask===current?'start-current':undefined" :disabled="busy||isEditing||!board.available" type="button" class="min-h-[44px] rounded-lg px-4 py-2 font-bold disabled:opacity-50" :class="tip.action?.kind!=='dock'?'border border-slate-400 bg-white text-blue-900':'bg-blue-800 text-white'" @click="begin(groupTask)">{{groupTask.button}}</button>
      <button v-else-if="!batch&&keyNow==='actual'&&!board.close_available&&scoped.some(r=>r.action==='close')" type="button" disabled aria-describedby="close-availability" class="min-h-[44px] rounded-lg border border-slate-300 bg-slate-100 px-4 py-2 text-sm font-bold text-slate-600">{{labels.close}}</button>
      <template v-else-if="groupTask&&!focusedRow">
       <span>{{t('dock_filtered')}}</span>
       <button type="button" class="min-h-[44px] text-blue-900 underline" :disabled="isEditing||busy" @click="filter='all';search=''">{{t('dock_reset')}}</button>
      </template>
     </template>
    </div>
   </section>
   <details data-testid="supplements" class="references border-t bg-slate-50 px-3 text-sm text-slate-700">
    <summary class="cursor-pointer py-3 font-medium">{{t('sheet_help')}}</summary>
    <Link :href="route('manual',{month,stage:keyNow})" class="inline-flex min-h-[44px] items-center mr-4 text-emerald-800 underline">{{t('manual_link')}}</Link>
    <button v-if="stageFilter" type="button" class="text-blue-900 underline" @click="selectStage(null)">{{t('flow_clear')}}</button>
    <div class="flex flex-wrap items-center gap-3"><div role="group" :aria-label="t('detail_mode')" class="flex items-center gap-1 text-sm" data-testid="billing-detail-mode"><span class="text-slate-600">{{t('detail_mode')}}</span><button v-for="[value,key] in [[true,'detail_full'],[false,'detail_brief']]" :key="key" type="button" :aria-pressed="guideDetail===value" :title="t('detail_hint')" class="min-h-[2.75rem] rounded-md border px-2 py-1" :class="guideDetail===value?'border-blue-600 bg-blue-50 font-semibold text-blue-800':'border-slate-300 text-slate-600'" @click="setDetail(value)">{{t(key)}}</button></div></div>
    <ul class="legend" :aria-label="t('sheet_legend')">
     <li v-for="(label,kind) in signs" :key="kind"><BillingSign :kind="kind"/>{{label}}</li>
    </ul>
    <p class="pt-2">{{tip.purpose}}</p>
    <p class="py-2"><strong>{{t('stage_goal')}}</strong>　{{tip.goal}}</p>
    <BillingCheckGuide :stage="keyNow" />
    <FlowMap help-only :flow="board.flow" :guide="board.guide" :selected="keyNow" :detail="guideDetail" />
   <details data-testid="reference-checks" class="rounded-lg border bg-white p-4 text-sm">
    <summary class="cursor-pointer font-semibold text-slate-800">{{t('plan_checks')}}</summary>
    <p class="mt-2 text-slate-600">{{t('plan_checks_hint')}}</p>
   <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
    <h3 class="col-span-full mt-3 text-sm font-semibold">{{t('plan_sources')}}</h3>
   <div class="rounded-lg border bg-white p-4 text-sm" data-testid="reservation-board">
    <Link :href="reservationHref(focusChildId)" class="font-medium text-blue-800 underline">{{t('reservation_review_link')}}</Link>
    <p v-if="board.reservation_review.alerts" class="mt-1 text-amber-900">{{t('reservation_review_alerts',{count:board.reservation_review.alerts})}}</p>
    <p v-if="board.reservation_review.unchecked" class="mt-1 text-slate-700">{{t('reservation_review_unchecked',{count:board.reservation_review.unchecked})}}</p>
    <p v-if="board.reservation_review.checked_at" class="mt-1 text-slate-600">{{t('reservation_review_checked_at',{time:board.reservation_review.checked_at})}}</p>
   </div>
   <div v-if="guardianUnconfirmed||guardianDisputes" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
    <Link :href="guardianHref(focusChildId)" class="font-medium underline">{{t('guardian_confirmation_link')}}</Link>
    <p v-if="guardianUnconfirmed" class="mt-1">{{t('guardian_unconfirmed_count',{count:guardianUnconfirmed})}}</p>
    <p v-if="guardianDisputes" class="mt-1">{{t('guardian_dispute_count',{count:guardianDisputes})}}</p>
   </div>
   <div v-if="transportAlerts" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
    <Link :href="transportHref(focusChildId)" class="font-medium underline">{{t('transport_alerts_link')}}</Link>
    <p class="mt-1">{{t('transport_alerts_count',{count:transportAlerts})}}</p>
   </div>
    <h3 class="col-span-full mt-3 text-sm font-semibold">{{t('plan_amounts')}}</h3>
   <div class="rounded-lg border bg-white p-4 text-sm">
    <Link :href="route('billing.professional-support.index',{month:board.month,child_id:focusChildId})" class="font-medium text-blue-800 underline">{{t('professional_support_link')}}</Link>
    <p v-if="professionalAlerts" class="mt-1 text-amber-900">{{t('professional_support_alerts',{count:professionalAlerts})}}</p>
   </div>
   <div class="rounded-lg border bg-white p-4 text-sm" data-testid="extension-support-board">
    <Link :href="extensionHref(focusChildId)" class="font-medium text-blue-800 underline">{{t('extension_support_link')}}</Link>
    <p v-if="extensionAlerts" class="mt-1 text-amber-900">{{t('extension_support_alerts',{count:extensionAlerts})}}</p>
   </div>
   <div class="rounded-lg border bg-white p-4 text-sm">
    <Link :href="route('billing.reductions.index',{overview:1,month:board.month})" class="font-medium text-blue-800 underline">{{t('reduction_review_link')}}</Link>
   </div>
    <h3 class="col-span-full mt-3 text-sm font-semibold">{{t('plan_others')}}</h3>
   <div class="rounded-lg border bg-white p-4 text-sm" data-testid="interoffice-board">
    <Link :href="interofficeHref(focusChildId)" class="font-medium text-blue-800 underline">{{t('interoffice_review_link')}}</Link>
    <p v-if="board.interoffice_alerts" class="mt-1 text-amber-900">{{t('interoffice_review_alerts',{count:board.interoffice_alerts})}}</p>
   </div>
    <h3 class="col-span-full mt-3 text-sm font-semibold">{{t('plan_proof')}}</h3>
   <Link :href="route('billing.board.preflight',{month:board.month,child_id:focusChildId||undefined})" class="block rounded-lg border border-blue-200 bg-white p-4 font-medium text-blue-800 underline">{{ board.guide.ui.preflight.title }}</Link>
   </div>
   </details>
   <details class="rounded-lg border bg-white p-4 text-sm" data-testid="billing-glossary"><summary class="cursor-pointer text-slate-700">{{t('glossary_title')}}</summary><p class="mt-2 text-xs text-slate-600">{{t('glossary_hint')}}</p><dl class="mt-3 grid gap-3 sm:grid-cols-2"><div v-for="(text,term) in board.guide.glossary" :key="term"><dt class="font-medium">{{term}}</dt><dd class="mt-0.5 text-slate-600">{{text}}</dd></div></dl></details>
   <details class="rounded-lg border bg-white p-4 text-sm" data-testid="billing-reference"><summary class="cursor-pointer text-slate-700">{{t('document_guide')}}</summary><div class="mt-4 space-y-4"><details v-for="(stage,key) in board.guide.stages" :key="key" class="rounded border p-3"><summary class="cursor-pointer font-medium">{{stage.title}}</summary><p class="mt-2">{{stage.summary}}</p><dl class="mt-3 space-y-2"><div v-for="[field,label] in [['why','stage_why'],['outside','stage_outside'],['deadline_basis','stage_deadline'],['common_mistakes','stage_mistakes']]" :key="field"><dt class="font-medium">{{t(label)}}</dt><dd>{{stage[field]}}</dd></div></dl></details><details v-for="(document,key) in board.guide.documents" :key="key" class="rounded border p-3"><summary class="cursor-pointer font-medium">{{document.title}}</summary><dl class="mt-3 space-y-2"><div v-for="[field,label] in [['purpose','doc_purpose'],['maker','doc_from'],['recipient','doc_to'],['inspect','doc_inspect']]" :key="field"><dt class="font-medium">{{t(label)}}</dt><dd>{{document[field]}}</dd></div></dl></details></div></details>
   <details class="rounded-lg border bg-white p-4 text-sm"><summary class="cursor-pointer text-slate-700">{{t('ui_87ccfb5c1f')}}</summary><div class="mt-3 flex flex-wrap gap-4"><Link :href="route('billing.guardian-print.index',{month:board.month})" class="text-blue-800 underline">{{t('ui_ac43cbf252')}}</Link><Link :href="route('billing.daily-records.index',{month:board.month})" class="text-blue-800 underline">{{t('ui_d63e2d719a')}}</Link><Link :href="route('billing.cap-management.index',{month:board.month})" class="text-blue-800 underline">{{t('ui_3d08ea143e')}}</Link><Link v-if="board.period_id" :href="route('billing.show',board.period_id)" class="text-blue-800 underline">{{t('ui_927606ae64')}}</Link><Link :href="route('billing.settings.rules')" class="text-blue-800 underline">{{t('ui_f2cfb97ceb')}}</Link></div><ul class="mt-3 space-y-2"><li v-for="file in board.exports.filter(f=>f.is_submitted)" :key="file.id"><a :href="route('billing.board.download',file.id)" class="text-blue-800 underline">{{t('ui_6e58b2c8f5')}}{{file.child_ids?.length||t('ui_b8e1cf9f89')}}{{t('ui_e543c923f9')}}</a></li></ul></details>
   <BillingCalendar v-if="board.calendar" :calendar="board.calendar" :guide="board.guide" :detail="guideDetail" />
   </details>
  </div>
   <dialog ref="dialog" aria-labelledby="billing-action-title" class="m-auto w-[calc(100%-2rem)] max-w-xl rounded-lg p-0 shadow-xl backdrop:bg-slate-900/40" @cancel.prevent="cancelAction"><form class="space-y-2 px-4 pt-3" @submit.prevent="submit">
   <h2 id="billing-action-title" tabindex="-1" class="text-lg font-bold">{{labels[operation]}}</h2>
   <p class="text-sm text-slate-600">{{board.month}}　{{t('focus_target',{count:targets.length})}}</p>
   <div v-if="targets.length>10" class="text-sm">
    <label>{{t('focus_filter')}}<input type="search" class="block rounded border-slate-300 w-full" v-model="targetQuery"></label>
    <div v-if="targetQuery.trim()" role="status">
     <span>{{targetList.length?t('focus_filtered',{count:targetList.length}):t('focus_no_match')}}</span>
     <button type="button" class="px-2 py-2 text-blue-900 underline" @click="targetQuery=''">{{t('focus_reset')}}</button>
    </div>
   </div>
   <div v-if="operation!=='close'&&!delivery" class="text-sm font-semibold max-h-32 overflow-auto" :tabindex="targets.length>4?0:undefined"><div v-for="r in targetList" :key="r.child_id">{{r.display_name}}</div></div>
   <p v-if="operation==='release'" class="text-sm">{{targets.map(r=>r.reason).join(' ／ ')}}</p>
   <p v-if="operation==='hold'"  class="border-l-4 border-amber-700 bg-amber-50 p-2 text-sm">{{t('work_hold_impact')}}</p>
   <details v-if="excluded.length" :open="showExcluded" @toggle="showExcluded=$event.currentTarget.open" class="text-sm"><summary class="cursor-pointer py-2">{{t(operation==='close'?'coach_except':'other_targets',{count:excluded.length})}}</summary>
    <ul v-if="showExcluded" class="max-h-32 overflow-auto" tabindex="0"><li v-for="r in excluded" :key="r.child_id">{{r.display_name}}　{{r.action===operation?t('coach_unselected'):r.label||r.reason}}</li></ul>
   </details>
   <div v-if="conflictsInTargets.length&&['close','calculate','prepare'].includes(operation)" role="alert" class="border-l-4 border-red-700 pl-2 text-red-900">
    <p>{{t('coach_conflict')}}</p><ul class="max-h-32 overflow-auto" tabindex="0"><li v-for="item in conflictsInTargets" :key="item">{{item}}</li></ul>
   </div>
   <p v-if="missingEvidence&&['close','calculate','prepare','send'].includes(operation)" class="border-l-4 border-amber-700 pl-2 text-sm text-amber-950">{{t('guardian_evidence',{count:missingEvidence})}}</p>
   <p v-if="localError"  role="alert" class="rounded border border-red-300 p-3 text-red-900">{{page.props.billingIssue?.what||localError}}</p>
   <div v-if="operation==='prepare'&&pendingOutside.length" class="text-sm text-amber-950">
    <strong>{{w('remaining_outside',{count:pendingOutside.length})}}</strong>
    <p class="max-h-24 overflow-auto" tabindex="0">{{pendingOutside.map(r=>r.display_name).join(' / ')}}</p>
   </div>
   <section v-if="operation==='prepare'&&(prepareChecks.length||targetUnverified)" data-testid="prepare-check" class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">
    <h3 class="font-semibold">{{w('check')}}</h3>
    <p v-if="targets.some(r=>r.reviewed)">{{w('purpose_ack')}}</p>
    <p v-if="targetUnverified" data-testid="ack-scope">{{t('scope_parts',batchReview.parts)}}</p>
    <p v-if="targets.length>1&&(batchReview.parts.office||batchReview.parts.system)" class="text-sm">{{t('ledger_shared')}}</p>
    <ul v-if="prepareChecks.length" class="mt-1 list-disc space-y-0.5 pl-5"><li v-for="item in prepareChecks" :key="item.key">{{item.text}}</li></ul>
    <Link :href="route('billing.board.preflight',{month:board.month,child_id:targets.length===1?targets[0].child_id:undefined})" class="mt-1 inline-block text-blue-900 underline">{{w('check_open')}}</Link>
    <label v-if="targetUnverified" class="mt-2 flex min-h-[44px] items-center gap-2 font-medium"><input v-model="acknowledged" type="checkbox" required /> {{w('ack',{count:targetUnverified})}}</label>
   </section>
   <div v-if="delivery" data-testid="delivery-papers">
    <div class="max-h-60 overflow-auto divide-y border-y text-sm">
     <div v-for="child in targetList" :key="child.child_id" class="flex min-h-[44px] items-center justify-between gap-3">
      <a v-if="operation==='deliver' && child.invoice_id" class="text-blue-900 underline py-3" :href="route('billing.invoices.pdf',child.invoice_id)" target="_blank" rel="noopener">{{child.display_name}}　{{t('ui_93da2c9b97')}}</a>
      <a v-else-if="operation==='proxy' && child.proxy_ready && child.detail_id" class="text-blue-900 underline py-3" :href="route('billing.details.proxy-receipt-pdf',child.detail_id)" target="_blank" rel="noopener">{{child.display_name}}　{{t('ui_e2e35c50cf')}}</a>
      <span v-else>{{child.display_name}}</span>
      <strong class="shrink-0 tabular-nums">{{money(operation==='deliver'?child.guardian_total:child.insurance)}}</strong>
     </div>
    </div>
    <p class="mt-2 text-sm">{{t('ledger_delivery')}}</p>
   </div>
   <p v-if="operation==='prepare'" class="text-sm font-semibold text-amber-900">{{t('ledger_irreversible')}}</p>
   <div v-if="operation==='prepare'" class="rounded-md bg-slate-100 p-3 text-sm text-slate-800" data-testid="cap-csv-guide">
    <p>{{t('cap_csv_creation_type')}}</p>
    <p class="mt-1">{{t('cap_csv_resubmission_check')}}</p>
   </div>
<div v-if="operation==='close'" class="space-y-2 rounded-lg border p-3 text-sm">
    <p>{{t('focus_close_summary')}}</p>
    <div class="max-h-48 overflow-auto divide-y" tabindex="0">
    <details v-for="target in targetList" :key="target.child_id"><summary class="cursor-pointer py-2 font-medium">{{target.display_name}}</summary>
     <p v-for="day in target.actual.snapshot[0]" :key="day.id">{{day.date}}　{{{attended:t('ui_2d2c07e090'),absent:t('ui_80497d75f0'),absent_notice:t('ui_1e0f726278'),cancel:t('ui_2cd0f3be87')}[day.status]}}　{{day.check_in_time}} – {{day.check_out_time}}</p>
    </details>
   </div></div>
   <p v-if="operation==='calculate'" class="text-sm">{{t('ui_b9c6b801f7')}}</p>
   <p v-if="operation==='send'" class="text-sm">{{t('ui_e98d2e88bb')}}</p>
   <label v-if="['send','receipt','grant','deliver','proxy'].includes(operation)" class="block text-sm">
    {{t(delivery?'ledger_delivered_on':'ledger_date_'+operation)}}
    <input v-model="data.date" type="date" required class="mt-1 block w-full rounded border-slate-300" />
   </label>
   <label v-if="operation==='send'" class="block text-sm">{{t('ui_f9644a4437')}}<select v-model="data.export_id" class="mt-1 block w-full rounded border-slate-300" required><option value="" disabled>{{t('ui_0de0988dea')}}</option><option v-for="file in matchingExports" :key="file.id" :value="file.id">{{file.child_ids?.length}}{{t('ui_a91dc3998d')}}{{file.file_name}}</option></select></label><label v-if="operation==='receipt'" class="block text-sm">{{t('ui_222d77f2dd')}}<select v-model="data.receipt_status" required class="mt-1 block w-full rounded border-slate-300"><option disabled value="">{{t('work_choose')}}</option><option value="accepted">{{t('ui_9766adaa62')}}</option><option value="rejected">{{t('ui_f3b0ce0afe')}}</option></select></label><label v-if="operation==='grant'" class="block text-sm">{{t('ui_9957120c6d')}}<input v-model.number="data.amount" type="number" min="0" required class="mt-1 block w-full rounded border-slate-300" /></label><p v-if="omitted.some(r=>r.can_hold)" class="border-l-4 border-amber-700 pl-2 text-sm text-amber-950">{{t('work_also_hold')}} {{omitted.filter(r=>r.can_hold).map(r=>r.display_name).join('、')}}</p>
   <p v-if="omitted.some(r=>!r.can_hold)" class="text-sm text-amber-900">{{t('batch_exclusion_children')}}{{omitted.filter(r=>!r.can_hold).map(r=>r.display_name).join('、')}}</p><p v-if="omitted.some(row=>!row.can_hold)" class="text-sm text-amber-900">{{t(omittedBlocked?'batch_correction_needed':'batch_paid_exclusion')}}</p><div v-if="omittedBlocked" class="space-y-2"><Link v-for="row in omitted.filter(r=>!r.can_hold&&r.invoice_id)" :key="row.child_id" :href="route('billing.board.invoice-correction',row.invoice_id)" class="block text-sm text-blue-800 underline">{{row.display_name}}：{{t('correction_title')}}</Link></div><label v-if="operation==='hold'||grantDifference||omitted.length" class="block text-sm">{{operation==='hold'?t('ui_cc970be8ca'):omitted.length?t('batch_exclusion_reason'):t('ui_c367602e7b')}}<textarea v-model="data.reason" required maxlength="1000" rows="3" class="mt-1 block w-full rounded border-slate-300" /></label><label v-if="['deliver','proxy'].includes(operation)" class="block text-sm">{{t('ui_efe684d797')}}<input v-model="data.reference" maxlength="300" class="mt-1 block w-full rounded border-slate-300" /></label>
   <ActionGuide :key="operation" :action="operation" :guide="board.guide" />
   <div class="sticky bottom-0 flex justify-end gap-3 border-t bg-white py-3"><button type="button" :disabled="busy" class="rounded border px-4 py-2" @click="cancelAction">{{t('ui_8fc7f89916')}}</button><button type="submit" :disabled="outcomeUnknown||busy||omittedBlocked||!!targetQuery.trim()"  class="rounded bg-blue-700 px-4 py-2 font-semibold text-white disabled:opacity-50">{{busy?t('ui_ff6758c17d'):operation==='prepare'?t('ui_c8fc413e1f'):labels[operation]}}</button></div></form></dialog>
 </Layout>
</template>

<style scoped>
.record-form {display:flex;align-items:center;flex-wrap:wrap;gap:.5rem 1rem}
dialog {scroll-padding-block:1rem 6rem;overflow-wrap:anywhere}
#billing-action-title:focus {outline:none}
dialog form>.sticky button {min-height:44px;text-wrap:balance}
@media(max-width:420px){dialog form>.sticky button {padding-inline:.625rem}}
dialog form>.sticky button:first-child {flex-shrink:0}
dialog :deep(summary) {min-height:44px;line-height:1.5;padding-block:.7rem}
dialog :is(input,textarea,select) {scroll-margin-block-end:6rem}
@media(max-height:380px){dialog form>.sticky {position:static}}
.record-form>*,.record-form :is(label,input,select) {min-width:0;max-width:100%}
@media (max-width:420px) {
 .record-form :is(input[type=time],select) {display:block;margin-inline:0;width:100%}
 .record-form label:has(input[type=time]) {flex:1 1 8rem}
}
.record-form>p:first-child {flex-basis:100%}
 .ledger-tools {
 display:flex; flex-wrap:wrap; align-items:center;
 gap:var(--bill-related); padding-block:var(--bill-related) var(--bill-section);
}
.ledger-tools nav {display:flex;align-items:center;flex-wrap:wrap}
.ledger-tools :is(button,input[type=search]) {min-height:var(--bill-control)}
.ledger-tools input[type=search] {max-width:100%;height:var(--bill-control)}
.ledger-tools label {min-width:0}
.billing-sheet {overflow-anchor:none}
.sheet-row[data-saved] {box-shadow:inset 3px 0 var(--bill-ok);background:#f1faf6}
#plan:focus-visible {outline:none;box-shadow:inset 0 2px var(--bill-action)}
#plan .sheet-row:focus-visible {outline:2px solid var(--bill-action);outline-offset:-2px}

.legend {margin-inline-start:auto;display:flex;flex-wrap:wrap;gap:.25rem .875rem;font-size:.875rem;color:var(--bill-muted)}
.legend li {display:flex;align-items:center;gap:.2rem}
.sheet-row {min-height:44px;line-height:1.5;font-variant-numeric:tabular-nums}
.sheet-header {background:var(--bill-soft);color:var(--bill-ink)}
.sheet-row:hover:not(.bg-blue-50),.sheet-row:focus-within {background:var(--bill-soft)}
.sheet-row>div:first-child {padding-block:.375rem}
@media (max-width:767px){
 .legend {margin-inline-start:0}
 .ledger-tools {gap:.25rem;padding-block:.25rem 1rem}
 .ledger-tools label {flex:1 1 7rem}
 .ledger-tools input[type=search] {width:100%}
 .ledger-tools .billing-secondary {padding-inline:.625rem}
 .sheet-row {padding-block:.5rem;gap:.375rem}
 .sheet-row>div:first-child {border-bottom:1px solid var(--bill-line)}
}

.action-dock {
 position:sticky; bottom:0; z-index:12; background:white; border-top:1px solid var(--bill-line);
 display:flex; align-items:center; justify-content:flex-end; flex-wrap:wrap; gap:.5rem 1rem;
 padding:.5rem .75rem calc(.5rem + env(safe-area-inset-bottom));
 box-shadow:0 -4px 12px rgb(15 23 42 / .06); max-height:38dvh; overflow:auto;
}
.action-dock button {min-height:44px;overflow-wrap:anywhere}
:global(html:has(.action-dock)) {scroll-padding-bottom:min(40dvh,12rem)}
.billing-sheet :focus-visible {scroll-margin-block:1rem;outline:2px solid var(--bill-action);outline-offset:2px}
@media print {.action-dock {display:none}}

.board-title {display:grid;align-items:center;grid-template-columns:1fr auto auto;gap:.75rem}
@media(max-width:639px){
 .board-title {grid-template-columns:1fr auto;gap:.5rem}
 .board-title > a {grid-column:2;grid-row:1}
 .board-title > label {grid-column:1/-1}
}

.references :deep(details),.references :deep(.rounded-lg){padding:.25rem .5rem;border:none;background:transparent;font-size:.875rem;box-shadow:none}
.references :deep(summary){font-weight:500;padding:.5rem 0}
.references :deep(.grid){gap:.25rem}
.references :deep(h3){font-size:.875rem;margin-top:.5rem}

.sheet-row { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); align-items:center; }
.sheet-header { display:none; }
.sheet-header:has(input) { display:grid; }
@media (min-width:768px) {
 .sheet-row,.sheet-header { display:grid; grid-template-columns:minmax(0,1.45fr) repeat(var(--count),minmax(0,1fr)); }
}
@media (min-width:768px) {
 /* Four independent day targets, without squeezing the name or clock fields. */
 [data-sheet="actual"] :is(.sheet-row,.sheet-header) {
  grid-template-columns:minmax(11rem,1.85fr) minmax(0,1.15fr) repeat(2,minmax(0,.65fr)) minmax(0,1fr) minmax(104px,1.55fr) minmax(0,1fr);
 }
}
.row-inspect {display:inline-flex;align-items:center;min-height:36px;gap:.45rem}
[data-sheet="actual"] .row-inspect {flex-basis:100%}
.row-inspect::after,.detail-switches button::after {content:"";flex:none;width:.43rem;height:.43rem;border:solid currentColor;border-width:1.5px 1.5px 0 0;transform:rotate(45deg)}
.row-inspect[aria-expanded=true]::after,.detail-switches button[aria-expanded=true]::after {transform:rotate(135deg);margin-bottom:.2rem}
.ledger-header {background:white;z-index:10;border-bottom:1px solid var(--bill-line)}
.ledger-count {display:flex;flex-wrap:wrap;gap:.25rem 1rem;align-items:center;padding:.375rem .75rem;font-variant-numeric:tabular-nums}
.ledger-count {padding-block:.25rem;color:var(--bill-ink);background:var(--bill-soft)}
.ledger-count strong {margin-right:auto}
.review-line,.context-status {display:flex;align-items:center;flex-wrap:wrap;gap:.25rem .75rem;overflow-wrap:anywhere}
.review-line {padding:.5rem .75rem;border-inline-start:3px solid var(--bill-action);background:var(--bill-soft)}
.context-status {grid-column:2/-1;gap:.375rem}
.context-status span {margin-inline-start:.75rem}
.reference-line {overflow-wrap:anywhere;border-bottom:1px solid var(--bill-line);font-size:.875rem;color:var(--bill-muted)}
.reference-line strong {font-weight:500;min-width:20%}
/* The selected row and its inset share a single background and a continuous edge. */
.billing-sheet article:has(>.billing-editor) {
 background:#f0f7f3;
 box-shadow:inset 3px 0 var(--bill-action);
 padding-bottom:1rem;
}
.billing-sheet .sheet-row.open-row {background:transparent}
.billing-sheet .billing-editor {
 margin-inline:clamp(1.25rem,3vw,2.75rem) clamp(.75rem,1.6vw,1.5rem);
 padding:1rem clamp(.875rem,1.8vw,1.5rem);
 background:#fff;
 border:1px solid #d7e6de;
 border-radius:1rem;
 box-shadow:0 3px 10px -5px rgb(21 69 52 / .17);
}
#plan .billing-editor:focus {outline:none}
.day-close {
 display:flex;align-items:center;justify-content:center;min-height:44px;
 padding:.5rem 1.25rem;background:var(--bill-action);color:white;
 font-weight:600;
}
.billing-editor .day-close {margin-top:1rem}
.day-close:enabled:hover {background:#09543d}
.hold-summary button,.detail-switches button {min-height:44px;text-underline-offset:3px}
.hold-summary {display:flex;flex-wrap:wrap;align-items:center;gap:.25rem 1rem;background:#fff8e9;color:#743f0c;padding:.25rem .875rem;border-radius:.5rem;overflow-wrap:anywhere}
.hold-summary p {flex:1 1 12rem;white-space:pre-line}
.billing-sheet:has(.detail-notes) {overflow-anchor:none}
.detail-notes {border-top:1px solid #e4ece7}
.detail-notes:last-child {margin-bottom:-.65rem}
.detail-switches {display:flex;flex-wrap:wrap;gap:0 1.5rem}
.detail-switches button {display:inline-flex;align-items:center;gap:.55rem;color:#486359;font-size:.8125rem;font-weight:500}
.detail-switches button[aria-expanded=true] {color:var(--bill-action);font-weight:600}
.detail-notes>section {padding-block:.25rem .875rem}
.hold-action {min-height:44px;color:#864413;text-decoration:underline;text-underline-offset:.25rem}
@media(max-width:767px){
 .billing-sheet .billing-editor {margin-inline:.875rem .375rem;padding:.75rem;border-radius:.875rem}
 .detail-switches {gap:0 1rem}
 .sheet-row.open-row {padding-left:.5rem}
}
.billing-editor :is(nav,section,div)[tabindex="-1"]:focus,#plan:focus {outline:none;box-shadow:none}
.billing-editor [id^=reason-]:focus {box-shadow:inset 3px 0 #ac6106}
@media(max-width:639px){
 [data-sheet="actual"] article>.sheet-row {grid-template-columns:repeat(3,minmax(0,1fr))}
 .board-title :deep(.hug-guide){display:none}
 .board-title {gap:.125rem .5rem}
 .ledger-tools nav {gap:0}
 .ledger-count strong {display:none}
 .ledger-count {justify-content:space-between;padding-inline:.25rem}
 .board-title > div {display:contents}
 .board-title > div p {grid-column:1/-1;grid-row:3;max-width:100%}
 .board-title > label {grid-row:2}
 .board-title > a {min-height:44px}
 .board-title > div p span {white-space:normal}
 .billing-sheet .sheet-row .row-inspect {flex-basis:auto;margin-left:auto;padding-inline:.5rem;min-height:44px}
 .billing-sheet .sheet-row>div:first-child {padding-block:0}
 .ledger-tools nav {flex-basis:100%}
 .ledger-tools label {flex:1 1 7rem}
 .ledger-tools .billing-secondary {padding-inline:.5rem}
 .board-title > div p {font-size:.8125rem;margin:0}
 .board-title > label {display:flex;align-items:center;justify-content:space-between}
 .ledger-tools nav button {padding-inline:.4rem}
 .detail-switches {gap:0 .75rem}
 .detail-switches button {font-size:.8125rem}
}
.register :deep(:is([tabindex],input,select,button,a)) {scroll-margin-block:calc(var(--sheet-top) + 6rem) 6rem}
/* At high zoom keep the totals visible. Leave the full action area after
   the table so its wrapped buttons cannot cover a cell or keyboard focus. */
@media screen and (max-height:480px) {
 .action-dock {position:static;max-height:none;overflow:visible;box-shadow:none}
 :global(html:has(.action-dock)) {scroll-padding-bottom:0}
}
@media screen and (min-height:220px) {
 .ledger-header {position:sticky;top:var(--sheet-top)}
}
@media(max-width:767px){.ledger-count{gap:.25rem .75rem}}
@media (min-width:375px) and (max-width:639px) {
 .board-title {grid-template-columns:minmax(0,1fr) auto}
 .board-title > label {grid-column:2;grid-row:1;margin-left:auto}
 .board-title > a {grid-column:1;grid-row:2;justify-self:start;padding-inline:.5rem}
 .board-title > div p {grid-column:2;grid-row:2;line-height:1.4;max-width:14rem}
 .board-title input[type=month] {width:9.5rem}
}
</style>
