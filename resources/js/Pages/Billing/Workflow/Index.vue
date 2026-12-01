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
const tasks=computed(()=>selected.value.tasks.filter(t=>t.action!=='setup'&&(filter.value==='all'||t.role===filter.value)&&(selected.value.number!==1||t.can_record||t.done||t.stale)))
const reasons=computed(()=>[...new Set(selected.value.tasks.filter(t=>(filter.value==='all'||t.role===filter.value)&&!t.done&&t.reason).map(t=>t.reason))].filter(reason=>selected.value.number!==1||!props.workflow.actual_issues.length))
const issueChildName=id=>{
 const name=props.workflow.roles.find(row=>row.child_id===id)?.name
 return name?(props.workflow.roles.filter(row=>row.name===name).length>1?`${name}（児童ID ${id}）`:name):'児童ID '+id
}
const issueGroups=computed(()=>{
 const groups=new Map()
 for(const issue of props.workflow.actual_issues){
  const key=JSON.stringify([issue.date,issue.message]);if(!groups.has(key))groups.set(key,{date:issue.date,message:issue.message,children:new Map()})
  groups.get(key).children.set(issue.child_id,{id:issue.child_id,name:issueChildName(issue.child_id)})
 }
 return [...groups.values()].map(group=>({...group,children:[...group.children.values()]}))
})
const issueChildren=computed(()=>new Set(props.workflow.actual_issues.map(issue=>issue.child_id)).size)
const unknownRoles=computed(()=>props.workflow.roles.filter(row=>row.role==='unknown').length)
const laterOpen=ref(false)
const showLater=()=>{laterOpen.value=true;requestAnimationFrame(()=>document.getElementById('later-work')?.scrollIntoView({behavior:'smooth',block:'start'}))}
const status={complete:'完了',not_required:'対象なし',blocked:'準備・確認が必要',waiting:'受領待ちあり',active:'作業中'}
const formatted=month=>`${Number(month.slice(0,4))}年${Number(month.slice(5,7))}月`
const changeMonth=()=>router.get(route('billing.workflow.index'),{month:month.value},{preserveState:false})
const links=computed(()=>({billing:route('billing.index',{month:props.workflow.month}),caps:route('billing.cap-management.index',{month:props.workflow.month}),invoices:route('billing.invoices.index',{month:props.workflow.month}),print:route('billing.guardian-print.index',{month:props.workflow.month}),details:props.workflow.period_id?route('billing.show',props.workflow.period_id):route('billing.index',{month:props.workflow.month})}))
const labelRole=role=>({self:'自事業所で管理',other:'他事業所が管理',none:'上限管理対象外',unknown:'管理役割を確認'})[role]
function saveRole(row){
 const value=roles[row.child_id]||{};const data={role:value.role||row.role};if(data.role==='other')data.manager_id=Number(value.manager_id||row.manager_id||0)
 router.post(route('billing.workflow.record'),{month:props.workflow.month,key:'role:'+row.child_id,token:row.token,revision:props.workflow.revision,confirmed:true,data},{preserveScroll:true})
}
const calculate=()=>{if(confirm(`${formatted(props.workflow.month)}利用分を計算します。既存の下書きは実績・設定から再計算されます（手動調整を含む）。請求書・入金記録との関連は保持します。続けますか？`))router.post(route('billing.calculate'),{year_month:props.workflow.month,return_to_workflow:true})}
const daysLabel=d=>d==null?'':d<0?`${-d}日超過`:d===0?'今日まで':`あと${d}日`
const urgencyClass=u=>u==='overdue'?'bg-red-100 text-red-800':u==='soon'?'bg-amber-100 text-amber-900':'bg-white text-gray-700'
const openGuideStep=()=>{if(props.guide?.step){open.value=props.guide.step;filter.value='all'}}
const calculateCap=child=>router.post(route('billing.workflow.calculate-cap'),{month:props.workflow.month,child_id:child},{preserveScroll:true})
</script>
<template>
 <Head title="請求業務" />
 <BreezeAuthenticatedLayout>
  <template #header><div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-xl font-semibold">請求業務</h2><p class="mt-1 text-sm text-gray-600">{{formatted(workflow.month)}}利用分 ／ {{formatted(workflow.claim_month)}}請求</p></div><div class="flex flex-wrap items-center gap-3"><Link :href="links.billing" class="rounded border bg-white px-3 py-2 text-sm text-primary-700">月次請求一覧・計算</Link><label class="text-sm">利用月<input v-model="month" type="month" class="ml-2 rounded border-gray-300" @change="changeMonth" /></label></div></div></template>
  <div class="py-6"><div class="mx-auto max-w-6xl space-y-4 px-4 sm:px-6">
   <FlashMessage v-if="!['error','danger'].includes(page.props.flash?.status)" />
   <template v-for="(error,key) in page.props.errors" :key="key"><p v-if="key!=='billing'" role="alert" class="rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800">{{error}}</p></template>
   <p v-if="['error','danger'].includes(page.props.flash?.status)" role="alert" class="rounded border border-red-300 bg-red-50 p-3 text-sm text-red-800">{{page.props.flash.message}}</p>
   <div v-if="guide?.phase==='step'&&open!==guide.step" class="flex items-center justify-between gap-3 text-sm"><span class="text-gray-600">現在の作業：STEP {{guide.step}}</span><button type="button" class="text-primary-700 underline" @click="openGuideStep">現在の作業を開く</button></div>
   <p v-if="guide?.all_done" class="text-sm text-green-700">{{guide.message}}</p>
   <button v-else-if="guide?.phase==='later'" type="button" class="text-sm text-primary-700 underline" @click="showLater">次の作業：国保連からの入金・代理受領通知を開く</button>
   <nav aria-label="請求業務のステップ" class="grid grid-cols-2 gap-2 sm:grid-cols-5"><button v-for="step in workflow.steps" :key="step.number" type="button" :aria-current="open===step.number?'step':undefined" class="rounded-lg border p-3 text-left" :class="open===step.number?'border-primary-500 bg-primary-50':'border-gray-200 bg-white'" @click="open=step.number;filter='all'"><span class="block text-xs text-gray-600">STEP {{step.number}}</span><strong class="mt-1 block text-sm">{{step.title}}</strong><span class="mt-2 block text-xs" :class="step.status==='complete'?'text-green-700':'text-gray-700'">{{status[step.status]}}<span v-if="step.total">・{{step.done}}／{{step.total}}件</span></span></button></nav>
   <div v-if="!workflow.period_id&&workflow.steps[0].status==='complete'" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-primary-200 bg-primary-50 p-4"><p class="text-sm">実績確認が済みました。次に請求の下書きを計算します。</p><button type="button" class="rounded bg-primary-600 px-4 py-2 text-sm text-white" @click="calculate">月次請求を計算する</button></div>
   <section class="rounded-lg border bg-white p-4 sm:p-5">
    <div class="flex flex-wrap items-center justify-between gap-3"><div><span v-if="guide?.phase==='step'&&guide.step===selected.number" class="mb-2 inline-block rounded-full bg-primary-600 px-2 py-0.5 text-xs font-semibold text-white">いまやること</span><h3 class="text-lg font-semibold">STEP {{selected.number}}．{{selected.title}}</h3></div><span v-if="guide?.deadlines?.[selected.number]" class="rounded-full px-2 py-1 text-xs" :class="urgencyClass(guide.deadlines[selected.number].urgency)">期限 {{selected.deadline.slice(5).replace('-','/')}}・{{daysLabel(guide.deadlines[selected.number].days_left)}}</span></div>
    <p v-for="reason in reasons" :key="reason" class="mt-3 text-sm text-amber-800">{{reason}}</p>
    <template v-if="selected.number===1">
     <div class="mt-3 flex flex-wrap items-center justify-between gap-3"><p class="text-sm text-gray-600">実績 {{workflow.actual_records}}件 ／ 確認事項 {{workflow.actual_issues.length}}件<span v-if="issueChildren">（対象 {{issueChildren}}名）</span></p><Link :href="route('billing.daily-records.index',{month:workflow.month})" class="inline-block rounded bg-primary-600 px-4 py-2 text-sm text-white">月別の利用実績・請求確認</Link></div>
     <div v-if="issueGroups.length" class="mt-4 max-h-72 space-y-3 overflow-y-auto" aria-label="要確認の実績"><section v-for="group in issueGroups" :key="group.date+group.message" class="rounded border border-amber-200 bg-amber-50 p-3"><p class="text-sm"><Link :href="route('usage-records.index',{date:group.date})" class="font-medium text-primary-700 underline">{{group.date}}</Link><span class="ml-2">{{group.children.length}}名：<span>{{group.message}}</span></span></p><ul class="mt-2 flex flex-wrap gap-x-4 gap-y-2 text-sm"><li v-for="child in group.children" :key="child.id"><Link :href="route('usage-records.index',{date:group.date})" class="text-primary-700 underline">{{child.name}}</Link></li></ul></section></div>
    </template>
    <template v-if="[2,3].includes(selected.number)">
     <p class="mt-2 text-sm text-gray-600">下の児童・相手事業所ごとに記録します。印刷しただけでは送付済みになりません。</p>
     <details id="manager-roles" class="mt-3 scroll-mt-6 rounded border p-3" :open="unknownRoles>0"><summary class="cursor-pointer text-sm font-medium">上限管理をする事業所を確認<span v-if="unknownRoles" class="ml-2 text-amber-800">要設定 {{unknownRoles}}名</span></summary><div class="mt-3 space-y-3"><div v-for="row in workflow.roles.filter(row=>row.role!=='none')" :key="row.child_id" class="rounded border p-3"><div class="flex flex-wrap items-center justify-between gap-2"><span class="text-sm font-semibold">{{row.name}}</span><span class="text-xs text-gray-600">{{labelRole(row.role)}}</span></div><div v-if="row.role!=='none'&&row.certificate_id" class="mt-2 flex flex-wrap items-end gap-3"><label class="text-xs">管理する事業所<select aria-label="管理する事業所" :value="roles[row.child_id]?.role||row.role" class="mt-1 block rounded border-gray-300 text-sm" @change="roles[row.child_id]={...(roles[row.child_id]||{}),role:$event.target.value}"><option value="unknown" disabled>選択してください</option><option value="self">自事業所</option><option value="other">他事業所</option></select></label><label v-if="(roles[row.child_id]?.role||row.role)==='other'" class="text-xs">管理事業所<select aria-label="管理事業所" :value="roles[row.child_id]?.manager_id||row.manager_id||''" class="mt-1 block max-w-full rounded border-gray-300 text-sm" @change="roles[row.child_id]={...(roles[row.child_id]||{}),manager_id:Number($event.target.value)}"><option value="" disabled>選択してください</option><option v-for="facility in workflow.external_facilities" :key="facility.id" :value="facility.id">{{facility.name}}（{{facility.facility_number||'番号未登録'}}）</option></select></label><button type="button" class="rounded border px-3 py-2 text-sm text-primary-700" @click="saveRole(row)">管理事業所を保存</button></div><Link :href="route('children.show',row.child_id)" class="mt-2 inline-block text-xs text-primary-700 underline">受給者証・併用先を確認</Link></div><p v-if="workflow.roles.some(row=>row.role==='none')" class="text-xs text-gray-600">上限管理対象外：{{workflow.roles.filter(row=>row.role==='none').length}}名（管理事業所の設定は不要です）</p><Link :href="route('external-facilities.index')" class="text-sm text-primary-700 underline">併用先事業所・事業所番号を登録</Link></div></details>
     <p v-if="selected.number===2" class="mt-3 text-sm text-gray-600">自事業所が管理：一覧表を受け取り、金額を入力。 他事業所が管理：一覧表を出力・送付し、送付済みを記録。</p>
     <div role="group" aria-label="上限管理の担当で絞り込み" class="mt-3 flex flex-wrap gap-3 text-sm"><button type="button" :aria-pressed="filter==='all'" class="rounded border px-3 py-1" :class="filter==='all'?'border-primary-500 bg-primary-50':''" @click="filter='all'">すべて</button><button type="button" :aria-pressed="filter==='self'" class="rounded border px-3 py-1" :class="filter==='self'?'border-primary-500 bg-primary-50':''" @click="filter='self'">自事業所で管理</button><button type="button" :aria-pressed="filter==='other'" class="rounded border px-3 py-1" :class="filter==='other'?'border-primary-500 bg-primary-50':''" @click="filter='other'">他事業所が管理</button></div>
     <div class="mt-3 flex flex-wrap gap-4 text-sm"><Link :href="links.caps" class="text-primary-700 underline">上限管理の明細・書類出力</Link></div>
     <div v-if="selected.number===3" class="mt-3 flex flex-wrap gap-2"><button v-for="row in workflow.roles.filter(r=>r.role==='self')" :key="row.child_id" type="button" class="rounded border px-3 py-2 text-sm text-primary-700" @click="calculateCap(row.child_id)">{{row.name}}の上限管理を計算</button></div>
    </template>
    <template v-if="selected.number===4"><p class="mt-2 text-sm text-gray-600">提出用データを作成 → 外部の電子請求受付システムで送信 → 送信済みと受付結果を記録します。</p><Link :href="links.details" class="mt-3 inline-block rounded bg-primary-600 px-4 py-2 text-sm text-white">国保連への提出準備・送信記録</Link></template>
    <template v-if="selected.number===5"><p class="mt-2 text-sm text-gray-600">負担額を確定して請求書を作成・配布します。国保連からの入金待ちとは分けて管理します。</p><div class="mt-3 flex flex-wrap gap-4 text-sm"><Link :href="links.invoices" class="text-primary-700 underline">請求書の作成・保護者の入金記録</Link><Link :href="links.print" class="text-primary-700 underline">保護者へ渡す資料をまとめて印刷</Link></div><p class="mt-2 text-sm">保護者からの入金待ち：{{workflow.later.unpaid}}件</p></template>
    <div v-if="tasks.length||selected.number!==1" class="mt-4 space-y-3"><BillingWorkflowTask v-for="task in tasks" :key="task.key+'-'+task.token+'-'+workflow.revision" :task="task" :month="workflow.month" :revision="workflow.revision" :compact="selected.number===1" :initial-open="task.key===tasks.find(row=>row.can_record&&!row.done)?.key" :calculation="workflow.roles.find(row=>row.child_id===task.child_id)?.calculation" hide-reason /><p v-if="!tasks.length" class="text-sm text-gray-600">{{unknownRoles&&[2,3].includes(selected.number)?'管理事業所を設定すると、相手先ごとの記録欄が表示されます。':'この区分の対象作業はありません。'}}</p></div>
   </section>
   <details id="later-work" :open="laterOpen" class="rounded-lg border bg-white p-4" @toggle="laterOpen=$event.target.open"><summary class="cursor-pointer font-semibold">国保連からの入金・代理受領通知<span class="ml-2 text-xs font-normal text-gray-500">請求提出後の作業</span></summary><p class="mt-3 text-sm text-gray-600">国保連からの入金を確認した後、受け取った給付費を保護者へ知らせる通知書を渡します。STEP 5の保護者への利用料請求とは別の作業です。</p><div class="mt-3 flex flex-wrap gap-4 text-sm"><Link :href="links.details+'#payment-decision'" class="text-primary-700 underline">支払決定額・日付を記録</Link><Link v-if="workflow.later.grant.done" :href="links.print" class="text-primary-700 underline">代理受領通知書をまとめて印刷</Link></div><div class="mt-3 space-y-3"><BillingWorkflowTask :task="workflow.later.grant" initial-open :month="workflow.month" :revision="workflow.revision" /><template v-if="workflow.later.grant.done"><BillingWorkflowTask v-for="task in workflow.later.proxy" :key="task.key+'-'+task.token+'-'+workflow.revision" :task="task" :month="workflow.month" :revision="workflow.revision" /></template></div></details>
  </div></div>
 </BreezeAuthenticatedLayout>
</template>
