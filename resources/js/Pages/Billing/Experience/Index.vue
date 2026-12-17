<script setup>
import {columns} from '@/billing/stageSheet.mjs'
import {billingText} from '@/billing/text'
import Lab from '@/Components/BillingPracticeLab.vue'
import {returnContext} from '@/billing/boardVisit'
import {Head,usePage} from '@inertiajs/vue3'

const props=defineProps({experience:Object,flowGuide:Object,guide:Object,openScenario:String,decisions:Object})
const t=key=>billingText(props.guide,key)
const page=usePage()
const origin=returnContext(page)
const query=new URL(page.url,'https://local.invalid').searchParams
const requestedMonth=query.get('month')
const resumeStage=Object.keys(columns).find(k=>k===query.get('resume_stage'))
const month=origin?.month || (/^\d{4}-(0[1-9]|1[0-2])$/.test(requestedMonth)?requestedMonth:undefined)
</script>
<template>
 <Head :title="t('page_title')" />
 <Lab :linked="openScenario" :guide="flowGuide" :copy="guide"
  :return-url="route('billing.workflow.index',{month,child_id:origin?.focus||undefined,resume_stage:origin?undefined:resumeStage})" />
</template>
