<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import BillingWorkflowTask from '@/Components/BillingWorkflowTask.vue'
import {Head,Link,router,usePage} from '@inertiajs/vue3'
import {ref,reactive,computed,watch} from 'vue'
const props=defineProps({workflow:Object,guide:Object})
const page=usePage();const month=ref(props.workflow.month)
const firstOpen=()=>props.workflow.steps.find(s=>!['complete','not_required'].includes(s.status))?.number??5
const open=ref(firstOpen());const filter=ref('all');const roles=reactive({})
watch(()=>props.workflow.revision,()=>{if(['complete','not_required'].includes(props.workflow.steps[open.value-1]?.status))open.value=firstOpen()})
const selected=computed(()=>props.workflow.steps[open.value-1])
const tasks=computed(()=>selected.value.tasks.filter(t=>filter.value==='all'||t.role===filter.value))
const status={complete:'完了',not_required:'対象なし',blocked:'準備・確認が必要',waiting:'受領待ちあり',active:'作業中'}
const formatted=month=>`${Number(month.slice(0,4))}年${Number(month.slice(5,7))}月`
const changeMonth=()=>router.get(route('billing.workflow.index'),{month:month.value},{preserveState:false})
const links=computed(()=>({billing:route('billing.index',{month:props.workflow.month}),caps:route('billing.cap-management.index',{month:props.workflow.month}),invoices:route('billing.invoices.index',{month:props.workflow.month}),print:route('billing.guardian-print.index',{month:props.workflow.month}),details:props.workflow.period_id?route('billing.show',props.workflow.period_id):route('billing.index',{month:props.workflow.month})}))
const labelRole=role=>({self:'自事業所で管理',other:'他事業所が管理',none:'上限管理対象外',unknown:'管理役割を確認'})[role]
function saveRole(row){
 const value=roles[row.child_id]||{};const data={role:value.role||row.role};if(data.role==='other')data.manager_id=Number(value.manager_id||row.manager_id||0)
 router.post(route('billing.workflow.record'),{month:props.workflow.month,key:'role:'+row.child_id,token:row.token,revision:props.workflow.revision,confirmed:true,data},{preserveScroll:true})
}
const calculate=()=>{if(confirm(`${formatted(props.workflow.month)}利用分を計算します。既存の下書き明細は作り直されます。続けますか？`))router.post(route('billing.calculate'),{year_month:props.workflow.month,return_to_workflow:true})}
const daysLabel=d=>d==null?'':d<0?`${-d}日超過`:d===0?'今日まで':`あと${d}日`
const urgencyClass=u=>u==='overdue'?'bg-red-100 text-red-800':u==='soon'?'bg-amber-100 text-amber-900':'bg-white text-gray-700'
const openGuideStep=()=>{if(props.guide?.step){open.value=props.guide.step;filter.value='all'}}
const calculateCap=child=>router.post(route('billing.workflow.calculate-cap'),{month:props.workflow.month,child_id:child},{preserveScroll:true})
</script>
<template>
 <Head title="請求業務" />
 <BreezeAuthenticatedLayout>
  <template #header><div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-xl font-semibold">請求業務</h2><p class="mt-1 text-sm text-gray-600">{{formatted(workflow.month)}}利用分 ／ {{formatted(workflow.claim_month)}}請求</p></div><label class="text-sm">利用月<input v-model="month" type="month" class="ml-2 rounded border-gray-300" @change="changeMonth" /></label></div></template>
  <div class="py-6"><div class="mx-auto max-w-6xl space-y-4 px-4 sm:px-6">
   <FlashMessage />
   <p v-for="(error,key) in page.props.errors" :key="key" role="alert" class="rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800">{{error}}</p>
   <section v-if="guide" aria-labelledby="guide-heading" class="rounded-lg border p-4" :class="guide.all_done?'border-green-200 bg-green-50':'border-primary-200 bg-primary-50'">
    <div class="flex flex-wrap items-center gap-2"><h3 id="guide-heading" class="text-sm font-semibold text-gray-800">いまやること</h3><span v-if="guide.step" class="rounded-full bg-primary-600 px-2 py-0.5 text-xs font-semibold text-white">STEP {{guide.step}}</span><span v-if="guide.step&&guide.deadline" class="rounded-full border px-2 py-0.5 text-xs" :class="urgencyClass(guide.urgency)">期限 {{guide.deadline.slice(5).replace('-','/')}}<template v-if="guide.days_left!=null">・{{daysLabel(guide.days_left)}}</template></span></div>
    <p class="mt-2 text-base font-semibold text-gray-900">{{guide.message}}</p>
    <p v-if="guide.reason" class="mt-1 text-sm text-amber-800">先に必要なこと：{{guide.reason}}</p>
    <p v-else-if="guide.waiting" class="mt-1 text-sm text-gray-700">相手事業所から書類が届いたら記録します。</p>
    <p v-if="guide.phase==='step'&&guide.remaining>1" class="mt-1 text-xs text-gray-600">このステップの残り {{guide.remaining}}件</p>
    <button v-if="guide.phase==='step'&&guide.step&&open!==guide.step" type="button" class="mt-3 rounded bg-primary-600 px-4 py-2 text-sm text-white" @click="openGuideStep">この作業を開く</button>
   </section>
   <div class="grid gap-2 sm:grid-cols-5"><button v-for="step in workflow.steps" :key="step.number" type="button" class="rounded-lg border p-3 text-left" :class="open===step.number?'border-primary-500 bg-primary-50':'border-gray-200 bg-white'" @click="open=step.number;filter='all'"><span class="block text-xs text-gray-600">STEP {{step.number}}<span v-if="step.deadline" class="ml-2" :class="step.overdue?'text-red-700':''">{{step.deadline.slice(5).replace('-','/')}}まで</span><span v-if="guide?.deadlines?.[step.number]?.urgency" class="ml-1 rounded px-1" :class="urgencyClass(guide.deadlines[step.number].urgency)">{{daysLabel(guide.deadlines[step.number].days_left)}}</span><span v-else class="ml-2">事業所の請求日程</span></span><strong class="mt-1 block text-sm">{{step.title}}</strong><span class="mt-2 block text-xs" :class="step.status==='complete'?'text-green-700':'text-gray-700'">{{status[step.status]}}<span v-if="step.total">・{{step.done}}／{{step.total}}件</span></span></button></div>
   <div v-if="!workflow.period_id&&workflow.steps[0].status==='complete'" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-primary-200 bg-primary-50 p-4"><p class="text-sm">実績確認が済みました。次に請求の下書きを計算します。</p><button type="button" class="rounded bg-primary-600 px-4 py-2 text-sm text-white" @click="calculate">月次請求を計算する</button></div>
   <section class="rounded-lg border bg-white p-4 sm:p-5">
    <div class="flex flex-wrap items-center justify-between gap-3"><h3 class="text-lg font-semibold">STEP {{selected.number}}．{{selected.title}}</h3><span v-if="selected.overdue" class="text-sm text-red-700">未完了の作業が期限を過ぎています</span></div>
    <template v-if="selected.number===1">
     <p class="mt-2 text-sm text-gray-600">実績 {{workflow.actual_records}}件 ／ 要確認 {{workflow.actual_issues.length}}件。エラーの有無に加え、担当者が当月の実績を確認して締めます。</p>
     <div class="mt-3 flex flex-wrap gap-4 text-sm"><Link :href="route('usage-records.index',{date:workflow.actual_issues[0]?.date||workflow.month+'-01'})" class="text-primary-700 underline">出欠・利用実績を確認</Link><Link :href="route('billing.daily-records.index',{month:workflow.month})" class="text-primary-700 underline">計算済みの実績記録票</Link></div>
     <ul v-if="workflow.actual_issues.length" class="mt-3 max-h-64 overflow-y-auto text-sm"><li v-for="(issue,i) in workflow.actual_issues" :key="i" class="border-b py-2"><Link :href="route('usage-records.index',{date:issue.date})" class="text-primary-700 underline">{{issue.date}} ／ {{workflow.roles.find(r=>r.child_id===issue.child_id)?.name||'児童ID '+issue.child_id}}</Link><span class="ml-2">{{issue.message}}</span></li></ul>
    </template>
    <template v-if="[2,3].includes(selected.number)">
     <p class="mt-2 text-sm text-gray-600">児童ごとの管理役割に合わせ、相手事業所との書類のやり取りを記録します。作成・印刷だけでは送付済みになりません。</p>
     <details class="mt-3 rounded border p-3" :open="workflow.roles.some(r=>r.role==='unknown')"><summary class="cursor-pointer text-sm font-medium">児童ごとの管理役割を確認</summary><div class="mt-3 space-y-3"><div v-for="row in workflow.roles" :key="row.child_id" class="rounded border p-3"><div class="flex flex-wrap items-center justify-between gap-2"><span class="text-sm font-semibold">{{row.name}}</span><span class="text-xs text-gray-600">{{labelRole(row.role)}}</span></div><div v-if="row.role!=='none'&&row.certificate_id" class="mt-2 flex flex-wrap items-end gap-3"><label class="text-xs">管理する事業所<select :value="roles[row.child_id]?.role||row.role" class="mt-1 block rounded border-gray-300 text-sm" @change="roles[row.child_id]={...(roles[row.child_id]||{}),role:$event.target.value}"><option value="unknown" disabled>選択してください</option><option value="self">自事業所</option><option value="other">他事業所</option></select></label><label v-if="(roles[row.child_id]?.role||row.role)==='other'" class="text-xs">管理事業所<select :value="roles[row.child_id]?.manager_id||row.manager_id||''" class="mt-1 block max-w-full rounded border-gray-300 text-sm" @change="roles[row.child_id]={...(roles[row.child_id]||{}),manager_id:Number($event.target.value)}"><option value="" disabled>選択してください</option><option v-for="facility in workflow.external_facilities" :key="facility.id" :value="facility.id">{{facility.name}}（{{facility.facility_number||'番号未登録'}}）</option></select></label><button type="button" class="rounded border px-3 py-2 text-sm text-primary-700" @click="saveRole(row)">管理役割を保存</button></div><Link :href="route('children.show',row.child_id)" class="mt-2 inline-block text-xs text-primary-700 underline">受給者証・併用先を確認</Link></div><Link :href="route('external-facilities.index')" class="text-sm text-primary-700 underline">他社事業所・事業所番号の登録</Link></div></details>
     <div class="mt-3 flex flex-wrap gap-3 text-sm"><button type="button" class="rounded border px-3 py-1" :class="filter==='all'?'bg-primary-50':''" @click="filter='all'">すべて</button><button type="button" class="rounded border px-3 py-1" @click="filter='self'">自事業所で管理</button><button type="button" class="rounded border px-3 py-1" @click="filter='other'">他事業所が管理</button></div>
     <div class="mt-3 flex flex-wrap gap-4 text-sm"><Link :href="links.caps" class="text-primary-700 underline">上限管理の明細・書類出力</Link></div>
     <div v-if="selected.number===3" class="mt-3 flex flex-wrap gap-2"><button v-for="row in workflow.roles.filter(r=>r.role==='self')" :key="row.child_id" type="button" class="rounded border px-3 py-2 text-sm text-primary-700" @click="calculateCap(row.child_id)">{{row.name}}の上限管理を計算</button></div>
    </template>
    <template v-if="selected.number===4"><p class="mt-2 text-sm text-gray-600">提出用データを作成 → 外部の電子請求受付システムで送信 → 送信済みと受付結果を記録します。</p><Link :href="links.details" class="mt-3 inline-block rounded bg-primary-600 px-4 py-2 text-sm text-white">国保連への提出準備・送信記録</Link><p v-if="workflow.billing_error" class="mt-2 text-sm text-red-700">{{workflow.billing_error}}</p></template>
    <template v-if="selected.number===5"><p class="mt-2 text-sm text-gray-600">負担額を確定して請求書を作成・配布します。国保連からの入金待ちとは分けて管理します。</p><div class="mt-3 flex flex-wrap gap-4 text-sm"><Link :href="links.invoices" class="text-primary-700 underline">請求書の作成・保護者の入金記録</Link><Link :href="links.print" class="text-primary-700 underline">請求書をまとめて印刷</Link></div><p class="mt-2 text-sm">保護者からの入金待ち：{{workflow.later.unpaid}}件</p></template>
    <div class="mt-4 space-y-3"><BillingWorkflowTask v-for="task in tasks" :key="task.key+'-'+task.token+'-'+workflow.revision" :task="task" :month="workflow.month" :revision="workflow.revision" /><p v-if="!tasks.length" class="text-sm text-gray-600">この区分の対象作業はありません。</p></div>
   </section>
   <details class="rounded-lg border bg-white p-4"><summary class="cursor-pointer font-semibold">後日の入金・代理受領通知</summary><p class="mt-2 text-sm text-gray-600">支払決定と実際の入金を区別して記録します。代理受領通知は入金確認後に発行・配布します。</p><div class="mt-3 flex flex-wrap gap-4 text-sm"><Link :href="links.details+'#payment-decision'" class="text-primary-700 underline">支払決定額・日付を記録</Link><Link v-if="workflow.later.grant.done" :href="links.print" class="text-primary-700 underline">代理受領通知書をまとめて印刷</Link></div><div class="mt-3 space-y-3"><BillingWorkflowTask :task="workflow.later.grant" :month="workflow.month" :revision="workflow.revision" /><template v-if="workflow.later.grant.done"><BillingWorkflowTask v-for="task in workflow.later.proxy" :key="task.key+'-'+task.token+'-'+workflow.revision" :task="task" :month="workflow.month" :revision="workflow.revision" /></template></div></details>
  </div></div>
 </BreezeAuthenticatedLayout>
</template>
