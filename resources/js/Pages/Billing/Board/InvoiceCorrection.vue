<script setup>
import {useBillingDraft} from '@/billing/useBillingDraft'
import Layout from '@/Layouts/Authenticated.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import ActionGuide from '@/Components/BillingActionGuide.vue'
import IssuePanel from '@/Components/BillingIssuePanel.vue'
import {billingText} from '@/billing/text'
import {Head,Link,router,usePage} from '@inertiajs/vue3'
import {computed,nextTick,reactive,ref,watch} from 'vue'
const props=defineProps({invoice:Object,correction:Object,proposal:Object,guide:Object})
const page=usePage(),busy=ref(false),cancel=ref(false),reverseTarget=ref(null)
const activeKind=computed(()=>reverseTarget.value?'reversed':cancel.value?'cancelled':props.correction.next_kind)
const t=key=>billingText(props.guide,key),money=value=>Number(value).toLocaleString()+t('ui_08002c6675')
const form=reactive({reason:'',amount:'',date:new Date().toLocaleDateString('sv-SE',{timeZone:'Asia/Tokyo'}),confirmed:false})
const initial={...form}
useBillingDraft(()=>Object.keys(initial).some(key=>initial[key]!==form[key]),()=>busy.value)
watch(()=>props.correction.token,()=>{
 if(page.props.billingIssue||Object.keys(page.props.errors||{}).length)return
 Object.assign(form,initial)
 cancel.value=false
 reverseTarget.value=null
})
function submit(){
 busy.value=true
 const kind=activeKind.value
 router.post(route('billing.board.invoice-correction.record',props.invoice.id),{kind,target_id:reverseTarget.value,token:props.correction.token,proposal_id:props.correction.proposal_id,row_token:props.proposal.row_token,after:props.proposal.after,...form},{preserveScroll:true,onFinish:()=>busy.value=false})
}
</script>
<template>
 <Head :title="t('correction_title')" />
 <Layout>
  <template #header><h1 class="text-xl font-bold">{{t('correction_title')}}</h1><p class="mt-1 text-sm">{{invoice.month_label}} ／ {{invoice.name}}</p></template>
  <div class="mx-auto max-w-4xl space-y-5 px-4 py-6">
   <FlashMessage />
   <IssuePanel v-if="page.props.billingIssue" :issue="page.props.billingIssue" :guide="guide" @fix="router.reload()" />
   <p v-else-if="Object.keys(page.props.errors||{}).length" role="alert" class="rounded border border-red-300 bg-red-50 p-3">{{t('check_record')}}</p>
   <p class="rounded border border-blue-200 bg-blue-50 p-4 text-sm">{{t('correction_disclaimer')}}</p>
   <section class="rounded-lg border bg-white p-5"><h2 class="font-semibold">{{t('correction_original')}}</h2><dl class="mt-3 grid gap-3 text-sm sm:grid-cols-3"><div><dt>{{t('correction_original_copayment')}}</dt><dd>{{money(invoice.original_copayment)}}</dd></div><div><dt>{{t('correction_original_total')}}</dt><dd>{{money(invoice.original_total)}}</dd></div><div><dt>{{t('correction_original_paid')}}</dt><dd>{{money(invoice.original_paid)}}</dd></div></dl><Link :href="route('billing.board.payment-review',invoice.id)" class="mt-3 inline-block text-sm text-blue-800 underline">{{t('correction_review_original')}}</Link></section>
   <p v-if="!correction.available" role="alert">{{t('board_upgrade_notice')}}</p>
   <p v-if="correction.original_changed" role="alert" class="rounded border border-red-300 bg-red-50 p-4">{{t('correction_source_changed')}}</p>
   <p v-if="correction.closed" class="rounded border border-emerald-200 bg-emerald-50 p-4">{{t('correction_complete')}}</p>
   <p v-if="correction.cancelled" class="rounded border border-amber-200 bg-amber-50 p-4">{{t('correction_cancelled')}}</p>
   <section v-if="correction.proposal_id" class="rounded-lg border bg-white p-5"><dl class="grid gap-3 text-sm sm:grid-cols-2"><div><dt>{{t('correction_after')}}</dt><dd class="font-semibold">{{money(correction.after)}}</dd></div><div><dt>{{t('correction_other')}}</dt><dd>{{money(invoice.other_charges)}}</dd></div><div><dt>{{t('correction_total')}}</dt><dd>{{money(correction.total)}}</dd></div><div><dt>{{t('correction_paid')}}</dt><dd>{{money(correction.paid)}}</dd></div></dl><p class="mt-4 font-semibold">{{t(correction.balance>0?'correction_due':correction.balance<0?'correction_refund_due':'correction_balanced')}}<span v-if="correction.balance!==0">：{{money(Math.abs(correction.balance))}}</span></p><a :href="route('billing.board.invoice-correction.pdf',invoice.id)" class="mt-3 inline-block text-blue-800 underline">{{t('correction_pdf')}}</a></section>
   <form tabindex="-1" id="correction-operation" v-if="correction.available&&!correction.original_changed&&(correction.open||correction.can_open||reverseTarget)" class="space-y-4 rounded-lg border bg-white p-5" @submit.prevent="submit">
    <h2 class="font-semibold">{{reverseTarget?t('correction_reverse'):cancel?t('correction_cancel'):correction.next_label}}</h2>
    <ActionGuide :action="reverseTarget?'correction_reversed':cancel?'correction_cancelled':correction.next_guide" :guide="guide" />
    <template v-if="activeKind==='opened'"><p class="text-sm text-slate-600">{{t('correction_amount_source')}}</p><label class="block text-sm">{{t('correction_new_amount')}}<input :value="proposal.after" type="number" readonly class="mt-1 block w-full rounded border-slate-300 bg-slate-50" /></label></template>
    <label v-if="['notified','payment','refund'].includes(activeKind)" class="block text-sm">{{t('correction_actual_date')}}<input v-model="form.date" type="date" required class="mt-1 block w-full rounded border-slate-300" /></label>
    <label v-if="['payment','refund'].includes(activeKind)" class="block text-sm">{{t('correction_cash_amount')}}<input v-model="form.amount" type="number" min="1" :max="Math.abs(correction.balance)" required class="mt-1 block w-full rounded border-slate-300" /></label>
    <label class="block text-sm">{{t(reverseTarget?'correction_reversal_reason':cancel?'correction_cancel_reason':correction.next_kind==='opened'?'correction_reason':'correction_note')}}<textarea v-model="form.reason" rows="3" maxlength="2000" :required="!!reverseTarget||cancel||correction.next_kind==='opened'" class="mt-1 block w-full rounded border-slate-300" /></label>
    <p v-if="reverseTarget" class="rounded bg-amber-50 p-3 text-sm">{{t('correction_reversal_note')}}</p><label class="flex items-start gap-2 text-sm"><input v-model="form.confirmed" type="checkbox" required class="mt-1" />{{t('correction_confirm')}}</label>
    <div class="flex flex-wrap gap-4"><button type="submit" :disabled="busy||!form.confirmed" class="rounded bg-blue-700 px-4 py-2 font-semibold text-white disabled:opacity-50">{{reverseTarget?t('correction_reverse'):cancel?t('correction_cancel'):correction.next_label}}</button><button v-if="correction.open&&!correction.cash_recorded" type="button" class="text-sm text-slate-600 underline" @click="cancel=!cancel;form.reason='';form.confirmed=false">{{t('correction_cancel')}}</button></div>
   </form>
   <section class="rounded-lg border bg-white p-5"><h2 class="font-semibold">{{t('correction_history')}}</h2><div data-testid="correction-history-entry" v-for="(event,index) in correction.history" :key="index" class="mt-3 border-t pt-3 text-sm"><p class="font-semibold">{{event.label}}</p><p>{{event.recorded_at}} ／ {{t('correction_actor')}}：{{event.actor}}</p><p v-if="event.date">{{t('correction_actual_date')}}：{{event.date}}</p><p v-if="event.amount!=null">{{money(event.amount)}}</p><p v-if="event.after!=null">{{t('correction_before')}} {{money(event.before)}} → {{t('correction_after')}} {{money(event.after)}}</p><p v-if="event.superseded" class="mt-1 text-amber-900">{{t('correction_superseded')}}</p><button v-if="event.can_reverse" type="button" class="mt-2 text-blue-800 underline" @click="reverseTarget=event.event_id;cancel=false;form.reason='';form.confirmed=false;nextTick(()=>document.getElementById('correction-operation')?.scrollIntoView({block:'start'}))">{{t('correction_reverse')}}</button><p v-if="event.reason" class="mt-1 whitespace-pre-wrap break-words">{{event.reason}}</p></div></section>
   <Link :href="route('billing.error-claims.index',{month:invoice.month,child_id:invoice.child_id})" class="block text-sm text-blue-800 underline">{{t('correction_official_followup')}}</Link>
  </div>
 </Layout>
</template>
