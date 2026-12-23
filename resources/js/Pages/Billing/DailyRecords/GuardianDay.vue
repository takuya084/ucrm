<script setup>
import {Head,Link,router,usePage} from '@inertiajs/vue3'
import {nextTick,onMounted} from 'vue'
import Layout from '@/Layouts/Authenticated.vue'
import GuardianConfirmations from './GuardianConfirmations.vue'
import {locate,returnContext} from '@/billing/boardVisit'
const props=defineProps({child:Object,records:Array,check:Object,yearMonth:String})
const page=usePage()
const back=()=>nextTick(()=>router.visit(route('billing.workflow.index',{month:props.yearMonth,resume_stage:'actual',child_id:returnContext(page)?.focus||undefined}),{replace:true}))
const ride=value=>value==null?'記録なし':Number(value)?'あり':'なし'
onMounted(()=>locate('guardian-confirmations-'+props.child.id+'-'+props.check.date,false))
</script>
<template>
 <Head title="保護者への実績確認"/>
 <Layout>
  <template #header><h1 class="text-xl font-semibold">保護者への実績確認</h1></template>
  <section class="mx-auto max-w-3xl space-y-4 p-4" data-testid="guardian-focus">
   <div v-for="(record,i) in records" :key="i" class="flex flex-wrap gap-x-5 gap-y-2">
    <strong>{{record.status}}</strong>
    <span>来所 {{record.arrival||'—'}}</span><span>退所 {{record.departure||'—'}}</span>
    <span>迎え {{ride(record.pickup)}}</span><span>送り {{ride(record.dropoff)}}</span>
   </div>
   <p v-if="!records.length">現在の利用記録がありません。日別の実績を確認してください。</p>
   <p>当日の原簿と照合し、保護者から確認を得た場合だけ「確認済み」を記録します。相違はその内容を残してください。</p>
   <p v-if="page.props.billingIssue" role="alert">{{page.props.billingIssue.what}}</p>
   <GuardianConfirmations focused :year-month="yearMonth" :child-id="child.id" :children="[child]" :rows="[check]" @done="back"/>
   <div class="flex flex-wrap justify-between gap-4 text-blue-900 underline">
    <button type="button" @click="back">実績の確認・締めに戻る</button>
    <Link :href="route('billing.daily-records.index',{month:yearMonth,child_id:child.id})">この児童の月別実績</Link>
   </div>
  </section>
 </Layout>
</template>
