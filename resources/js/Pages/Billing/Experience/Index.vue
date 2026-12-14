<script setup>
// Billing tutorial: ordered checklist with concrete steps per scenario. Copy lives in BillingPractice (PHP).
// The checklist is the user's own setting; no scores, ranks, rates or comparisons are shown (handoff phase 6-2).
import {billingText} from '@/billing/text'
import Layout from '@/Layouts/Authenticated.vue'
import {returnContext} from '@/billing/boardVisit'
import {Head,Link,router,usePage} from '@inertiajs/vue3'
import {computed, nextTick, onMounted, ref, watch} from 'vue'
const props=defineProps({experience:Object,guide:Object,openScenario:String,decisions:Object})
const t=(key,values={})=>billingText(props.guide,key,values)
const page=usePage()
const origin=returnContext(page)
const requestedMonth=new URL(page.url,'https://local.invalid').searchParams.get('month')
const month=origin?.month || (/^\d{4}-(0[1-9]|1[0-2])$/.test(requestedMonth)?requestedMonth:undefined)
const busy=ref(null)
const saveError=ref(false)
const answers=ref({})
const nextScenario=computed(()=>props.experience.practice.find(scenario=>!scenario.checked))
const openScenario=key=>{
 const el=document.getElementById('scenario-'+key)
 if(!el)return
 el.open=true
 el.querySelector('summary').focus({preventScroll:true})
 el.closest('li').scrollIntoView({block:'start'})
}
const revealLinkedScenario=()=>{if(props.openScenario)nextTick(()=>openScenario(props.openScenario))}
onMounted(revealLinkedScenario)
watch(()=>props.openScenario,revealLinkedScenario)
function check(scenario,event){
 const checked=event.target.checked
 if(busy.value){event.target.checked=scenario.checked;return}
 saveError.value=false
 busy.value=scenario.key
 router.patch(route('billing.experience.check'),{scenario:scenario.key,checked},{
  preserveScroll:true,
  preserveState:true,
  onError:()=>{saveError.value=true;event.target.checked=scenario.checked},
  onFinish:()=>busy.value=null,
 })
}
</script>

<template>
 <Head :title="t('page_title')" />
 <Layout>
  <template #header>
   <div class="flex flex-wrap items-center justify-between gap-2">
    <div class="flex flex-wrap items-center gap-2">
     <span class="rounded bg-emerald-800 px-3 py-1 text-sm font-semibold text-white" data-testid="practice-mode">{{t('practice_mode')}}</span>
     <h1>{{t('page_title')}}</h1>
    </div>
    <Link :href="route('billing.workflow.index',{month,child_id:origin?.focus||undefined})" data-testid="practice-back" class="billing-secondary">{{t('practice_back')}}</Link>
   </div>
  </template>
  <div class="mx-auto max-w-4xl space-y-5 px-4 py-5 sm:px-6">
   <section class="space-y-2 text-sm">
    <p>{{t('practice_scope')}}</p>
    <p data-testid="experience-private-note" class="text-slate-600">{{t('private_note')}}</p>
    <details><summary class="cursor-pointer py-2 text-slate-700">{{t('practice_help')}}</summary>
     <p>{{t('page_lead')}}</p>
     <p class="mt-2">{{t('environment_note')}}</p>
     <p class="mt-2">{{t('checklist_lead')}}</p>
    </details>
   </section>
   <section data-testid="practice-order">
    <div class="flex flex-wrap items-center justify-between gap-3">
     <h2>{{t('checklist_title')}}</h2>
     <a v-if="nextScenario" :href="'#scenario-'+nextScenario.key" class="inline-flex items-center bg-blue-700 px-4 py-2 text-sm text-white" @click.prevent="openScenario(nextScenario.key)">{{t('resume_scenario')}} ／ {{nextScenario.title}}</a>
    </div>
    <p v-if="saveError" role="alert" class="my-3 text-red-800">{{t('practice_save_error')}}</p>
    <p v-if="experience.all_checked" data-testid="practice-all-checked" class="mt-4 text-emerald-900">{{t('all_checked')}}</p>
    <ol class="mt-4 divide-y border-y text-sm">
     <li v-for="(scenario,index) in experience.practice" :key="scenario.key" :data-checklist="scenario.key" :class="{'lesson-next':nextScenario?.key===scenario.key}" class="relative py-2 pl-3">
      <div class="lesson-row">
       <span class="tabular-nums text-slate-600">{{index+1}}.</span>
       <a :href="'#scenario-'+scenario.key" class="lesson-title" @click.prevent="openScenario(scenario.key)">{{scenario.title}}</a>
       <label class="flex min-h-[44px] cursor-pointer items-center gap-2 text-slate-700">
        <input :id="'check-'+scenario.key" type="checkbox" class="h-5 w-5 shrink-0 rounded border-slate-400" :checked="scenario.checked" :disabled="!!busy && busy!==scenario.key" :aria-label="scenario.title+' '+t('check_label')" @change="check(scenario,$event)" />
        {{t('check_label')}}
       </label>
      </div>
      <details :id="'scenario-'+scenario.key" :data-scenario="scenario.key" class="lesson">
       <summary class="cursor-pointer text-blue-800"><span>{{t('open_steps')}}</span><span>{{t('practice_close')}}</span></summary>
     <dl class="mt-4 space-y-4 text-sm">
      <div><dt class="font-semibold">{{t('goal')}}</dt><dd class="mt-1">{{scenario.goal}}</dd></div>
      <div class="grid gap-3 sm:grid-cols-3">
       <div><dt class="font-semibold">{{t('timing')}}</dt><dd class="mt-1">{{scenario.timing}}</dd></div>
       <div><dt class="font-semibold">{{t('practice_child')}}</dt><dd class="mt-1">{{scenario.child}}</dd></div>
       <div><dt class="font-semibold">{{t('practice_month')}}</dt><dd class="mt-1">{{scenario.month==='previous'?t('month_previous'):t('month_practice')}}</dd></div>
      </div>
      <div><dt class="font-semibold">{{t('situation')}}</dt><dd class="mt-1"><ul class="list-disc space-y-1 pl-5"><li v-for="line in scenario.situation" :key="line">{{line}}</li></ul></dd></div>
      <details v-if="decisions[scenario.key]" class="rounded-md border border-slate-200 p-3" data-testid="practice-decision">
       <summary class="cursor-pointer font-medium text-blue-800">{{t('try_judgment')}}</summary>
       <fieldset class="mt-3 space-y-2">
        <legend class="mb-2 font-medium">{{decisions[scenario.key].question}}</legend>
        <div class="flex flex-wrap gap-2">
         <button v-for="(choice, index) in decisions[scenario.key].choices" :key="choice" type="button"
          class="rounded-md border px-3 py-2 text-left hover:bg-slate-100 focus-visible:outline focus-visible:outline-2" :class="answers[scenario.key] === index ? 'border-blue-700 bg-blue-50 font-semibold' : 'border-slate-300'"
          :aria-pressed="answers[scenario.key] === index" @click="answers[scenario.key] = index">{{choice}}</button>
        </div>
        <p class="text-sm text-slate-700" role="status">
         <template v-if="answers[scenario.key] === decisions[scenario.key].correct">{{decisions[scenario.key].feedback}}</template>
         <template v-else-if="answers[scenario.key] !== undefined">{{t('try_again')}}</template>
        </p>
       </fieldset>
      </details>
      <div data-testid="scenario-steps" class="border-l-2 border-blue-600 pl-4"><dt class="font-semibold text-blue-900">{{t('steps')}}</dt><dd class="mt-2"><ol class="list-decimal space-y-2 pl-5"><li v-for="line in scenario.steps" :key="line">{{line}}</li></ol></dd></div>
      <div><dt class="font-semibold">{{t('done')}}</dt><dd class="mt-1">{{scenario.done}}</dd></div>
      <div><dt class="font-semibold">{{t('hints')}}</dt><dd class="mt-1"><ul class="list-disc space-y-1 pl-5"><li v-for="line in scenario.hints" :key="line">{{line}}</li></ul></dd></div>
      <div><dt class="font-semibold">{{t('reflection')}}</dt><dd class="mt-1"><ul class="list-disc space-y-1 pl-5"><li v-for="line in scenario.reflection" :key="line">{{line}}</li></ul></dd></div>
     </dl>
     <p v-if="scenario.practiced" class="mt-4 text-xs text-emerald-700">{{t('practiced_note')}}</p>
     <div class="mt-3 flex flex-wrap items-center justify-between gap-2">
      <label class="flex min-h-[44px] cursor-pointer items-center gap-3"><input type="checkbox" class="h-5 w-5 rounded border-slate-400" :checked="scenario.checked" :disabled="!!busy && busy!==scenario.key" @change="check(scenario,$event)" />{{t('check_label')}}</label>
      <button v-if="scenario.checked && nextScenario" class="bg-blue-700 px-4 py-2 text-white" @click="openScenario(nextScenario.key)">{{t('practice_next')}} ／ {{nextScenario.title}}</button>
     </div>
    </details>
   </li>
  </ol>
 </section>

   <section v-if="experience.experienced.length" data-testid="experience-done" class="py-3">
    <h2 class="font-semibold">{{t('experienced_title')}}</h2>
    <p class="mt-1 text-sm text-slate-600">{{t('experienced_lead')}}</p>
    <ul class="mt-3 space-y-2 text-sm">
     <li v-for="item in experience.experienced" :key="item.scene" :data-scene="item.scene" class="flex flex-wrap justify-between gap-2 border-b border-slate-100 pb-2"><span>{{item.title}}</span><span class="text-slate-600">{{t('times',{count:item.count})}}</span></li>
    </ul>
   </section>
  </div>
 </Layout>
</template>

<style scoped>
.lesson-next {box-shadow:inset 3px 0 var(--bill-action); background:#f6f9ff}
.lesson-row {display:grid;grid-template-columns:2rem 1fr auto;align-items:center;padding-right:8rem}
.lesson-title {display:flex;align-items:center;min-height:44px;color:var(--bill-ink);font-weight:600}
.lesson {padding-inline:2rem;scroll-margin-top:9rem}
.lesson > summary {position:absolute;top:.5rem;right:.75rem;padding-block:.7rem;min-height:44px}
.lesson[open] > summary span:first-child,.lesson:not([open]) > summary span:last-child {display:none}
.lesson[open] {padding-bottom:1rem}
[data-checklist] {scroll-margin-top:8rem}
@media(max-width:639px){
 .lesson-row {grid-template-columns:1.5rem 1fr;padding-right:0}
 .lesson-row label {grid-column:2;padding-right:0}
 .lesson {padding-inline:0 .5rem}
 .lesson-title {padding-right:6rem}
 .lesson > summary {right:.25rem}
 [data-checklist] {scroll-margin-top:1rem}
}
</style>
