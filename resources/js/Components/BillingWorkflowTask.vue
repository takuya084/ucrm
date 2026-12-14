<script setup>
import {billingText} from '@/billing/text'
import ActionGuide from '@/Components/BillingActionGuide.vue'
import IssuePanel from '@/Components/BillingIssuePanel.vue'
import {reactive,computed,watch} from 'vue'
import {Link,router} from '@inertiajs/vue3'
const props=defineProps({onRecorded:Function,task:Object,month:String,revision:Number,compact:Boolean,hideReason:Boolean,initialOpen:Boolean,calculation:Object,guide:Object})
const t=(key,values={})=>billingText(props.guide,key,values)
const form=reactive({reference:'',total_amount:'',copayment_amount:'',amount:props.task.amount??'',result_code:props.task.result_code??'2',date:new Date().toLocaleDateString('sv-SE',{timeZone:'Asia/Tokyo'}),receipt_status:'accepted',waived:false,reason:''})
const emit=defineEmits(['dirty','saving'])
const initial=JSON.stringify(form)
watch(form,()=>emit('dirty',JSON.stringify(form)!==initial),{flush:'sync'})
const sending=reactive({busy:false})
const title=computed(()=>props.task.name?`${props.task.name}${props.task.party_name?' ／ '+props.task.party_name:''}`:props.task.label)
const money=value=>value==null?t('ui_0532228251'):Number(value).toLocaleString()+t('ui_08002c6675')
const inputLabel=computed(()=>({list_received:t('ui_c9698fbc56'),list_sent:t('ui_6e6d3c55cc'),result_self:t('ui_e2592d2f3c'),result_other:t('ui_06a0be9abe'),result_sent:t('ui_8fe590a8fc'),acceptance:t('ui_9660766d36'),grant:t('ui_661c46e0c4'),invoice_delivered:t('ui_acfd60005b'),proxy_delivered:t('ui_5b305f42f2')})[props.task.action]||t('ui_3660de3ab7'))
const saveLabel=computed(()=>({actual:t('ui_0e066a6038'),list_received:form.waived?t('ui_f0e53d4779'):t('ui_5c96af6c8a'),list_sent:form.waived?t('ui_f5eaf36fbb'):t('ui_6e6d3c55cc'),result_self:t('ui_9e3db9bf02'),result_other:t('ui_9e3db9bf02'),result_sent:t('ui_8fe590a8fc'),acceptance:t('ui_9660766d36'),grant:t('ui_af24deee0d'),invoice_delivered:t('ui_74e0a6ec2e'),proxy_delivered:t('ui_dcb04b3b24')})[props.task.action]||t('ui_7eba019bd9'))
const insufficientCap=computed(()=>props.task.action==='list_received'&&props.calculation&&(props.calculation.monthly_cap<=0||props.calculation.copayment_before_cap<props.calculation.monthly_cap))
function save(undo=false){
 const data={reference:form.reference};
 if(!undo&&['list_received','list_sent','result_other','result_sent','invoice_delivered','proxy_delivered'].includes(props.task.action))data.date=form.date;
 if(undo){const reason=prompt(t('ui_21860ca04b'));if(!reason)return;data.reason=reason}
 else{
  if(['list_received','list_sent'].includes(props.task.action)&&form.waived)Object.assign(data,{waived:true,reason:form.reason})
  if(props.task.action==='list_received'&&!form.waived)Object.assign(data,{total_amount:form.total_amount,copayment_amount:form.copayment_amount})
  if(props.task.action==='result_other')Object.assign(data,{amount:form.amount,result_code:form.result_code})
  if(props.task.action==='acceptance')data.receipt_status=form.receipt_status
  if(props.task.action==='grant')Object.assign(data,{amount:form.amount,date:form.date})
  if(!confirm(props.task.action==='actual'?t('ui_85defd9fb2'):t('ui_810d46a74b', {value1:(saveLabel.value)})))return
 }
 if(sending.busy)return
 emit('saving',true)
 sending.busy=true
 router.post(route('billing.workflow.record'),{month:props.month,key:props.task.key,token:props.task.token,event_revision:props.task.event_revision,revision:props.revision,confirmed:true,undo,data},{preserveScroll:true,onSuccess:p=>{if(!p.props.billingIssue)props.onRecorded?.()},onFinish:()=>{sending.busy=false;emit('saving',false)}})
}
</script>
<template>
 <section :aria-label="compact?undefined:title+t('ui_6de04f8e1b')" :class="compact?'':task.stale?'rounded-md border border-amber-300 bg-amber-50 p-3':'rounded-md border border-gray-200 bg-white p-3'">
  <div v-if="!compact" class="flex flex-wrap items-start justify-between gap-2"><div><p class="text-sm font-semibold">{{title}}</p><p v-if="task.name" class="mt-1 text-xs text-gray-600">{{task.label}}</p></div><span class="text-xs" :class="task.done?'text-green-700':task.stale?'text-amber-800':'text-gray-600'">{{task.done?t('ui_b8ab1d8820'):task.stale?t('ui_a5484dbe85'):task.waiting?t('ui_d0aecc1157'):t('ui_cd65fd5142')}}</span></div>
  <p v-else-if="task.done||task.stale" class="text-sm" :class="task.done?'text-green-700':'text-amber-800'">{{task.done?t('ui_e11e703ed8'):t('ui_69db6159ff')}}</p>
  <p v-if="task.stale&&task.stale_reason" class="mt-2 text-sm text-amber-900">{{task.stale_reason}}</p>
  <p v-if="!hideReason&&task.reason&&!task.done" class="mt-2 text-sm text-amber-800">{{task.reason}}</p>
  <p v-if="task.recorded_at" class="mt-1 text-xs text-gray-500">{{t('ui_bf94dc72b9')}} {{new Date(task.recorded_at).toLocaleString('ja-JP')}}</p>
  <div v-if="task.done&&task.record" class="mt-2 space-y-1 text-sm text-gray-700">
   <p v-if="task.action==='list_received'&&!task.record.waived">{{t('ui_4d7a80d9be')}} {{money(task.record.total_amount)}} {{t('ui_029b97891b')}} {{money(task.record.copayment_amount)}}</p>
   <p v-if="task.record.waived">{{t('ui_f97231b5b3')}}{{task.record.reason}}</p>
   <p v-if="task.record.amount!=null">{{t('ui_b9bbdcdbb8')}}{{money(task.record.amount)}}<span v-if="task.record.date"> {{t('ui_3a13658e4f')}} {{task.record.date}}</span></p>
   <p v-if="task.record.reference" class="whitespace-pre-wrap break-words">{{t('ui_6a19a4b93d')}}{{task.record.reference}}</p>
  </div>
  <component :is="compact?'div':'details'" v-if="!task.done&&task.can_record" :open="initialOpen" class="mt-2"><summary v-if="!compact" class="cursor-pointer text-sm text-primary-700">{{inputLabel}}</summary>
   <ActionGuide :action="task.action" :guide="guide" />
   <fieldset :disabled="sending.busy" class="mt-3 space-y-3">
    <div v-if="task.action==='list_received'&&calculation" class="rounded bg-gray-50 p-3 text-sm">
     <p>{{t('ui_9ca071231e')}}<strong>{{money(calculation.copayment_before_cap)}}</strong> {{t('ui_c901d9e20f')}} {{money(calculation.monthly_cap)}}</p>
     <Link :href="route('billing.details.show',calculation.detail_id)" class="mt-1 inline-block text-xs text-primary-700 underline">{{t('ui_4c10641121')}}</Link>
    </div>
    <div v-if="task.action==='list_received'&&!form.waived" class="grid gap-3 sm:grid-cols-2">
     <p class="text-xs text-gray-600 sm:col-span-2">{{t('ui_03085e1dbc')}}</p>
     <label class="text-sm">{{t('ui_e3c5aa986a')}}<input v-model.number="form.total_amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label>
     <label class="text-sm">{{t('ui_dd71081d80')}}<input v-model.number="form.copayment_amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label>
    </div>
    <p v-if="['list_sent','result_sent','invoice_delivered','proxy_delivered'].includes(task.action)" class="text-xs text-gray-600">{{t('ui_a978699f16')}}</p>
    <details v-if="['list_received','list_sent'].includes(task.action)" class="rounded border p-3">
     <summary class="cursor-pointer text-sm text-primary-700">{{t('ui_274ba903f3')}}</summary>
     <p class="mt-2 text-xs text-gray-600">{{task.action==='list_received'?t('ui_0a9d36c4f0'):t('ui_1cdc62d0a9')}} </p>
     <p v-if="insufficientCap" class="mt-2 text-xs text-amber-800">{{t('ui_c7388b5df8')}}</p>
     <label class="mt-3 flex items-start gap-2 text-sm"><input v-model="form.waived" :disabled="insufficientCap" type="checkbox" class="mt-1" /><span>{{task.action==='list_received'?t('ui_d590087de7'):t('ui_e208248946')}}</span></label>
     <label v-if="form.waived" class="mt-3 block text-sm">{{t('ui_be9bb43940')}}<input v-model="form.reason" maxlength="1000" class="mt-1 block w-full rounded border-gray-300" /></label>
    </details>
    <div v-if="task.action==='result_other'" class="grid gap-3 sm:grid-cols-2"><label class="text-sm">{{t('ui_510811cc85')}}<input v-model.number="form.amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label><label class="text-sm">{{t('ui_63cbb3ffcd')}}<select :aria-label="t('ui_63cbb3ffcd')" v-model="form.result_code" class="mt-1 block w-full rounded border-gray-300"><option value="1">{{t('ui_252bed2c00')}}</option><option value="2">{{t('ui_a8b725203c')}}</option><option value="3">{{t('ui_a98e118045')}}</option></select></label></div>
    <p v-if="['result_self','result_other'].includes(task.action)" class="text-sm">{{t('ui_6561cce54f')}}{{task.manager_code||t('ui_8e7307d19b')}}<span v-if="task.action==='result_self'"> {{t('ui_b272d3b0a5')}}{{Number(task.amount??0).toLocaleString()}}{{t('ui_08002c6675')}}</span></p>
    <label v-if="task.action==='acceptance'" class="block text-sm">{{t('ui_8f8b86e26f')}}<select :aria-label="t('ui_8f8b86e26f')" v-model="form.receipt_status" class="mt-1 block w-full rounded border-gray-300"><option value="accepted">{{t('ui_ad3a23e1d4')}}</option><option value="rejected">{{t('ui_5567ee76a5')}}</option></select></label>
    <div v-if="task.action==='grant'" class="grid gap-3 sm:grid-cols-2"><label class="text-sm">{{t('ui_bcecd9c20e')}}<input v-model.number="form.amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label><label class="text-sm">{{t('ui_60fd86964b')}}<input v-model="form.date" type="date" class="mt-1 block w-full rounded border-gray-300" /></label></div>
    <details v-if="compact"><summary class="cursor-pointer text-xs text-gray-600">{{t('ui_d602c948c3')}}</summary><label class="mt-2 block text-sm">{{t('ui_eff5f008ff')}}<input v-model="form.reference" maxlength="300" class="mt-1 block w-full rounded border-gray-300" /></label></details>
    <label v-if="['list_received','list_sent','result_other','result_sent'].includes(task.action)" class="block text-sm">{{t('ui_9fa9c7fbe5')}}<input v-model="form.date" type="date" class="mt-1 block w-full rounded border-gray-300" /></label>
    <label v-if="!compact" class="block text-sm">{{t('ui_12d6f43db1')}}<input v-model="form.reference" maxlength="300" class="mt-1 block w-full rounded border-gray-300" /></label>
    <button type="button" class="rounded bg-primary-600 px-3 py-2 text-sm text-white disabled:opacity-50" @click="save(false)">{{sending.busy?t('ui_ff509c9ba0'):saveLabel}}</button>
   </fieldset>
  </component>
  <button v-if="task.done||task.stale" type="button" :disabled="sending.busy" class="mt-2 text-xs text-gray-600 underline" @click="save(true)">{{t('ui_fa05ab81a5')}}</button>
 </section>
</template>
