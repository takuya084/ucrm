<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import {useBillingDraft} from '@/billing/useBillingDraft'
import FlashMessage from '@/Components/FlashMessage.vue'
import GuardianConfirmations from './GuardianConfirmations.vue'
import TransportReconciliation from './TransportReconciliation.vue'
import {Head, Link, router, usePage} from '@inertiajs/vue3'
import {ref, computed, onMounted, nextTick} from 'vue'

import {locate,returnContext} from '@/billing/boardVisit'
const page=usePage()
const props=defineProps({grouped:Array,timeRepairs:[Object,Array],highlight:Number,yearMonth:String,childId:[Number,String],children:Array,locked:Boolean,actualIssues:Array,guardianConfirmations:Array,confirmedCells:Array,guardianFilter:String,transportRows:Array,transportFilter:String})
// This is a view of the existing monthly records. Never choose another day
// if a concurrent correction removed the requested record.
const day=computed(()=>new URL(page.url,'http://localhost').searchParams.get('review_day'))
const requested=computed(()=>props.highlight??props.childId)
const current=(id,date)=>id===Number(requested.value)&&date===day.value
const checks=computed(()=>new Map([...props.confirmedCells,...props.guardianConfirmations].map(c=>[c.child_id+'|'+c.date,c])))
const check=computed(()=>day.value&&checks.value.get(requested.value+'|'+day.value))
const hasDayRow=computed(()=>check.value&&props.grouped.some(g=>g.child.id===requested.value&&g.records.some(r=>r.date===day.value)))
const forDate=(id,date)=>checks.value.get(id+'|'+date)
const back=()=>nextTick(()=>router.visit(route('billing.workflow.index',{month:props.yearMonth,resume_stage:'actual',child_id:returnContext(page)?.focus||undefined}),{replace:true}))
const scrollRight=ref(false)
function alignColumns(){
 const table=document.querySelector('[data-review-row]')?.closest('table')
 if(!table)return
 scrollRight.value=!scrollRight.value
 const frame=table.parentElement
 frame.scrollLeft=scrollRight.value?frame.scrollWidth:0
}
onMounted(()=>{
 if(check.value)locate('guardian-confirmations-'+check.value.child_id+'-'+check.value.date)
 else if(props.highlight&&!location.hash)locate('month-records-'+props.highlight)
})
const reviewHref=(id,date)=>route('billing.daily-records.index',{month:props.yearMonth,child_id:id,review_day:date})+'#guardian-confirmations-'+id+'-'+date
const selectedMonth=ref(props.yearMonth)
const selectedChild=ref(props.childId??'')
const applyFilter=()=>router.get(route('billing.daily-records.index'),{month:selectedMonth.value,child_id:selectedChild.value||undefined,guardian:props.guardianFilter||undefined,transport:props.transportFilter||undefined},{preserveState:false,replace:true})
const records=computed(()=>props.grouped.flatMap(group=>group.records))
const pendingGuardians=computed(()=>props.guardianConfirmations.filter(c=>c.status!=='confirmed').length)
const childNames=computed(()=>new Map(props.children.map(child=>[child.id,child.name])))
const issueGroups=computed(()=>{
 const groups=new Map()
 for(const issue of props.actualIssues){
  const key=JSON.stringify([issue.date,issue.message]);if(!groups.has(key))groups.set(key,{date:issue.date,message:issue.message,children:new Map()})
  const name=childNames.value.get(issue.child_id)
  groups.get(key).children.set(issue.child_id,name?(props.children.filter(child=>child.name===name).length>1?`${name}（児童ID ${issue.child_id}）`:name):'児童ID '+issue.child_id)
 }
 return [...groups.values()].map(group=>({...group,names:[...group.children.values()]}))
})
// The board owns validation, locking and the commit. Keep draft and focus local.
const draft=ref(null), saving=ref(false), feedback=ref(''), failure=ref('')
const mayLeave=useBillingDraft(()=>!!draft.value?.value,()=>saving.value)
const clockId=(id,field)=>'time-'+id+'-'+field
const quick=(rec,field)=>props.timeRepairs?.[rec.id]?.field===field
function editTime(rec,field){
 if(draft.value||saving.value)return
 draft.value={id:rec.id,field,token:props.timeRepairs[rec.id].token,value:''}
 failure.value=feedback.value=''
 nextTick(()=>document.getElementById('missing-clock')?.focus())
}
function closeTime(saved=false){
 if(!saved&&!mayLeave())return
 const {id,field}=draft.value
 draft.value=null
 nextTick(()=>{
  const cell=document.getElementById(clockId(id,field))
  if(!cell)return
  const target=cell.querySelector('button')||cell
  target.focus({preventScroll:true})
  target.scrollIntoView({block:'nearest',inline:'nearest',behavior:'instant'})
 })
}
function saveTime(child,rec){
 if(!draft.value||saving.value)return
 const {field,value,token}=draft.value
 failure.value=''
 saving.value=true
 router.patch(route('billing.board.actual',rec.id),{
  month:props.yearMonth,child_id:child.id,token,status:rec.status,repair_time:field,return_to_month:true,
  check_in_time:rec.check_in_time,check_out_time:rec.check_out_time,[field]:value,
  billing_target:rec.billing_target,pickup_done:!!rec.pickup_done,dropoff_done:!!rec.dropoff_done,shortening_reason:'none'
 },{
  preserveScroll:true,preserveState:true,
  onSuccess:response=>{
   if(response.props.billingIssue){failure.value=response.props.billingIssue.what;return}
   const fresh=response.props.grouped.find(g=>g.child.id===child.id)?.records.find(r=>r.id===rec.id)
   if(fresh?.[field]!==value){failure.value='保存結果を確認できません。再読み込みして原簿と照合してください。';return}
   feedback.value=child.name+' '+rec.date+' '+(field==='check_in_time'?'来所':'退所')+' '+value+' を保存'
   closeTime(true)
  },
  onError:errors=>failure.value='保存できません。'+Object.values(errors)[0],
  onFinish:()=>saving.value=false
 })
}
</script>

<template>
 <Head title="月別の利用実績・請求確認" />
 <BreezeAuthenticatedLayout has-board-link>
  <template #header="{boardReturn}"><div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-xl font-semibold text-gray-800">月別の利用実績・請求確認</h2><Link v-if="!boardReturn" :href="route('billing.workflow.index',{month:yearMonth})" class="rounded border px-3 py-2 text-sm text-primary-700">請求業務へ戻る</Link></div></template>
  <div class="py-3"><div class="mx-auto max-w-screen-2xl space-y-2 px-4 sm:px-6">
   <FlashMessage />
   <div class="flex flex-wrap items-end gap-3 bg-white py-2"><label class="text-sm">利用月<input v-model="selectedMonth" type="month" class="mt-1 block rounded border-gray-300" @change="applyFilter" /></label><label class="text-sm">児童<select v-model="selectedChild" class="mt-1 block max-w-full rounded border-gray-300" @change="applyFilter"><option value="">すべて</option><option v-for="child in children" :key="child.id" :value="child.id">{{child.name}}</option></select></label><span v-if="locked" class="rounded-full bg-blue-100 px-2 py-1 text-xs text-blue-700">請求確定済み</span></div>
   <div class="flex flex-wrap items-center justify-between gap-3 text-sm"><p class="text-gray-600">全{{grouped.length}}名 ／ 実績 {{records.length}}件 ／ 請求対象 {{records.filter(record=>record.billing_target).length}}件 <a v-if="actualIssues.length" class="ml-2 font-semibold text-amber-900 underline" href="#record-issues">実績の要確認 {{actualIssues.length}}件</a><a v-if="pendingGuardians&&!day" href="#guardian-queue" class="ml-2 text-amber-900 underline">保護者の確認待ち {{pendingGuardians}}件</a></p><span role="status" class="font-medium text-emerald-900">{{feedback}}</span></div>
   <div v-if="day" class="flex flex-wrap items-center gap-3 text-sm">
    <Link :href="route('billing.daily-records.index',{month:yearMonth})" class="text-primary-700 underline">全児童の月別実績</Link>
    <button v-if="check" type="button" class="min-h-[44px] text-blue-900 underline" @click="alignColumns">{{scrollRight?'出欠と送迎に戻す':'学校日・種別・計算結果も表示'}}</button>
    <p v-else role="alert">対象日の確認記録なし。月別実績を照合してください。</p>
   </div>
   <div v-if="grouped.length" class="month-view">
    <button class="month-jump" type="button" @click="$refs.monthFrame.scrollLeft=$refs.monthFrame.scrollLeft>0?0:$refs.monthFrame.scrollWidth">日付 ⇄ 計算結果</button>
    <div ref="monthFrame" class="month-scroll"  scroll-region tabindex="0" role="region" aria-label="月別実績のスクロール">
    <table :aria-label="childId?'児童別の月別利用実績':'全児童の月別利用実績'" class="w-full whitespace-nowrap text-sm">
     <thead><tr><th scope="col" class="text-left">児童</th><th scope="col" class="px-3 py-2 text-left">日付・修正</th><th scope="col" class="px-3 py-2 text-left">出欠</th><th scope="col" class="px-3 py-2 text-center">来所</th><th scope="col" class="px-3 py-2 text-center">退所</th><th scope="col" class="px-3 py-2 text-center">保護者</th><th scope="col" class="px-3 py-2 text-center">学校日・休業日</th><th scope="col" class="px-3 py-2 text-center">種別</th><th scope="col" class="px-3 py-2 text-center">送迎完了</th><th scope="col" class="px-3 py-2 text-center">請求対象</th><th scope="col" id="calculation-result" class="px-3 py-2 text-left">計算結果</th></tr></thead>
     <tbody v-for="group in grouped" :key="group.child.id" :id="'month-records-'+group.child.id"
            tabindex="-1" class="month-group" :aria-label="group.child.name+'の月別実績'"><template v-for="rec in group.records" :key="rec.id">
     <tr :data-record="rec.id" :data-review-row="current(group.child.id,rec.date)||undefined" :class="current(group.child.id,rec.date)?'bg-blue-50 text-blue-950':''">
      <th scope="row" class="name text-left">{{group.child.name}}<span v-if="group.child.name_kana" class="block font-normal text-slate-600">{{group.child.name_kana}}</span></th>
      <td class="whitespace-nowrap px-3 py-3"><Link :href="route('usage-records.index',{date:rec.date,child_id:group.child.id,billing_month:yearMonth})+'#usage-'+group.child.id" class="text-primary-700 underline">{{rec.date}}<strong v-if="current(group.child.id,rec.date)" class="block">確認する日</strong></Link></td><td class="whitespace-nowrap px-3 py-3">{{rec.status_label}}</td><td v-for="field in ['check_in_time','check_out_time']" :key="field" :id="clockId(rec.id,field)" tabindex="-1" class="text-center" :class="{'clock-error':rec.status==='attended'&&!rec[field]}">
       <span v-if="rec.status==='attended'&&!rec[field]" class="clock-subject" aria-hidden="true">{{group.child.name}} · {{rec.date.slice(5).replace('-','/')}}</span>
       <form v-if="draft?.id===rec.id&&draft.field===field" @submit.prevent="saveTime(group.child,rec)" @keydown.esc.prevent="closeTime()">
        <label for="missing-clock">原簿の{{field==='check_in_time'?'来所':'退所'}}時刻</label>
        <input id="missing-clock" :aria-label="group.child.name+' '+rec.date+' 原簿の'+(field==='check_in_time'?'来所':'退所')+'時刻'"
               :aria-invalid="!!failure" :aria-describedby="failure?'clock-failure':undefined" v-model="draft.value" type="time" required :disabled="saving" class="block rounded border-slate-400"/>
        <button type="submit" class="rounded bg-blue-800 px-3 py-2 text-white" :disabled="saving">保存</button>
        <button type="button" class="px-2 py-2 underline" :disabled="saving" @click="closeTime()">取消</button>
        <p v-if="failure" id="clock-failure" role="alert" class="max-w-52 whitespace-normal">{{failure}}</p>
       </form>
       <button v-else-if="quick(rec,field)" type="button" class="min-h-[44px] font-semibold underline" :disabled="!!draft" :aria-label="group.child.name+' '+rec.date+(field==='check_in_time'?' 来所':' 退所')+'時刻を入力'" @click="editTime(rec,field)">未入力</button>
       <Link v-else-if="rec.status==='attended'&&!rec[field]" class="text-red-900 underline" :href="route('usage-records.index',{date:rec.date,child_id:group.child.id,billing_month:yearMonth})+'#usage-'+group.child.id" :aria-label="group.child.name+' '+rec.date+(field==='check_in_time'?' 来所':' 退所')+'時刻を確認'">未入力</Link>
       <span v-else>{{rec[field]||'—'}}</span>
      </td><td class="px-3 py-3 text-center">
       <template v-if="forDate(group.child.id,rec.date)">
        <Link :href="reviewHref(group.child.id,rec.date)" class="underline" :class="forDate(group.child.id,rec.date).status==='confirmed'?'text-emerald-800':'text-amber-900'">{{forDate(group.child.id,rec.date).label}}</Link>
       </template>
       <span v-else>記録なし</span>
      </td><td class="whitespace-nowrap px-3 py-3 text-center">{{rec.school_day_label}}</td><td class="px-3 py-3 text-center" :title="rec.service_label">{{rec.service_type==='houday'?'放デイ':rec.service_type==='jidou'?'児発':'未設定'}}</td><td class="whitespace-nowrap px-3 py-3 text-center">{{[rec.pickup_done?'迎え':null,rec.dropoff_done?'送り':null].filter(Boolean).join('・')||'—'}}</td><td class="whitespace-nowrap px-3 py-3 text-center"><span :class="rec.billing_target?'text-green-700':'text-gray-500'">{{rec.billing_target?'対象':'対象外'}}</span></td><td headers="calculation-result" class="whitespace-normal min-w-[12rem] px-3 py-3"><div v-for="dsr in rec.daily_service_records" :key="dsr.id" class="text-xs text-gray-600"><span class="font-mono">{{dsr.service_code}}</span> {{dsr.service_name}}（{{dsr.units}}単位）</div><span v-if="!rec.daily_service_records.length" class="text-xs text-gray-500">{{rec.billing_target?'計算結果なし':'請求対象外'}}</span></td></tr>
     <tr v-if="check&&current(group.child.id,rec.date)&&group.records.find(r=>r.date===day).id===rec.id">
      <td colspan="11" class="whitespace-normal">
       <section data-testid="guardian-focus" class="month-editor">
        <p v-if="page.props.billingIssue" role="alert">{{page.props.billingIssue.what}}</p>
        <GuardianConfirmations :key="check.child_id+'-'+day" focused :year-month="yearMonth" :child-id="check.child_id" :children="children" :rows="[check]" @done="back"/>
       </section>
      </td>
     </tr>
     </template></tbody>
    </table></div>
   </div>
   <section v-if="check&&!hasDayRow" data-testid="guardian-focus">
    <p role="status">当日の利用実績なし。保護者の確認記録を照合してください。</p>
    <GuardianConfirmations focused :key="check.child_id+'-'+day" :year-month="yearMonth" :child-id="check.child_id" :children="children" :rows="[check]" @done="back"/>
   </section>
   <div v-if="!day" id="guardian-queue" class="scroll-mt-32"><GuardianConfirmations :rows="guardianConfirmations" :children="children" :year-month="yearMonth" :child-id="childId" :pending-only="guardianFilter==='pending'" /></div>
   <TransportReconciliation v-if="transportRows.length || transportFilter" :rows="transportRows" :year-month="yearMonth" :child-id="childId" :alerts-only="transportFilter==='alerts'" />
   <details v-if="actualIssues.length" id="record-issues" open class="scroll-mt-40 rounded-lg border border-amber-200 bg-amber-50 p-4"><summary class="cursor-pointer text-sm font-semibold">確認事項 {{actualIssues.length}}件（対象 {{new Set(actualIssues.map(issue=>issue.child_id)).size}}名）</summary><ul class="mt-3 max-h-64 space-y-3 overflow-y-auto text-sm"><li v-for="issue in issueGroups" :key="issue.date+issue.message"><Link :href="route('usage-records.index',{date:issue.date})" class="text-primary-700 underline">{{issue.date}}</Link><span class="ml-2">{{issue.message}}</span><p class="mt-1 text-gray-600">{{issue.names.join('、')}}</p></li></ul></details>
   <div v-if="!grouped.length" class="rounded-lg border bg-white p-6 text-sm text-gray-600">この条件の利用実績はありません。<Link :href="route('usage-records.index',{date:yearMonth+'-01'})" class="ml-2 text-primary-700 underline">日別画面で入力する</Link></div>
  </div></div>
 </BreezeAuthenticatedLayout>
</template>

<style scoped>
.month-view {container-type:inline-size}
.month-jump {display:none}
@container (max-width:72rem){
 .month-jump {display:block;min-height:44px;margin-left:auto;color:var(--bill-action);text-decoration:underline;font-size:.875rem}
 .month-scroll :is(td,th) {padding-inline:.375rem}
}
.month-scroll {container-type:inline-size;max-height:70dvh;overflow:auto;scroll-padding:3.2rem 0 1rem 12rem;
 border:1px solid var(--bill-line);border-radius:.625rem;background:white;font-variant-numeric:tabular-nums}
.month-scroll table {border-collapse:separate;border-spacing:0}
.month-scroll :is(td,th) {padding:.5rem .625rem;border-bottom:1px solid var(--bill-line)}
.month-scroll thead th {position:sticky;top:0;z-index:3;color:var(--bill-ink);background:var(--bill-soft)}
.month-group+.month-group tr:first-child>* {border-top:2px solid #99b7aa}
.month-scroll tr:hover,.month-scroll tr:focus-within {background:var(--bill-soft)}
.month-scroll .name,.month-scroll thead th:first-child {position:sticky;left:0;z-index:2;max-width:12rem;min-width:9rem;overflow-wrap:anywhere;white-space:normal;background:#f7faf8}
.month-scroll thead th:first-child {z-index:4;background:var(--bill-soft)}
.month-scroll [data-review-row]>.name {background:var(--bill-soft);box-shadow:inset 3px 0 var(--bill-action)}
.month-scroll .clock-error {background:#fff4e9;color:#882c1b}
.clock-subject {display:none}
@container(max-width:740px){
 .month-scroll .clock-subject {display:block;white-space:normal;overflow-wrap:anywhere;max-width:10rem;min-width:8rem}
 .month-scroll .clock-error form {width:10rem}
 .month-scroll .clock-error input {width:100%}
}
.month-scroll td:has(.month-editor){padding:0}
.month-editor{position:sticky;left:0;width:100cqi;overflow-wrap:anywhere;border-left:3px solid var(--bill-action)}
.month-editor :deep(input),.month-editor :deep(select){max-width:100%}
.month-editor :deep(li){scroll-margin-block:3rem 1rem}
@container(max-width:580px){.month-scroll .name,.month-scroll thead th:first-child{left:auto;min-width:7rem}}
@media(max-width:640px){.month-scroll{scroll-padding-inline-start:0}}
@media(max-height:420px){.month-scroll{max-height:none}}
</style>
