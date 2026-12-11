<script setup>
// Billing tutorial: ordered checklist with concrete steps per scenario. Copy lives in BillingPractice (PHP).
// The checklist is the user's own setting; no scores, ranks, rates or comparisons are shown (handoff phase 6-2).
import {billingText} from '@/billing/text'
import Layout from '@/Layouts/Authenticated.vue'
import {Head,Link,router} from '@inertiajs/vue3'
import {computed, nextTick, onMounted, ref, watch} from 'vue'
const props=defineProps({experience:Object,guide:Object,openScenario:String,decisions:Object})
const t=(key,values={})=>billingText(props.guide,key,values)
const busy=ref(null)
const answers=ref({})
const nextScenario=computed(()=>props.experience.practice.find(scenario=>!scenario.checked))
const openScenario=(key, fromLink=false)=>{
 const el=document.getElementById('scenario-'+key)
 if(!el)return
 el.open=true
 if(fromLink)el.scrollIntoView({block:'start'})
}
const revealLinkedScenario=()=>{if(props.openScenario)nextTick(()=>openScenario(props.openScenario,true))}
onMounted(revealLinkedScenario)
watch(()=>props.openScenario,revealLinkedScenario)
function check(scenario,checked){
 busy.value=scenario.key
 router.patch(route('billing.experience.check'),{scenario:scenario.key,checked},{preserveScroll:true,preserveState:true,onFinish:()=>busy.value=null})
}
</script>

<template>
 <Head :title="t('page_title')" />
 <Layout>
  <template #header><div class="flex flex-wrap items-center justify-between gap-3"><h1 class="text-xl font-bold">{{t('page_title')}}</h1><Link :href="route('billing.workflow.index')" class="text-sm text-blue-800 underline">{{t('back_to_board')}}</Link></div></template>
  <div class="mx-auto max-w-4xl space-y-6 px-4 py-6 sm:px-6">
   <section class="rounded-lg border border-slate-200 bg-white p-5">
    <p class="text-sm text-slate-700">{{t('page_lead')}}</p>
    <p class="mt-3 text-sm text-slate-700">{{t('environment_note')}}</p>
    <p data-testid="experience-private-note" class="mt-3 rounded-md bg-slate-50 p-3 text-sm text-slate-700">{{t('private_note')}}</p>
   </section>

   <section data-testid="practice-order" class="rounded-lg border border-blue-200 bg-white p-5">
    <h2 class="font-semibold">{{t('checklist_title')}}</h2>
    <p class="mt-1 text-sm text-slate-700">{{t('checklist_lead')}}</p>
    <div class="mt-4 flex items-center gap-3 text-sm"><progress class="h-3 min-w-0 flex-1 accent-blue-700" :value="experience.practice.filter(scenario=>scenario.checked).length" :max="experience.practice.length || 1" :aria-label="t('checklist_title')"></progress><span class="font-semibold tabular-nums text-slate-700">{{experience.practice.filter(scenario=>scenario.checked).length}} / {{experience.practice.length}}</span></div>
    <a v-if="nextScenario" :href="'#scenario-'+nextScenario.key" class="mt-4 inline-block rounded-lg bg-blue-700 px-4 py-3 text-sm font-semibold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700" @click="openScenario(nextScenario.key)">{{t('resume_scenario')}} ／ {{nextScenario.title}}</a>
    <ol class="mt-4 space-y-2 text-sm">
     <li v-for="(scenario,index) in experience.practice" :key="scenario.key" :data-checklist="scenario.key" class="flex items-start gap-3">
      <input :id="'check-'+scenario.key" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0 rounded border-slate-400" :checked="scenario.checked" :disabled="busy===scenario.key" :aria-label="scenario.title+' '+t('check_label')" @change="check(scenario,$event.target.checked)" />
      <span class="w-5 shrink-0 text-right tabular-nums text-slate-500">{{index+1}}.</span>
      <a :href="'#scenario-'+scenario.key" class="min-w-0 flex-1 text-blue-800 underline" :class="scenario.checked?'text-slate-500':''" @click="openScenario(scenario.key)">{{scenario.title}}</a>
     </li>
    </ol>
    <p v-if="experience.all_checked" data-testid="practice-all-checked" class="mt-4 rounded-md border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">{{t('all_checked')}}</p>
   </section>

   <div class="space-y-3">
    <details v-for="(scenario,index) in experience.practice" :id="'scenario-'+scenario.key" :key="scenario.key" :data-scenario="scenario.key" class="rounded-lg border border-slate-200 bg-white p-5">
     <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2"><span class="font-semibold">{{index+1}}. {{scenario.title}}</span><span class="text-xs text-blue-800 underline">{{t('open_steps')}}</span></summary>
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
      <div data-testid="scenario-steps" class="rounded-md bg-blue-50 p-4"><dt class="font-semibold text-blue-900">{{t('steps')}}</dt><dd class="mt-2"><ol class="list-decimal space-y-2 pl-5"><li v-for="line in scenario.steps" :key="line">{{line}}</li></ol></dd></div>
      <div><dt class="font-semibold">{{t('done')}}</dt><dd class="mt-1">{{scenario.done}}</dd></div>
      <div><dt class="font-semibold">{{t('hints')}}</dt><dd class="mt-1"><ul class="list-disc space-y-1 pl-5"><li v-for="line in scenario.hints" :key="line">{{line}}</li></ul></dd></div>
      <div><dt class="font-semibold">{{t('reflection')}}</dt><dd class="mt-1"><ul class="list-disc space-y-1 pl-5"><li v-for="line in scenario.reflection" :key="line">{{line}}</li></ul></dd></div>
     </dl>
     <p v-if="scenario.practiced" class="mt-4 text-xs text-emerald-700">{{t('practiced_note')}}</p>
     <label class="mt-4 flex items-center gap-3 rounded-md border border-slate-200 p-3 text-sm font-semibold"><input type="checkbox" class="h-5 w-5 rounded border-slate-400" :checked="scenario.checked" :disabled="busy===scenario.key" @change="check(scenario,$event.target.checked)" />{{t('check_label')}}</label>
    </details>
   </div>

   <section v-if="experience.experienced.length" data-testid="experience-done" class="rounded-lg border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">{{t('experienced_title')}}</h2>
    <p class="mt-1 text-sm text-slate-600">{{t('experienced_lead')}}</p>
    <ul class="mt-3 space-y-2 text-sm">
     <li v-for="item in experience.experienced" :key="item.scene" :data-scene="item.scene" class="flex flex-wrap justify-between gap-2 border-b border-slate-100 pb-2"><span>{{item.title}}</span><span class="text-slate-600">{{t('times',{count:item.count})}}</span></li>
    </ul>
   </section>
  </div>
 </Layout>
</template>
