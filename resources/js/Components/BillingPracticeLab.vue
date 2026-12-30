<script setup>
import SchoolDino from '@/Components/SchoolDino.vue'

import PracticeDesk from './BillingPracticeDesk.vue'
import Journey from './BillingPracticeJourney.vue'
import PracticeNote from './BillingPracticeNote.vue'
import {computed,ref,nextTick,onMounted,onBeforeUnmount} from 'vue'
import {Link} from '@inertiajs/vue3'
import {billingText} from '@/billing/text'
import {columns} from '@/billing/stageSheet.mjs'
import {useBillingDraft} from '@/billing/useBillingDraft'
import {prompts,takeaways} from '@/billing/practicePrompts.mjs'
import {handoff,continueLabel} from '@/billing/practiceNavigation.mjs'
import {checks,pairFor} from '@/billing/practicePairs.mjs'
import PracticePaper from '@/Components/BillingPracticePaper.vue'
import BoardMonth from './BillingPracticeMonth.vue'
import PracticeOffice from '@/Components/BillingPracticeOffice.vue'
import {cases,milestones} from '@/billing/practiceCases.mjs'
import FlowMap from '@/Components/BillingFlowMap.vue'
import StageCells from '@/Components/BillingStageCells.vue'
import TimeInput from '@/Components/TimeInput.vue'
import '../../css/billing.css'

const props=defineProps({guide:Object,copy:Object,returnUrl:String,linked:String})
const t=key=>billingText(props.copy,key)
const data=ref(null), busy=ref(false), error=ref(''), stopped=ref(false)
const editing=ref(false), values=ref([]), hints=ref(0)
const expanded=ref(false), paperDialog=ref(null)
const work=ref(null), period=ref(''), child=ref(''), message=ref(null), panel=ref(null), fieldset=ref(null)
const catalog=computed(()=>data.value?.catalog||{})
const teams=group=>Object.entries(data.value.offices||{}).filter(([id])=>id!=='board_month'&&group===groups[5])
const monthCourse=computed(()=>data.value?.offices?.board_month)
const desk=computed(()=>data.value?.desk)
const deskPanel=ref(null)
const workshops=section=>Object.entries(data.value?.workshops||{}).filter(([,item])=>item.section===section)
const office=computed(()=>data.value?.office)
const detailsOpen=ref(false)
const lesson=computed(()=>data.value?.lesson)
const active=computed(()=>catalog.value[lesson.value?.key])
const next=computed(()=>Object.keys(catalog.value).find(k=>catalog.value[k].active)
  ||Object.keys(catalog.value).find(k=>!catalog.value[k].completed))
const stage=computed(()=>lesson.value?.flow?.[lesson.value.stage-1])
const labels=computed(()=>columns[stage.value?.key]||[])
const groups=['基本操作','通常の月次請求','上限管理・他事業所連携','現場で起こる請求ミス','返戻・過誤・再請求','総合実習']
const categories=[
 ['basics','attendance'],['submission','guardian','grant','proxy'],['cap_other','cap_self'],
 ['certificate_renewal','quantity'],['late','rejected','claim','guardian_correction'],['ordinary']
]
const grouped=group=>categories[groups.indexOf(group)].map(key=>[key,catalog.value[key]])
const category=key=>groups[categories.findIndex(list=>list.includes(key))]
const person=computed(()=>children.find(c=>c.child_id===lesson.value.child))
const defaults=()=>lesson.value.fields.map(f=>f.initial)
const selected=ref(null)
const guideOn=ref(false)
const prompt=computed(()=>prompts[lesson.value?.id])
const match=computed(()=>lesson.value?.comparison)
const aligned=computed(()=>lesson.value && active.value.month===period.value && lesson.value.child===(lesson.value.alternate?'hinata':'sora'))
const pair=computed(()=>guideOn.value && aligned.value ? pairFor(match.value,lesson.value.paper,selected.value) : null)
const registry=computed(()=>[match.value.title,match.value.headers,match.value.points.map(point=>point[2])])
const statement=computed(()=>lesson.value.id==='calculate'&&lesson.value.review&&lesson.value.paper[0]==='請求明細書')
const amounts=computed(()=>Object.fromEntries(lesson.value.paper[2].map(([name,,amount])=>[name,amount])))
const bench=ref(null)
const attention=ref(null)
const guideNotice=computed(()=>statement.value&&pair.value?checks[pair.value.label]:'')
const simple=computed(()=>['arrival','departure'].includes(lesson.value?.id))
const hasHelp=computed(()=>aligned.value&&!lesson.value.review&&!simple.value&&(!editing.value||lesson.value.fields.length>0))
const showGuide=computed(()=>aligned.value&&(!lesson.value.review||statement.value))
const hintText=computed(()=>{
 const s=lesson.value
 if(!aligned.value)return ''
 if(hints.value===1){
  if(s.id==='close')return pair.value
   ? pair.value.label+' の出欠に続いて、来所同士・退所同士の順に見比べます。'
   : '日付順に両方の表をたどると、抜けや余計な日を見つけやすくなります。'
  if(statement.value&&pair.value)return pair.value.label+'の内訳と、対応する算定条件を照合します。'
  return '「'+labels.value[s.column]+'」と資料「'+s.paper[0]+'」を同じ児童・利用月で照合します。'
 }
 if(hints.value===2)return prompt.value.tip
 const fields=s.fields.filter(f=>f.type!=='optional').map(f=>f.label).join('・')
 if(editing.value&&error.value)return '正しい値は残したまま、指摘された欄を「'+s.paper[0]+'」で確かめてください。'
 const detail=fields?'「'+fields+'」を資料に合わせて':'対象の月と児童を確かめて'
 return (editing.value?'':'表の下の「'+prompt.value.open+'」から、')+detail+'「'+s.submit+'」を押します。'
})
// Saving the action and acknowledging its result are distinct. Only a computed
// statement still needs the learner's comparison after the operation.
const stepState=item=>item.state==='review'&&!statement.value?'done':item.state
const doneCount=computed(()=>lesson.value.route.filter(item=>stepState(item)==='done').length)
const scenario=computed(()=>cases[lesson.value.key])
function fold(){
 if(!mayLeave())return
 if(editing.value)resetForm()
 error.value=''
 guideOn.value=false
 hints.value=0
 detailsOpen.value=false
 nextTick(()=>document.querySelector('[data-task^="inspect-"]')?.focus())
}
function focusComparison(target){
 if(target.child!==lesson.value.child)return feedback('この児童は練習対象外です。資料は'+person.value.display_name+'さんのものです。変更はありません。')
 if(detailsOpen.value)return fold()
 detailsOpen.value=true
 error.value=''
 move(attention)
}
function showPair(index){
 selected.value=index
 guideOn.value=true
 nextTick(()=>{
  if(!pair.value)return
  const target=bench.value?.querySelector('[data-match]')
  const control=document.activeElement
  if(target && control?.getBoundingClientRect().top>0){
   const delta=target.getBoundingClientRect().bottom-innerHeight
   // Keep the focused switch visible even on short viewports.
   const room=control.getBoundingClientRect().top-(document.querySelector('.lab-bar')?.offsetHeight||0)-12
   if(delta>0 && room>0)window.scrollBy(0,Math.min(room,delta+12))
  }
 })
}
function toggleGuide(){
 if(guideOn.value)guideOn.value=false
 else showPair(selected.value??match.value.focus)
}
function processing(){
 if(!busy.value)return ''
 if(pending.value)return '保存状態を確認中…'
 if(!lesson.value||lesson.value.finished)return '練習を準備中…'
 if(editing.value)return lesson.value.submit+' ・ 処理中…'
 return '練習を読み込み中…'
}
const mayLeave=useBillingDraft(()=>editing.value&&values.value.some((x,i)=>x!==defaults()[i]),()=>busy.value)
const children=[
 {child_id:'sora',display_name:'青木 そら'},
 {child_id:'hinata',display_name:'白井 ひなた'}
]
const actionName=item=>item.active?'続きから再開':item.completed?'復習する':'練習を始める'
const move=async el=>{
 await nextTick()
 el.value?.focus({preventScroll:true})
 el.value?.scrollIntoView({block:'nearest'})
}
const help=ref(null), saved=ref(null)
function showHint(){
 hints.value=lesson.value.id==='close'?(hints.value?0:1):(hints.value+1)%4
 if(hints.value===3)move(help)
}
function resetForm(){
 editing.value=false
 values.value=[]
 hints.value=0
 error.value=''
}
function feedback(text){
 error.value=text
 move(message)
}
let epoch=0
const pending=ref(null)
const blocked=ref('')
async function transport(body,receipt){
 const response=await window.axios({
  url:route('practice.lab'),method:body?'post':'get',
  headers:{Accept:'application/json','X-Ucrm-Practice':'1',...(receipt?{'X-Practice-Receipt':receipt}:{})},
  data:body?{...body,version:data.value.version}:undefined,timeout:15000
 })
 if(!response.data?.version||!response.data?.catalog)throw Error('Invalid response')
 return response.data
}
async function request(body,recheck=false){
 if(busy.value || (pending.value&&!recheck))return
 const token=++epoch
 busy.value=true
 try {
  let result
  const sent=body&&body.op!=='resume'
  const receipt=sent?(recheck?pending.value.receipt:Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('')):null
  try {
   if(recheck)throw Error('Recheck')
   result=await transport(body,receipt)
  }catch(e){
   const code=e.response?.status
   if(!sent||token!==epoch||[401,403,409,419,422].includes(code))throw e
   pending.value={body,receipt}
   const latest=await transport(null,receipt)
   if(token!==epoch)return
   if(!latest.recovered){
    if(latest.version!==data.value.version)throw Object.assign(Error('Conflict'),{response:{status:409}})
    pending.value=null
    error.value='保存は確認できませんでした。入力を残しています。内容を確認して再試行してください。'
    if(!lesson.value&&!office.value&&!desk.value)blocked.value=error.value
    else if(!office.value&&!desk.value)move(message)
    return
   }
   result=latest
  }
  if(token!==epoch)return
  pending.value=null
  blocked.value=''
  const continuous=body?.op==='submit'&&lesson.value?.id===result.lesson?.id
  if(!continuous){expanded.value=false}
  data.value=result
  detailsOpen.value=!!lesson.value?.review
  guideOn.value=false
  if(body && lesson.value){
   period.value=lesson.value.id==='release'&&!lesson.value.review?'2026-07':active.value.month
   child.value=lesson.value.review?lesson.value.child:''
   selected.value=match.value?.focus
  }
  stopped.value=false
  resetForm()
  if(office.value||desk.value){error.value='';return}
  if(body){
   if(lesson.value?.review){
    await move(saved)
    document.querySelector('[data-testid=practice-continue]')?.scrollIntoView({block:'nearest'})
   }
   else if(body.op==='verify' && !lesson.value?.finished)move(work)
   else move(panel)
  }
  else if(props.linked && Object.hasOwn(catalog.value,props.linked)){
   // Wait until the course buttons are enabled before moving keyboard focus.
   busy.value=false
   await nextTick()
   const course=document.querySelector('[data-course="'+props.linked+'"] button')
   course?.focus()
   course?.scrollIntoView({block:'center'})
  }
 }catch(e){
  const status=e.response?.status
  if(token!==epoch)return
  if(status===422&&e.response.data.error&&(lesson.value||office.value||desk.value)){
   if(office.value||desk.value){error.value=e.response.data.error;return}
   const field=lesson.value.fields.findIndex(f=>e.response.data.error.includes('「'+f.label+'」'))
   const index=match.value.points.findIndex(point=>point[3].includes(field))
   if(index>=0 && guideOn.value)selected.value=index
   feedback(e.response.data.error)
  }else{
   if((pending.value||status===409||status===503)&&(lesson.value||office.value||desk.value)&&![401,403,419].includes(status)){
    blocked.value=status===409?'別の画面で更新されました。入力を確認してから保存状態を読み直してください。':'通信結果を確認できません。入力は残っています。再送せず保存状態を確認してください。'
    if(status===409)pending.value=null
    nextTick(()=>document.getElementById('check-save')?.focus())
    return
   }
   pending.value=null
   stopped.value=true
   resetForm()
   data.value=null
   feedback([401,403,419].includes(status)?'ログイン状態か権限が変わりました。操作を中止しました。':
    status===409?'別の画面で練習が更新されました。保存済みの状態を読み直してください。':
    '練習の状態を確認できません。操作を中止しました。再読み込みで保存状態を確認してください。')
  }
 }finally{if(token===epoch)busy.value=false}
}
function resolveSave(){
 if(busy.value)return
 if(pending.value)return request(pending.value.body,true)
 if((editing.value||office.value||deskPanel.value?.dirty)&&!window.confirm('入力中の内容を破棄し、保存済みの状態を読み直しますか？'))return
 blocked.value=''
 request()
}
function open(key){
 request({op:catalog.value[key].active?'resume':'start',course:key})
}
function restartOffice(){
 if(!busy.value && window.confirm('担当演習の途中経過を消して最初からやり直しますか？ 完了記録は残ります。')){
  request({op:'restart',course:office.value.key,confirmed:true})
 }
}
function reset(op,key){
 const effect=op==='clear'?'この練習の完了記録だけを消します。途中の操作は残ります。':
  'この練習の途中経過を消し、最初からやり直します。完了記録は残ります。'
 if(mayLeave()&&window.confirm('「'+catalog.value[key].title+'」\n'+effect+'\n実行しますか？'))request({op,course:key,confirmed:true})
}
function choose(key){
 if(key!==stage.value.key)feedback('今回は「'+stage.value.title+'」の工程です。この工程の対象欄で資料を照合してください。')
 else {
  if(!detailsOpen.value){document.querySelector('[data-task^="inspect-"]')?.focus();return}
  error.value=''
  const el=fieldset.value?.querySelector('input,select,textarea,[type=submit]')||document.querySelector('[data-task^="exercise-"]')||saved.value||document.querySelector('#practice-month')
  el?.focus()
  el?.scrollIntoView({block:'center'})
 }
}
function projection(row){
 const s=lesson.value
 return labels.value.map((_,i)=>{
  if(row.child_id!==s.child)return i===s.column && !s.review?{tasks:[{key:'other',title:'練習対象外',child:row.child_id}]}:{text:i===s.column?'練習対象外':'—'}
  if(i===s.column&&s.review){
   const text=s.context[i]
   return {tasks:[{child:row.child_id,key:'inspect-'+s.id,tone:'ok',expanded:detailsOpen.value,
    controls:detailsOpen.value?'compare-panel':undefined,title:text+(detailsOpen.value?'・閉じる':'・結果を見る')}]}
  }
  if(i===s.column&&!s.review)return {tasks:[{child:row.child_id,key:'inspect-'+s.id,expanded:detailsOpen.value,controls:detailsOpen.value?'compare-panel':undefined,title:[match.value.date,prompt.value.status+(detailsOpen.value?'・閉じる':'・照合へ')].filter(Boolean).join(' '),mode:s.issue?'issue':'exercise'}]}
  const changed=s.review && i in s.results.at(-1).after
  if(s.stage===1 && i<3 && s.context[i].includes('未登録'))return {tone:'wait',text:s.context[i]}
  return {tone:changed?'ok':undefined,text:s.context[i]}
 })
}
function begin(){
 if(busy.value||editing.value||lesson.value.review||!aligned.value)return
 error.value=''
 child.value=lesson.value.child
 hints.value=0
 if(match.value.date)selected.value=match.value.focus
 editing.value=true
 values.value=defaults()
 nextTick(()=>{
  const field=fieldset.value?.querySelector('input,select,textarea,[type=submit]')
  field?.focus({preventScroll:true})
  if(lesson.value.fields.length)fieldset.value?.scrollIntoView({block:'nearest'})
  field?.scrollIntoView({block:'nearest'})
 })
}
function cancel(){
 if(!mayLeave())return
 resetForm()
 nextTick(()=>document.querySelector('[data-task^="exercise-"]')?.focus())
}
function pause(){
 if(!mayLeave())return
 resetForm()
 data.value.lesson=null
 data.value.office=null
 data.value.desk=null
 move(panel)
}
function save(){
 const s=lesson.value
 // Acknowledge the change displayed in the sheet without transcribing it.
 const answers=s.review?[s.current]:values.value.map(v=>String(v??''))
 const missing=s.review?-1:answers.findIndex((v,i)=>v===''&&s.fields[i].type!=='optional')
 if(missing>=0)return feedback('「'+s.fields[missing].label+'」が未入力です。'+s.paper[0]+'を確認してください。')
 request({op:s.review?'verify':'submit',course:s.key,child:child.value,period:period.value,stage:s.stage,step:s.id,values:answers})
}
function restore(e){if(e.persisted)window.location.reload()}
// Rotation or zoom can move the active keyboard control outside the new viewport.
function keepFocusVisible(){
 const target=document.activeElement
 if(!target?.matches('.lab :focus-visible')||target.closest('dialog'))return
 const bar=document.querySelector('.lab-bar')
 const top=bar&&getComputedStyle(bar).position==='sticky'?bar.getBoundingClientRect().bottom:0
 const rect=target.getBoundingClientRect()
 if(rect.height>0&&rect.height+12<=window.innerHeight-top&&(rect.top<top+6||rect.bottom>window.innerHeight-6)){
  target.scrollIntoView({block:'center',behavior:'instant'})
 }
}
onMounted(()=>{
 request()
 window.addEventListener('pageshow',restore)
 window.addEventListener('resize',keepFocusVisible)
})
onBeforeUnmount(()=>{
 epoch++
 window.removeEventListener('pageshow',restore)
 window.removeEventListener('resize',keepFocusVisible)
})
</script>

<template>
 <div class="workspace-shell billing-ui lab min-h-screen">
  <header class="lab-bar border-b bg-white">
   <div class="wrap flex flex-wrap items-center gap-3 py-3">
    <SchoolDino portrait class="w-12"/>
    <span class="rounded bg-emerald-800 px-3 py-1 text-sm font-semibold text-white" data-testid="practice-mode">{{t('practice_mode')}}</span>
    <h1 class="text-lg font-semibold">{{t('page_title')}}</h1>
    <a :href="route('manual',{from:'practice',stage:stage?.key})" target="_blank" rel="noopener" class="ml-auto text-sm underline">マニュアル<span class="sr-only">（別タブ）</span></a>
    <Link :href="returnUrl" data-testid="practice-back" class="billing-secondary" >{{t('practice_back')}}</Link>
   </div>
  </header>
  <main id="main-content" class="wrap pb-14">
   <div v-if="stopped" class="mt-8">
    <p ref="message" tabindex="-1" role="alert" class="text-red-800">{{error}}</p>
    <button class="billing-secondary mt-3" @click="request()">練習を読み直す</button>
   </div>
   <p v-else-if="!data" role="status" class="py-8">あなたの練習を準備しています…</p>
   <template v-else>
    <div v-if="blocked" role="alert" class="my-3 text-red-800">
     {{blocked}}
     <button type="button" id="check-save" class="billing-secondary" :disabled="busy" @click="resolveSave">{{pending?'保存状態を確認する':'保存状態を読み直す'}}</button>
    </div>
    <div :inert="blocked?true:undefined">
    <div v-show="!lesson&&!office&&!desk" class="pt-6" data-testid="course-list">
     <h2 :ref="e=>{if(e&&!lesson&&!office&&!desk)panel=e}" tabindex="-1" class="text-xl">練習を選ぶ</h2>
     <p class="mt-2 text-sm">{{t('practice_scope')}}</p>
     <p class="text-sm text-slate-600" data-testid="experience-private-note">{{t('private_note')}}</p>
     <div v-if="monthCourse" data-testid="month-entry" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl bg-emerald-50 p-4">
      <div><h3>{{monthCourse.title}} <span v-if="monthCourse.completed" class="text-sm">✓ 完了</span></h3>
       <p class="text-sm mt-1">{{monthCourse.goal}}</p></div>
      <button class="primary" :disabled="busy" @click="request({op:monthCourse.active?'resume':'start',course:'board_month'})">{{monthCourse.active?'続きから':monthCourse.completed?'もう一度練習':'練習を始める'}}</button>
     </div>
     <section v-for="(group,level) in groups" :key="group" class="group">
      <div class="flex items-center gap-3">
       <span class="text-sm text-slate-500">0{{level+1}}</span><h3>{{group}}</h3><span class="text-sm text-slate-600">{{level===5?'':level===0?'基礎練習':'実践練習'}}</span>
      </div>
      <ul class="divide-y border-y">
      <li v-for="([key,course]) in grouped(group)" :key="key" :data-course="key" :class="{recommended:key===next}" class="course">

       <div>
        <h4>{{course.title}} <span v-if="key===next" class="ml-1 text-xs font-medium text-blue-800">{{course.active?'前回の続き':'おすすめ'}}</span></h4>
        <p class="mt-1 text-sm text-slate-600">{{course.goal}}</p>
       </div>
       <span class="state text-sm" :class="course.completed?'text-emerald-800':'text-slate-600'">{{course.active?(course.completed?'復習中':'練習中'):course.completed?'✓ 完了':'未練習'}}</span>
       <button type="button" :aria-label="course.title+' '+actionName(course)" :class="key===next?'primary':'billing-secondary'" :disabled="busy" @click="open(key)">{{actionName(course)}}</button>
      </li>
     </ul>
      <div v-for="([id,item]) in teams(group)" :key="id" :data-team="id" class="course border-b">
       <div><h4>{{item.title}}</h4><p class="mt-1 text-sm text-slate-600">{{item.goal}}</p></div>
       <span class="state text-sm text-slate-600">{{item.active?'担当中':item.completed?'✓ 完了':'未練習'}}</span>
       <button type="button" class="billing-secondary" :aria-label="item.title+' '+actionName(item)" :disabled="busy" @click="request({op:item.active?'resume':'start',course:id})">{{actionName(item)}}</button>
      </div>
      <div v-for="([id,item]) in workshops(level+1)" :key="id" :data-workshop="id" class="course border-b">
       <div><h4>{{item.title}}</h4><p class="mt-1 text-sm text-slate-600">{{item.goal}}</p></div>
       <span class="state text-sm">{{item.active?'練習中':item.completed?'✓ 完了':'未練習'}}</span>
       <button type="button" class="billing-secondary" :aria-label="item.title+' '+actionName(item)" :disabled="busy" @click="request({op:item.active?'resume':'start',course:id})">{{actionName(item)}}</button>
      </div>
     </section>
     <details v-if="Object.values(catalog).some(c=>c.completed)" class="mt-5 text-sm">
      <summary class="cursor-pointer py-2">完了記録の管理</summary>
      <div v-for="(c,k) in catalog" :key="k">
       <div v-if="c.completed" class="flex flex-wrap items-center justify-between gap-3 border-t py-2">
        {{c.title}}<button class="billing-secondary" :disabled="busy" @click="reset('clear',k)">この完了記録を消す</button>
       </div>
      </div>
     </details>
    </div>
    <PracticeDesk v-if="desk" ref="deskPanel" :desk="desk" :assignment="data.workshops[desk.key]" :busy="busy" :error="error"
     :category="groups[data.workshops[desk.key].section-1]" @send="request" @back="pause" @dismiss="error=''" />
    <BoardMonth v-if="office?.key==='board_month'" :office="office" :guide="guide" :busy="busy" :error="error"
     @send="request" @back="pause" @dismiss="error=''" @reset="restartOffice" />
    <PracticeOffice v-else-if="office"  :assignment="data.offices[office.key]" :office="office" :busy="busy" :error="error"
     @send="request" @back="pause" @dismiss="error=''" @reset="restartOffice" />
    <section v-if="lesson" data-testid="practice-board" class="pt-4">
     <nav class="flex flex-wrap items-center gap-3 text-sm text-slate-600" aria-label="パンくず">
      <button class="py-2 text-blue-800" :disabled="busy" @click="pause">練習一覧に戻る</button>
      ／ <span aria-current="page">{{category(lesson.key)}}</span>
     </nav>
     <div class="my-3" role="status">
      <h2 :ref="e=>{if(e&&lesson)panel=e}" tabindex="-1" class="text-xl w-fit">{{lesson.finished?'練習完了　':''}}{{active.title}}<span v-if="lesson.alternate" class="ml-2 text-sm text-blue-800">応用事例</span></h2>

     </div>
     <template v-if="lesson.finished">
      <p class="mt-4 text-sm text-slate-600">{{person.display_name}} さん　{{active.month}} 利用分</p>
      <ol class="my-3 divide-y border-y">
       <li v-for="item in lesson.results" :key="item.id" class="py-2">○　{{item.text}}</li>
      </ol>
      <h3>今回の業務のポイント</h3>
      <p class="my-2">{{takeaways[lesson.key]}}</p>
      <p class="text-sm text-slate-600">{{scenario[2]}}</p>
      <p v-if="next" class="mt-5">次の練習　{{catalog[next].goal}}</p>
      <p v-else-if="Object.values(data.offices).some(o=>!o.completed)" class="mt-4">一覧から複数の児童を担当する演習に進めます。</p>
      <div class="mt-4 flex flex-wrap gap-3">
       <button v-if="next" type="button" class="primary" :disabled="busy" @click="open(next)">次の練習へ　{{catalog[next].title}}</button>
       <button v-if="!lesson.alternate" class="billing-secondary" :disabled="busy" @click="request({op:'variant',course:lesson.key})">別の事例で練習</button>
      </div>
     </template>
     <template v-else>
      <Journey :situation="lesson.results.length?lesson.results.at(-1).text:scenario[0]" :task="scenario[1]"
       :progress="doneCount+' / '+lesson.route.length+' 完了'"
       :steps="lesson.route.map(item=>({title:milestones[item.id],state:stepState(item)}))" />
      <div class="billing-sheet mt-2 pt-2">
       <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center flex-wrap gap-x-4">
         <h3 ref="work" tabindex="-1">{{lesson.stage}}. {{stage.title}}</h3>
         <button type="button" class="text-sm text-blue-800" :aria-expanded="expanded" aria-controls="lesson-map" @click="expanded=!expanded">{{expanded?'全工程を閉じる':'全9工程を見る'}}</button>
        </div>
        <label class="text-sm" for="practice-month">利用月
         <select id="practice-month" class="ml-2 min-h-[44px]" v-model="period" :disabled="busy||editing||lesson.review" @change="fold">
          <option v-for="m in ['2026-06','2026-07','2026-08']" :key="m">{{m}}</option>
         </select>
        </label>
       </div>
       <div id="lesson-map" v-show="expanded">
        <FlowMap :guide="guide" :flow="lesson.flow" :selected="stage.key" @select="choose" />
       </div>
       <p v-if="!aligned" role="status" class="my-4 text-amber-900">この月に対象の記録はありません。{{person.display_name}}さんの利用月（{{active.month}}）を選んでください。</p>
       <div v-if="aligned" :style="{'--n':labels.length}" data-testid="practice-sheet">
        <div class="line sheet-header hidden md:grid"><span>児童</span><span v-for="label in labels" :key="label">{{label}}</span></div>
        <article v-for="row in children" :key="row.child_id" class="line sheet-row grid border-b" :aria-label="row.display_name">
         <strong>{{row.display_name}}</strong>
         <StageCells :stage="stage.key" :row="row" :projection="projection(row)" :disabled="busy" @begin="focusComparison" />
        </article>
       </div>
       <p v-if="!detailsOpen&&error" ref="message" tabindex="-1" role="alert" class="text-red-800">{{error}}</p>
       <Transition name="case-disclosure" @before-leave="el=>el.inert=true" @before-enter="el=>el.inert=false">
       <div v-if="detailsOpen&&aligned" id="compare-panel" @keydown.esc="!editing&&fold()">
       <div class="flex flex-wrap items-center justify-between gap-x-3 py-2">
        <p ref="attention" tabindex="-1" class="instruction" data-testid="practice-task">
         <strong>{{person.display_name}}</strong> さん　{{match.date ? match.date+'　' : ''}}{{lesson.review&&statement?'明細と根拠の照合':''}}
        </p>
        <button v-if="showGuide" type="button" class="text-sm text-blue-800" :aria-expanded="guideOn" @click="toggleGuide">{{guideOn?'確認箇所は見ない':'確認箇所を見る'}}</button>
       </div>
       <Transition name="case-disclosure"><section v-if="showGuide&&guideOn" aria-label="照合ガイド" class="guide">
        <div v-if="match.points.length>1&&!match.date" class="flex flex-wrap gap-2" role="group" aria-label="比較する項目">
         <button v-for="([name],i) in match.points" :key="name" type="button" :aria-pressed="selected===i" @click="showPair(i)">{{name}}</button>
        </div>
        <p v-if="pair" role="status" :class="{'sr-only':!guideNotice}"><span class="sr-only">比較中　{{pair.label}}　</span>{{guideNotice}}</p>
        <p v-else role="status">対応する記録を特定できません。対象の月と資料を確認してください。</p>
       </section></Transition>
       <dialog v-if="editing" ref="paperDialog" aria-label="照合資料" class="max-w-lg w-11/12 rounded-md p-3">
        <div class="flex items-center justify-between gap-2">
         <span class="text-emerald-800">練習中</span>
         <button type="button" autofocus class="text-blue-800" @click="paperDialog.close()">入力に戻る</button>
        </div>
        <PracticePaper :paper="lesson.paper" :person="person.display_name" :month="active.month" :selected="pair?.source" standalone />
       </dialog>
       <div class="bench" ref="bench">
        <PracticePaper :paper="lesson.paper" :person="person.display_name" :month="active.month" :selected="pair?.source" data-testid="practice-paper" />
        <PracticePaper v-if="aligned" :paper="registry" :person="person.display_name" :month="active.month" :selected="[pair?.record]" data-testid="practice-register" />

       </div>
       <div v-if="lesson.voucher" class="voucher" data-testid="sample-voucher">
        <h4>{{lesson.voucher[0]}}</h4>
        <p>{{person.display_name}}さんの保護者 様　{{active.month}}利用分</p>
        <strong>{{lesson.voucher[1]}}　{{lesson.voucher[2]}}</strong>
        <p>{{lesson.voucher[3]}}　{{lesson.voucher[4]}}</p>
        <p>青空教室　<span class="hidden print:inline">練習用</span></p>
       </div>
       <details v-if="statement&&aligned" class="text-sm mt-2">
        <summary>金額の読み方</summary>
        <p class="py-2">利用日数と基本報酬 → 加算・減算を含む合計単位 → 地域の単価で総費用額 → 負担額と給付費に分けます。</p>
        <p>この事例では加減算なし。実務ではサービスコード、地域単価、端数処理、負担上限月額、上限額管理の結果を確認します。</p>
       </details>
       <p v-if="statement&&aligned" class="equation">総費用額 {{amounts.総費用額}} ＝ 国保連 {{amounts.国保連請求}} ＋ 保護者 {{amounts.保護者負担}}</p>

       <p v-if="aligned&&!lesson.review&&!editing" class="rule" data-testid="practice-rule">{{prompt.rule}}</p>


       <div class="work-area">
         <button v-if="aligned&&!editing&&!lesson.review" type="button" class="primary"
           :data-task="'exercise-'+lesson.id" :aria-label="person.display_name+'　'+(match.date||'')+'　'+prompt.open"
           :disabled="busy" @click="begin">{{prompt.open}}</button>
         <form v-if="editing" ref="fieldset" class="space-y-3" @input="error=''" @submit.prevent="save">
          <div class="flex flex-wrap items-center justify-between gap-2">
           <h4>{{lesson.fields.length?'入力':'実行前の確認'}}　{{period}} ／ {{person.display_name}} {{match.date||''}}</h4>
           <button v-if="lesson.fields.length" type="button" class="paper-link billing-secondary" @click="paperDialog.showModal()">資料を見直す</button>
          </div>
          <div v-if="lesson.fields.length" class="fields">
           <label v-for="(field,i) in lesson.fields" :data-input="field.type" :key="field.label" :data-compare="pair?.fields.includes(i)||undefined" :class="{wide:['checkbox','reason','optional'].includes(field.type)}">
            <template v-if="field.type==='checkbox'">
             <input type="checkbox" true-value="yes" false-value="" v-model="values[i]" required :disabled="busy" />{{field.label}}
            </template>
            <template v-else>
             {{field.label}}
             <select v-if="Array.isArray(field.type)" v-model="values[i]" :disabled="busy" :aria-label="field.label">
              <option value="">選んでください</option>
              <option v-for="option in field.type" :key="option" :value="option">{{option}}</option>
             </select>
             <TimeInput v-else-if="field.type==='time'" v-model="values[i]" :disabled="busy" :aria-label="field.label" />
             <textarea v-else-if="field.type==='reason'" v-model="values[i]" rows="2" maxlength="60" :disabled="busy" :aria-label="field.label" />
             <input v-else :type="field.type==='optional'?'text':field.type" v-model="values[i]" :aria-label="field.label"
              :disabled="busy" maxlength="60" autocomplete="off" />
            </template>
           </label>
          </div>
          <p v-if="!lesson.fields.length||['renew','limit','allocation','repair','correct','refund','grant','paid'].includes(lesson.id)" class="text-sm">{{prompt.effect}}</p>
          <div class="flex flex-wrap items-center gap-x-4 gap-y-3">
           <button type="submit" class="primary" :disabled="busy">{{lesson.submit}}</button>
           <button type="button" class="text-sm text-blue-800" :disabled="busy" @click="cancel">戻る</button>
          </div>
         </form>
         <div v-else-if="lesson.review" class="outcome" data-testid="practice-saved">
          <div ref="saved" role="status" tabindex="-1" aria-atomic="true" class="w-fit">
           <h4>{{lesson.id==='close'?'実績締め完了':(statement?'自動処理完了（模擬）　':'')+lesson.current}}</h4>
           <PracticeNote :text="handoff(lesson)" />
          </div>
          <button class="primary mt-4" data-testid="practice-continue" :disabled="busy" @click="save">{{continueLabel(lesson)}}</button>
         </div>
         <p v-if="busy" role="status">{{processing()}}</p>
         <p v-if="error" ref="message" role="alert" tabindex="-1" class="my-3 text-red-800">{{error}}</p>
         <div v-if="hasHelp" class="help text-sm">
          <button type="button" class="text-blue-800" @click="showHint" :aria-expanded="hints>0">{{lesson.id==='close'&&hints?'ヒントを閉じる':['ヒントを見る','判断方法を見る','操作方法を見る','ヒントを閉じる'][hints]}}</button>
          <Transition name="case-disclosure"><p v-if="hints" tabindex="-1" ref="help" role="status" class="hint">{{hintText}}</p></Transition>
         </div>
        </div>
       </div>
       </Transition>
       <div class="mt-5 flex flex-wrap items-start justify-between gap-3 border-t text-sm">
        <button class="ml-auto text-slate-600" :disabled="busy" @click="reset('restart',lesson.key)">この練習を最初からやり直す</button>
       </div>
      </div>
     </template>
    </section>
    </div>
   </template>
  </main>
 </div>
</template>
<style scoped>
summary{cursor:pointer;min-height:44px;padding:.65rem 0}
.voucher {margin:1rem auto;padding:1.2rem;max-width:32rem;border:1px solid #93a1b2;line-height:1.9}
.voucher h4{text-align:center;letter-spacing:.13em;font-family:serif;font-size:1.2rem}
.voucher strong{display:block;margin-block:.65rem;padding-block:.2rem;border-bottom:1px solid;font-size:1.15rem}
.voucher p:last-child{text-align:right}
.fields [data-input=time]{max-width:10rem}
.fields [data-input=date]{max-width:14rem}
.fields [data-input=number]{max-width:12rem}

.wrap {max-width:68rem;margin:auto;padding-inline:1.5rem;overflow-wrap:anywhere}
.lab-bar {position:sticky;top:0;z-index:20}
.lab h2[tabindex="-1"]:focus-visible{outline-width:2px;width:fit-content}
.course {display:grid;grid-template-columns:minmax(0,1fr) 6rem 9rem;align-items:center;gap:1rem;padding:1rem}
.recommended {background:#f5f8ff;box-shadow:inset 3px 0 var(--bill-action)}
.primary {background:var(--bill-action);color:white;border-radius:6px;font-size:.9375rem;padding:.65rem 1rem;font-weight:600}
.course button {justify-content:center}
button {min-height:44px}
button:disabled {opacity:.6}

.line {grid-template-columns:1.45fr repeat(var(--n),minmax(0,1fr));align-items:center;text-align:center;padding:.65rem;font-size:.875rem}
.line :deep([data-task="other"]){background:transparent;color:var(--bill-muted)}
.line > :first-child {text-align:left}
.fields {display:flex;flex-wrap:wrap;gap:1rem}.fields label{flex:1 1 10rem;max-width:100%}.fields label.wide{flex:1 1 100%}
.fields label {display:grid;min-width:0;gap:.4rem;font-size:.9rem}
.fields :is(input:not([type=checkbox]),select,textarea){width:100%;min-width:0;min-height:44px}
.lab .paper-link{display:none}
.bridge{line-height:1.75;max-width:46em}
@media(prefers-reduced-motion:no-preference){
 #lesson-map{animation:show-context 160ms ease-out}
 @keyframes show-context{from{opacity:.35;transform:translateY(-2px)}to{opacity:1;transform:none}}
}
dialog::backdrop{background:#14283a66}
@media(max-width:767px),(max-height:560px){
 .lab .paper-link{display:inline-flex}
}
.instruction{flex:0 1 auto;max-width:100%}
.guide{padding-block:.25rem;font-size:.94rem;color:#47556a}
.guide button{padding:.4rem .65rem;color:var(--bill-action)}
.guide button[aria-pressed=true]{background:var(--bill-soft);box-shadow:inset 0 -2px currentColor}
.guide p{line-height:1.65;margin-top:.55rem}
.rule{max-width:68ch;line-height:1.7;margin:.55rem 0 .85rem}
.help{display:flex;align-items:center;gap:.8rem 1.25rem;flex-wrap:wrap;margin-top:.8rem}
.help button{padding-inline:.45rem}
.help p{flex:1 1 22rem;line-height:1.7}
.lab button:focus-visible{outline:2px solid var(--bill-action);outline-offset:3px}
.line :deep([data-task^="inspect-"]:not(.repair)){background:none;text-decoration:none}
.line :deep([data-task^="inspect-"]:hover){text-decoration:underline}
.equation{padding-block:.75rem;font-weight:600;font-variant-numeric:tabular-nums}
.work-area {padding-block:.35rem}
.fields label[data-compare]{border-inline-start:3px solid var(--bill-action);padding-inline-start:.6rem}
.bench :deep([data-match]){scroll-margin-top:9rem}
[data-testid=practice-sheet]{margin-top:.75rem}
.group{margin-top:1.6rem}
.group h3{color:var(--bill-muted);font-size:.9rem;margin-bottom:.5rem}
h4{font-weight:600}
.bench{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:2rem;align-items:start;margin-block:.75rem}
.hint{border-left:2px solid #a7bbda;padding-inline:.75rem}
.outcome h4{color:var(--bill-ok);margin-bottom:.5rem}
.outcome p{margin-top:.4rem;font-size:.9375rem}
.fields .wide{grid-column:1/-1}
.fields .wide:has([type=checkbox]){display:flex;align-items:center;min-height:44px}
.fields input[type=checkbox]{width:1.25rem;height:1.25rem}
.fields input[type=number]{max-width:14rem}
.lab :is(h3,h4,p,[role=status])[tabindex="-1"]:focus-visible{outline:2px solid var(--bill-action);outline-offset:3px;width:fit-content}
@media(max-width:767px){
 .bench{grid-template-columns:minmax(0,1fr);gap:1rem}

 .lab-bar .wrap{gap:.3rem;padding-block:.5rem}
 .lab-bar .billing-secondary{padding-block:.4rem}
 .source{margin-block:.75rem}
 .wrap{padding-inline:1rem}
 .course{grid-template-columns:minmax(0,1fr) auto;gap:.5rem;padding:.9rem .5rem}
 .course div{grid-column:1/-1}
 .state{grid-column:1}
 .line{grid-template-columns:repeat(2,minmax(0,1fr));text-align:left}
 .line strong{grid-column:1/-1}
 .lab-bar h1{font-size:1rem}
}
@media(max-height:560px){.lab-bar{position:static}}
@media(min-height:561px){.lab :is(button,input,select,a,[tabindex]){scroll-margin-top:9rem}}
</style>
