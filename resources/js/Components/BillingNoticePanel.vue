<script setup>
import {reactive,ref} from 'vue'
import {Link,router} from '@inertiajs/vue3'
import {billingText} from '@/billing/text'
import IssuePanel from '@/Components/BillingIssuePanel.vue'
import ActionGuide from '@/Components/BillingActionGuide.vue'
const props=defineProps({notice:Object,month:String,guide:Object})
const t=key=>billingText(props.guide,key)
const form=reactive({decision:'',reason:''}),busy=ref(false),undo=ref(false)
function save(){
 busy.value=true
 router.post(route('billing.board.notice'),{month:props.month,key:props.notice.key,token:props.notice.token,event_revision:props.notice.event_revision,decision:undo.value?null:form.decision,reason:form.reason,undo:undo.value,confirmed:true},{preserveScroll:true,onFinish:()=>busy.value=false})
}
</script>
<template>
 <section class="rounded-lg border border-amber-200 bg-white p-4" data-testid="billing-notice">
  <IssuePanel :issue="notice.issue" :guide="guide" @fix="router.reload()" />
  <p class="mt-3 font-semibold" :class="notice.review.done?'text-emerald-800':'text-amber-900'">{{notice.review.done?t('notice_recorded'):notice.review.stale?t('notice_stale'):notice.review.waiting?t('notice_waiting'):t('notice_pending')}}</p>
  <dl v-if="notice.review.reason" class="mt-2 space-y-1 text-sm"><div><dt class="font-medium">{{t('notice_choose')}}</dt><dd>{{notice.review.decision_label}}</dd></div><div><dt class="font-medium">{{t('notice_reason')}}</dt><dd class="whitespace-pre-wrap break-words">{{notice.review.reason}}</dd></div><div>{{t('notice_actor')}}：{{notice.review.actor}} ／ {{t('notice_recorded_at')}}：{{notice.review.recorded_at}}</div></dl>
  <p class="mt-3 text-sm text-slate-600">{{t('notice_disclaimer')}}</p>
  <Link :href="route('billing.settings.service-codes')" class="mt-2 inline-block text-sm text-blue-800 underline">{{t('notice_settings')}}</Link>
  <button v-if="notice.review.can_undo" type="button" class="ml-4 text-sm text-slate-600 underline" @click="undo=!undo;form.reason=''">{{t('notice_undo')}}</button>
  <form v-if="!notice.review.done||undo" class="mt-4 space-y-3 rounded border p-3 text-sm" @submit.prevent="save">
   <ActionGuide :action="undo?'notice_undo':'notice_review'" :guide="guide" />
   <label v-if="!undo" class="block">{{t('notice_choose')}}<select :aria-label="t('notice_choose')" v-model="form.decision" required class="mt-1 block w-full rounded border-slate-300"><option value="" disabled>{{t('notice_choose')}}</option><option v-for="decision in ['reduction','checked','awaiting','other']" :key="decision" :value="decision">{{t('notice_decision_'+decision)}}</option></select></label>
   <label class="block">{{t(undo?'notice_undo_reason':'notice_reason')}}<textarea :aria-label="t(undo?'notice_undo_reason':'notice_reason')" v-model="form.reason" required maxlength="2000" rows="3" class="mt-1 block w-full rounded border-slate-300" /></label>
   <button type="submit" :disabled="busy||!form.reason.trim()||(!undo&&!form.decision)" class="rounded bg-blue-700 px-4 py-2 font-semibold text-white disabled:opacity-50">{{t(undo?'notice_undo':'notice_save')}}</button>
  </form>
 </section>
</template>
