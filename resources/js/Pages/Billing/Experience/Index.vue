<script setup>
// Billing tutorial: ordered checklist with concrete steps per scenario. Copy lives in BillingPractice (PHP).
// The checklist is the user's own setting; no scores, ranks, rates or comparisons are shown (handoff phase 6-2).
import {columns} from '@/billing/stageSheet.mjs'
import {billingText} from '@/billing/text'
import Lab from '@/Components/BillingPracticeLab.vue'
import {returnContext} from '@/billing/boardVisit'
import {Head,router,usePage} from '@inertiajs/vue3'
import {computed, nextTick, onMounted, ref, watch} from 'vue'
const props=defineProps({experience:Object,flowGuide:Object,guide:Object,openScenario:String,decisions:Object})
const t=(key,values={})=>billingText(props.guide,key,values)
const page=usePage()
const origin=returnContext(page)
const query=new URL(page.url,'https://local.invalid').searchParams
const requestedMonth=query.get('month')
const resumeStage=Object.keys(columns).find(k=>k===query.get('resume_stage'))
const month=origin?.month || (/^\d{4}-(0[1-9]|1[0-2])$/.test(requestedMonth)?requestedMonth:undefined)
const busy=ref(null)
const saveError=ref(false)
const answers=ref({})
const nextScenario=computed(()=>props.experience.practice.find(scenario=>!scenario.checked))
const openScenario=(key,decision=false)=>{
 const el=document.getElementById('scenario-'+key)
 if(!el)return
 el.open=true
 const drill=el.querySelector('[data-testid="practice-decision"]')
 if(drill)drill.open=decision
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
 <Lab @ready="revealLinkedScenario" :guide="flowGuide" :copy="guide" :return-url="route('billing.workflow.index',{month,child_id:origin?.focus||undefined,resume_stage:origin?undefined:resumeStage})">
   <section data-testid="practice-order" class="mt-10 border-t pt-4 text-sm">
    <div class="flex flex-wrap items-center justify-between gap-2">
     <h2>{{t('checklist_title')}}</h2>
     <a v-if="nextScenario" :href="'#scenario-'+nextScenario.key" class="py-2 text-blue-800" @click.prevent="openScenario(nextScenario.key,true)">{{t('resume_scenario')}} ／ {{nextScenario.title}}</a>
    </div>
    <p class="text-slate-600">{{t('reference_note')}}</p>
    <p v-if="saveError" role="alert" class="my-3 text-red-800">{{t('practice_save_error')}}</p>
    <p v-if="experience.all_checked" data-testid="practice-all-checked" class="mt-4 text-emerald-900">{{t('all_checked')}}</p>
    <ol class="mt-4 divide-y border-y text-sm">
     <li v-for="(scenario,index) in experience.practice" :key="scenario.key" :data-checklist="scenario.key">
      <details :id="'scenario-'+scenario.key" :data-scenario="scenario.key" class="pb-1">
       <summary class="cursor-pointer py-2 text-slate-700">
        {{index+1}}. <a :href="'#scenario-'+scenario.key" @click.prevent="openScenario(scenario.key)">{{scenario.title}}</a>
      <label @click.stop class="ml-3 inline-flex min-h-[44px] cursor-pointer items-center gap-3"><input :id="'check-'+scenario.key" :aria-label="scenario.title+' '+t('check_label')" type="checkbox" class="h-5 w-5 rounded border-slate-400" :checked="scenario.checked" :disabled="!!busy && busy!==scenario.key" @change="check(scenario,$event)" />{{t('check_label')}}</label>
       </summary>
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
 </Lab>
</template>
