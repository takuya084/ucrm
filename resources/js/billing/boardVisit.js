import {nextTick, onMounted, onUnmounted, ref} from 'vue'
import {router, usePage} from '@inertiajs/vue3'

// In-memory, per tab. Do not put a search term, a child's name, a draft or
// executable action in a URL, local storage or the server session.
let origin = null
let laterMonth = null
const board = 'Billing/Board/Index'
const scope = page => [page.props.auth.user?.id, page.props.auth.facility?.id].join('/')
const isBoard = url => url.pathname === new URL(route('billing.workflow.index')).pathname
const related = name => /^(Billing\/|Children\/|UsageRecords\/|RecipientCertificates\/|Facility\/|Facilities\/|Shifts\/|SupportRecords\/)/.test(name)

export function returnContext(page) {
  if (!origin || origin.scope !== scope(page) || Date.now() - origin.time > 1800000) origin = null
  if (origin && page.component !== board && !related(page.component)) origin = null
  return page.component !== board ? origin : null
}

export function locate(id, scroll = true) {
  const element = document.getElementById(id)
  if (!element) return false
  for(let parent=element.parentElement;parent;parent=parent.parentElement)if(parent.tagName==='DETAILS')parent.open=true
  if (scroll) element.scrollIntoView({block:'nearest'})
  element.focus({preventScroll:true})
  return true
}

export function useReturnBar() {
  const page = usePage()
  const context = ref(null)
  function refresh() {
    context.value = returnContext(page)
    if (!context.value) return
    const target = location.hash.slice(1) || context.value.target
    if (target) nextTick(()=>requestAnimationFrame(()=>{
      locate(target)
    }))
  }
  const before = router.on('before',({detail:{visit}})=>{
    if (context.value && origin && visit.method==='get' && visit.url.origin===location.origin) {
      origin.target=visit.url.hash.slice(1)
    }
  })
  onUnmounted(before)
  onMounted(refresh)
  const remove = router.on('navigate', () => nextTick(refresh))
  onUnmounted(remove)
  return context
}

function snapshot(row,stage) {
  const keys=new Set([row.lead,...row.steps,...(row.reference_tasks||[])].filter(t=>t?.stage===stage).map(t=>t.key))
  return {
    id: row.child_id,
    items: row.work.filter(w=>keys.has(w.key)).map(({key,title,kind}) => ({key,title,kind})),
    diagnostics: (row.flow_stage===stage?row.diagnostics:[]).map(({code,what}) => ({code,what})),
    state: row.state,
  }
}

export function compare(before, row) {
  const cleared = [], pending = []
  for (const item of before.items) {
    if (row.work.some(w=>w.key===item.key)) continue
    // Disappearance from a filtered or locked projection is not proof of resolution.
    const verified = item.key.startsWith('record:') && row.actual.snapshot[0].some(r=>'record:'+r.id===item.key.split(':').slice(0,2).join(':') && r.status==='attended')
      || item.key.startsWith('guardian:') && row.confirmed_days.includes(item.key.slice(9))
      || item.key.startsWith('cap:') && row.tasks.some(t=>'cap:'+t.key===item.key && t.done)
      || item.key==='changed' && row.actual.done
      || item.key.startsWith('correction:') && row.invoice_correction?.closed
      || item.key==='receipt' && row.submitted && row.progress!=='rejected' && row.acceptance.status==='accepted'
      || item.key.startsWith('return:') && row.resolved_returns.includes(Number(item.key.slice(7)))
      || item.key==='opening'
      || item.key.startsWith('missing:') && row.actual.snapshot[0].some(r=>r.date===item.key.slice(8))
    if (verified) cleared.push(item.title)
    else pending.push(item.title)
  }
  for (const issue of before.diagnostics) {
    if (issue.code.startsWith('state_') || ['actual_time_unconfirmed','attendance_missing'].includes(issue.code)) continue
    if (!row.diagnostics.some(d=>d.code===issue.code && d.what===issue.what)) {
      const verified = before.state==='output_error' && row.output_checked && !row.diagnostics.some(d=>d.code===issue.code)
      if (verified) cleared.push(issue.what)
      else pending.push(issue.what)
    }
  }
  return {cleared,pending}
}

export function useBoardVisit(props, {batch,expanded,filter,stageFilter,search,focusId,selected,returnedId,originCell}) {
  const page = usePage()
  const result = ref(null)
  const restoring=ref(false)
  const restoreFailed=ref(false)
  const current = () => props.board.rows.find(row=>row.child_id===expanded.value)
  const previousMonth=ref(null)
  let pending = null
  let requested = null
  const rememberTask = task=>{requested=task}
  function report(before, saved) {
    const row = props.board.rows.find(r=>r.child_id===before?.id)
    if (!row || !before || row.child_id!==before.id) return
    result.value = {...compare(before,row),row,saved}
  }
  const before = router.on('before', event=>{
    if(event.defaultPrevented)return
    const visit=event.detail.visit
    const task=requested
    requested=null
    const row=task ? props.board.rows.find(r=>r.child_id===task.child) : current()
    if (visit.method!=='get') {
      const ids=visit.data?.child_ids
      const applies=row && (!ids || ids.includes(row.child_id)) && !visit.url.pathname.endsWith('/guide-mode')
      result.value=null
      pending=applies ? snapshot(row,stageFilter.value||props.board.flow.find(s=>s.current)?.key) : null
      return
    }
    if (visit.url.origin!==location.origin) return
    if (isBoard(visit.url)){
      const earlier=visit.url.searchParams.get('month')
      const child=Number(visit.url.searchParams.get('child_id'))
      if(earlier && earlier<props.board.month && child && props.board.late.some(l=>l.month===earlier&&l.child_id===child)){
        laterMonth={scope:scope(page),time:Date.now(),earlier,forChild:child,month:props.board.month,focus:focusId.value,
          child:expanded.value,position:window.scrollY,search:search.value,filter:filter.value,stage:stageFilter.value}
      }else if(laterMonth && earlier===laterMonth.month && previousMonth.value){
        origin=laterMonth
        laterMonth=null
      }
      return
    }
    const month=props.board.month
    const anchor=document.activeElement?.closest('[data-work],[data-cell]')
    const key=anchor?.dataset.work?.replace(/^work-\d+-/,'')
    const item=task?.item || row?.work.find(w=>w.key===key)
    const purpose=task?.title || item?.title || document.activeElement?.closest('a,button')?.innerText?.trim()?.slice(0,100)
    const date=(purpose||'').match(/\d{4}-\d\d-\d\d/)?.[0]||visit.url.searchParams.get('date')
    origin={selection:batch.value?props.board.rows.filter(r=>selected.value.includes(r.child_id)).map(r=>({id:r.child_id,token:r.token})):[],purpose,date,name:task?.name||row?.display_name,original:task?.month||month,
      taskKey:task?.key,time:Date.now(),scope:scope(page),month,search:search.value,filter:filter.value,
      stage:stageFilter.value||props.board.flow.find(s=>s.current)?.key,
      stageTitle:props.board.flow.find(s=>stageFilter.value?s.key===stageFilter.value:s.current)?.title,focus:focusId.value,child:row?.child_id,position:window.scrollY,
      work:row ? snapshot(row,stageFilter.value||props.board.flow.find(s=>s.current)?.key) : null,
      target:visit.url.hash.slice(1),anchor:task?.anchor||originCell.value?.id||anchor?.id,offset:task?.offset??originCell.value?.offset??anchor?.getBoundingClientRect().top}
  })
  const success=router.on('success',event=>{
    const saved=pending
    pending=null
    if (!saved || event.detail.page.component!==board || event.detail.page.props.billingIssue) return
    nextTick(()=>report(saved,true))
  })
  const finish=router.on('finish',()=>{pending=null})
  onMounted(()=>{
    if(laterMonth && laterMonth.scope===scope(page) && laterMonth.earlier===props.board.month &&
        laterMonth.forChild===props.focusChildId && Date.now()-laterMonth.time<=1800000) previousMonth.value=laterMonth
    else laterMonth=null
    const saved=origin
    origin=null
    if (!saved || saved.scope!==scope(page) || saved.month!==props.board.month || Date.now()-saved.time>1800000) return
    if (props.focusChildId && props.focusChildId!==saved.child && props.focusChildId!==saved.focus) return
    restoring.value=true
    const restore=()=>{
      restoring.value=false
      search.value=saved.search
      filter.value=saved.filter
      stageFilter.value=saved.stage
      expanded.value=null
      returnedId.value=saved.child
      focusId.value=saved.focus
      selected.value=[]
      report(saved.work,false)
      if(result.value){
        const type=saved.taskKey?.split(':')[0]
        result.value.source=saved.target==='certificate-decision_service_code'?'certificate':
          ['record','missing','guardian','return','claim','cap'].includes(type)?type:null
      }
      nextTick(()=>requestAnimationFrame(()=>{
        // Never silently expand a previously selected set or reuse a changed row.
        if(saved.selection?.length&&saved.selection.every(item=>props.board.rows.some(r=>r.child_id===item.id&&r.token===item.token&&document.getElementById('row-'+item.id)))){
          batch.value=true
          selected.value=saved.selection.map(item=>item.id)
        }
        window.scrollTo(0,saved.position)
        const target=document.getElementById(saved.anchor) || document.getElementById('row-'+saved.child) || document.getElementById('review-result') || document.getElementById('plan')
        if (target) {
          locate(target.id,false)
          const top=target.getBoundingClientRect().top
          if (target.id===saved.anchor && Number.isFinite(saved.offset)) {
            window.scrollBy(0,top-saved.offset)
          } else if (top<document.querySelector('header')?.offsetHeight || top>window.innerHeight) {
            target.scrollIntoView({block:'nearest'})
          }
        }
      }))
    }
    // History can contain a pre-edit page. Re-fetch before comparing it.
    router.get(route('billing.workflow.index',{month:saved.month,child_id:saved.focus||undefined}),{},
      {replace:true,preserveState:true,preserveScroll:true,onSuccess:restore,onFinish:()=>{if(restoring.value)restoreFailed.value=true}})
  })
  onUnmounted(()=>{before();success();finish()})
  return {review:result,rememberTask,previousMonth,restoring,restoreFailed}
}
