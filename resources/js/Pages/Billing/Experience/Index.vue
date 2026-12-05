<script setup>
// Personal billing experience and practice scenarios. Copy lives in BillingPractice (PHP).
// No scores, ranks, rates or comparisons are shown here by design (handoff phase 6-2).
import {billingText} from '@/billing/text'
import Layout from '@/Layouts/Authenticated.vue'
import {Head,Link} from '@inertiajs/vue3'
const props=defineProps({experience:Object,guide:Object})
const t=(key,values={})=>billingText(props.guide,key,values)
const openScenario=key=>{const el=document.getElementById('scenario-'+key);if(el)el.open=true}
</script>

<template>
 <Head :title="t('page_title')" />
 <Layout>
  <template #header><div class="flex flex-wrap items-center justify-between gap-3"><h1 class="text-xl font-bold">{{t('page_title')}}</h1><Link :href="route('billing.workflow.index')" class="text-sm text-blue-800 underline">{{t('back_to_board')}}</Link></div></template>
  <div class="mx-auto max-w-4xl space-y-6 px-4 py-6 sm:px-6">
   <section class="rounded-lg border border-slate-200 bg-white p-5">
    <p class="text-sm text-slate-700">{{t('page_lead')}}</p>
    <p data-testid="experience-private-note" class="mt-3 rounded-md bg-slate-50 p-3 text-sm text-slate-700">{{t('private_note')}}</p>
   </section>

   <section data-testid="experience-done" class="rounded-lg border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">{{t('experienced_title')}}</h2>
    <ul v-if="experience.experienced.length" class="mt-3 space-y-2 text-sm">
     <li v-for="item in experience.experienced" :key="item.scene" :data-scene="item.scene" class="flex flex-wrap justify-between gap-2 border-b border-slate-100 pb-2"><span>{{item.title}}</span><span class="text-slate-600">{{t('times',{count:item.count})}}</span></li>
    </ul>
    <p v-else class="mt-3 text-sm text-slate-600">{{t('experienced_empty')}}</p>
   </section>

   <section data-testid="experience-not-yet" class="rounded-lg border border-amber-200 bg-amber-50 p-5">
    <h2 class="font-semibold">{{t('not_yet_title')}}</h2>
    <p class="mt-1 text-sm text-slate-700">{{t('not_yet_lead')}}</p>
    <ul v-if="experience.not_yet.length" class="mt-3 space-y-2 text-sm">
     <li v-for="item in experience.not_yet" :key="item.scene" :data-scene="item.scene" class="flex items-start justify-between gap-3"><span class="min-w-0 flex-1">{{item.title}}</span><a v-if="item.scenario" :href="'#scenario-'+item.scenario" @click="openScenario(item.scenario)" class="shrink-0 text-blue-800 underline">{{t('open_scenario')}}</a></li>
    </ul>
    <p v-else class="mt-3 text-sm">{{t('not_yet_empty')}}</p>
   </section>

   <section class="rounded-lg border border-slate-200 bg-white p-5">
    <h2 class="font-semibold">{{t('practice_title')}}</h2>
    <p class="mt-1 text-sm text-slate-700">{{t('practice_lead')}}</p>
    <div data-testid="practice-order" class="mt-4 rounded-md bg-slate-50 p-4 text-sm"><p class="font-semibold">{{t('order_title')}}</p><p class="mt-1 text-slate-700">{{t('order_lead')}}</p><ol class="mt-2 list-decimal space-y-1 pl-5"><li v-for="scenario in experience.practice" :key="scenario.key"><a :href="'#scenario-'+scenario.key" class="text-blue-800 underline" @click="openScenario(scenario.key)">{{scenario.title}}</a></li></ol></div>
    <div class="mt-4 space-y-3">
     <details v-for="scenario in experience.practice" :id="'scenario-'+scenario.key" :key="scenario.key" :data-scenario="scenario.key" class="rounded-md border border-slate-200 p-4">
      <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-2"><span class="font-semibold">{{scenario.title}}</span><span :class="scenario.practiced?'text-emerald-700':'text-slate-500'" class="text-xs">{{scenario.practiced?t('practice_done'):t('practice_not_yet')}}</span></summary>
      <dl class="mt-3 space-y-3 text-sm">
       <div><dt class="font-semibold">{{t('timing')}}</dt><dd class="mt-1">{{scenario.timing}}</dd></div>
       <div><dt class="font-semibold">{{t('goal')}}</dt><dd class="mt-1">{{scenario.goal}}</dd></div>
       <div><dt class="font-semibold">{{t('practice_child')}}</dt><dd class="mt-1">{{scenario.child}}</dd></div>
       <div><dt class="font-semibold">{{t('practice_month')}}</dt><dd class="mt-1">{{scenario.month==='previous'?t('month_previous'):t('month_practice')}}</dd></div>
       <div><dt class="font-semibold">{{t('situation')}}</dt><dd class="mt-1"><ul class="list-disc space-y-1 pl-5"><li v-for="line in scenario.situation" :key="line">{{line}}</li></ul></dd></div>
       <div><dt class="font-semibold">{{t('hints')}}</dt><dd class="mt-1"><ul class="list-disc space-y-1 pl-5"><li v-for="line in scenario.hints" :key="line">{{line}}</li></ul></dd></div>
       <div><dt class="font-semibold">{{t('done')}}</dt><dd class="mt-1">{{scenario.done}}</dd></div>
       <div><dt class="font-semibold">{{t('reflection')}}</dt><dd class="mt-1"><ul class="list-disc space-y-1 pl-5"><li v-for="line in scenario.reflection" :key="line">{{line}}</li></ul></dd></div>
      </dl>
     </details>
    </div>
   </section>
  </div>
 </Layout>
</template>
