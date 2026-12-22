<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import GuardianConfirmations from './GuardianConfirmations.vue'
import TransportReconciliation from './TransportReconciliation.vue'
import {Head, Link, router, usePage} from '@inertiajs/vue3'
import {ref, computed, onMounted, nextTick} from 'vue'

import {locate,returnContext} from '@/billing/boardVisit'
const page=usePage()
const props=defineProps({grouped:Array,yearMonth:String,childId:[Number,String],children:Array,locked:Boolean,actualIssues:Array,guardianConfirmations:Array,guardianFilter:String,transportRows:Array,transportFilter:String})
// This is a view of the existing monthly records. Never choose another day
// if a concurrent correction removed the requested record.
const day=computed(()=>new URL(page.url,'http://localhost').searchParams.get('review_day'))
const check=computed(()=>day.value&&props.childId&&props.guardianConfirmations.find(
 row=>row.child_id===Number(props.childId)&&row.date===day.value))
const back=()=>nextTick(()=>router.visit(route('billing.workflow.index',{month:props.yearMonth,resume_stage:'actual',child_id:returnContext(page)?.focus||undefined}),{replace:true}))
onMounted(()=>{if(check.value)locate('guardian-confirmations-'+check.value.child_id+'-'+check.value.date,false)})
const ride=v=>v==null?'記録なし':Number(v)?'あり':'なし'
const allColumns=ref(false)
const compact=computed(()=>!!check.value&&!allColumns.value)
const selectedMonth=ref(props.yearMonth)
const selectedChild=ref(props.childId??'')
const applyFilter=()=>router.get(route('billing.daily-records.index'),{month:selectedMonth.value,child_id:selectedChild.value||undefined,guardian:props.guardianFilter||undefined,transport:props.transportFilter||undefined},{preserveState:false,replace:true})
const records=computed(()=>props.grouped.flatMap(group=>group.records))
const issueGroups=computed(()=>{
 const groups=new Map()
 for(const issue of props.actualIssues){
  const key=JSON.stringify([issue.date,issue.message]);if(!groups.has(key))groups.set(key,{date:issue.date,message:issue.message,children:new Map()})
  const name=props.children.find(child=>child.id===issue.child_id)?.name
  groups.get(key).children.set(issue.child_id,name?(props.children.filter(child=>child.name===name).length>1?`${name}（児童ID ${issue.child_id}）`:name):'児童ID '+issue.child_id)
 }
 return [...groups.values()].map(group=>({...group,names:[...group.children.values()]}))
})
</script>

<template>
 <Head title="月別の利用実績・請求確認" />
 <BreezeAuthenticatedLayout>
  <template #header="{boardReturn}"><div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-xl font-semibold text-gray-800">月別の利用実績・請求確認</h2><Link v-if="!boardReturn" :href="route('billing.workflow.index',{month:yearMonth})" class="rounded border px-3 py-2 text-sm text-primary-700">請求業務へ戻る</Link></div></template>
  <div class="py-6"><div class="mx-auto max-w-6xl space-y-4 px-4 sm:px-6">
   <FlashMessage />
   <div class="flex flex-wrap items-end gap-3 rounded-lg border bg-white p-4"><label class="text-sm">利用月<input v-model="selectedMonth" type="month" class="mt-1 block rounded border-gray-300" @change="applyFilter" /></label><label class="text-sm">児童<select v-model="selectedChild" class="mt-1 block max-w-full rounded border-gray-300" @change="applyFilter"><option value="">すべて</option><option v-for="child in children" :key="child.id" :value="child.id">{{child.name}}</option></select></label><span v-if="locked" class="rounded-full bg-blue-100 px-2 py-1 text-xs text-blue-700">請求確定済み</span></div>
   <div class="flex flex-wrap items-center justify-between gap-3 text-sm"><p class="text-gray-600">実績 {{records.length}}件 ／ 請求対象 {{records.filter(record=>record.billing_target).length}}件</p><p v-if="!day">日付から入力・修正できます。確認後は「請求業務へ戻る」から実績を締めます。</p></div>
   <div :class="check?'grid min-w-0 gap-4 xl:grid-cols-[minmax(21rem,2fr)_minmax(0,3fr)]':''">
    <section v-if="check" data-testid="guardian-focus" class="min-w-0">
     <p class="mb-2 text-sm">原簿と照合し、保護者から得た回答をこの日の保護者確認として保存します。出欠や時刻の修正は一覧の日付から開きます。</p>
     <p v-for="r in records.filter(r=>r.date===day)" :key="r.id" class="text-sm">{{r.status_label}}　来所 {{r.check_in_time||'—'}}　退所 {{r.check_out_time||'—'}}　迎え {{ride(r.pickup_done)}}　送り {{ride(r.dropoff_done)}}</p>
     <p v-if="page.props.billingIssue" role="alert">{{page.props.billingIssue.what}}</p>
     <GuardianConfirmations :key="day" focused :year-month="yearMonth" :child-id="childId" :children="children" :rows="[check]" @done="back"/>

    </section>
    <p v-else-if="day" role="alert">対象日の確認記録が見つかりません。月別実績を確認してください。</p>
    <div class="min-w-0 space-y-3">
     <button v-if="check" type="button" class="min-h-[44px] text-blue-900 underline" :aria-expanded="allColumns" @click="allColumns=!allColumns">{{compact?'学校日・種別・計算結果も表示':'出欠と送迎に戻す'}}</button>
     <div v-if="childId" class="flex flex-wrap justify-between gap-2 text-sm">
      <Link v-if="day" :href="route('billing.daily-records.index',{month:yearMonth,child_id:childId})" class="text-blue-900 underline">この児童の全日の保護者確認</Link>
      <Link :href="route('billing.daily-records.index',{month:yearMonth})" class="text-blue-900 underline">全児童の月別実績</Link>
     </div>
   <section v-for="group in grouped" :key="group.child.id" class="overflow-hidden rounded-lg border bg-white" :aria-label="group.child.name+'の月別実績'">
    <h3 class="border-b bg-gray-50 px-4 py-3 text-sm font-semibold">{{group.child.name}}<span v-if="group.child.name_kana" class="ml-2 font-normal text-gray-600">{{group.child.name_kana}}</span></h3>
    <div class="overflow-x-auto" tabindex="0" role="region" :aria-label="group.child.name+'の実績表'"><table class="w-full whitespace-nowrap text-sm"><thead class="bg-gray-50 text-xs text-gray-600"><tr><th class="px-3 py-2 text-left">日付・修正</th><th class="px-3 py-2 text-left">出欠</th><th class="px-3 py-2 text-center">来所</th><th class="px-3 py-2 text-center">退所</th><th v-if="!compact" class="px-3 py-2 text-center">学校日・休業日</th><th v-if="!compact" class="px-3 py-2 text-center">種別</th><th class="px-3 py-2 text-center">送迎完了</th><th class="px-3 py-2 text-center">請求対象</th><th v-if="!compact" class="px-3 py-2 text-left">計算結果</th></tr></thead>
     <tbody class="divide-y"><tr v-for="rec in group.records" :key="rec.id" :class="rec.date===day?'bg-blue-50 text-blue-950':''"><td class="whitespace-nowrap px-3 py-3"><Link :href="route('usage-records.index',{date:rec.date,child_id:group.child.id,billing_month:yearMonth})+'#usage-'+group.child.id" class="text-primary-700 underline">{{rec.date}}<strong v-if="rec.date===day" class="block">確認する日</strong></Link></td><td class="whitespace-nowrap px-3 py-3">{{rec.status_label}}</td><td class="px-3 py-3 text-center">{{rec.check_in_time||'—'}}</td><td class="px-3 py-3 text-center">{{rec.check_out_time||'—'}}</td><td v-if="!compact" class="whitespace-nowrap px-3 py-3 text-center">{{rec.school_day_label}}</td><td v-if="!compact" class="px-3 py-3 text-center" :title="rec.service_label">{{rec.service_type==='houday'?'放デイ':rec.service_type==='jidou'?'児発':'未設定'}}</td><td class="whitespace-nowrap px-3 py-3 text-center">{{[rec.pickup_done?'迎え':null,rec.dropoff_done?'送り':null].filter(Boolean).join('・')||'—'}}</td><td class="whitespace-nowrap px-3 py-3 text-center"><span :class="rec.billing_target?'text-green-700':'text-gray-500'">{{rec.billing_target?'対象':'対象外'}}</span></td><td v-if="!compact" class="whitespace-normal min-w-[12rem] px-3 py-3"><div v-for="dsr in rec.daily_service_records" :key="dsr.id" class="text-xs text-gray-600"><span class="font-mono">{{dsr.service_code}}</span> {{dsr.service_name}}（{{dsr.units}}単位）</div><span v-if="!rec.daily_service_records.length" class="text-xs text-gray-500">{{rec.billing_target?'計算結果なし':'請求対象外'}}</span></td></tr></tbody>
    </table></div>
   </section>
    </div>
   </div>
   <GuardianConfirmations v-if="!day" :rows="guardianConfirmations" :children="children" :year-month="yearMonth" :child-id="childId" :pending-only="guardianFilter==='pending'" />
   <TransportReconciliation v-if="transportRows.length || transportFilter" :rows="transportRows" :year-month="yearMonth" :child-id="childId" :alerts-only="transportFilter==='alerts'" />
   <details v-if="actualIssues.length" open class="rounded-lg border border-amber-200 bg-amber-50 p-4"><summary class="cursor-pointer text-sm font-semibold">確認事項 {{actualIssues.length}}件（対象 {{new Set(actualIssues.map(issue=>issue.child_id)).size}}名）</summary><ul class="mt-3 max-h-64 space-y-3 overflow-y-auto text-sm"><li v-for="issue in issueGroups" :key="issue.date+issue.message"><Link :href="route('usage-records.index',{date:issue.date})" class="text-primary-700 underline">{{issue.date}}</Link><span class="ml-2">{{issue.message}}</span><p class="mt-1 text-gray-600">{{issue.names.join('、')}}</p></li></ul></details>
   <div v-if="!grouped.length" class="rounded-lg border bg-white p-6 text-sm text-gray-600">この条件の利用実績はありません。<Link :href="route('usage-records.index',{date:yearMonth+'-01'})" class="ml-2 text-primary-700 underline">日別画面で入力する</Link></div>
  </div></div>
 </BreezeAuthenticatedLayout>
</template>
