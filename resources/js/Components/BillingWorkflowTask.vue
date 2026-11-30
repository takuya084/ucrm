<script setup>
import {reactive,computed} from 'vue'
import {router} from '@inertiajs/vue3'
const props=defineProps({task:Object,month:String,revision:Number,compact:Boolean,hideReason:Boolean})
const form=reactive({reference:'',total_amount:'',copayment_amount:'',amount:props.task.amount??'',result_code:props.task.result_code??'2',date:new Date().toLocaleDateString('sv-SE',{timeZone:'Asia/Tokyo'}),receipt_status:'accepted',waived:false,reason:''})
const sending=reactive({busy:false})
const title=computed(()=>props.task.name?`${props.task.name}${props.task.party_name?' ／ '+props.task.party_name:''}`:props.task.label)
function save(undo=false){
 const data={reference:form.reference};
 if(undo){const reason=prompt('確認を取り消す理由を入力してください。');if(!reason)return;data.reason=reason}
 else{
  if(['list_received','list_sent'].includes(props.task.action)&&form.waived)Object.assign(data,{waived:true,reason:form.reason})
  if(props.task.action==='list_received'&&!form.waived)Object.assign(data,{total_amount:form.total_amount,copayment_amount:form.copayment_amount})
  if(props.task.action==='result_other')Object.assign(data,{amount:form.amount,result_code:form.result_code})
  if(props.task.action==='acceptance')data.receipt_status=form.receipt_status
  if(props.task.action==='grant')Object.assign(data,{amount:form.amount,date:form.date})
  if(!confirm(props.task.action==='actual'?'当月の出欠・利用時間・送迎実績を確認して締めますか？':`${props.task.label}します。実際の書類・操作結果を確認しましたか？`))return
 }
 sending.busy=true
 router.post(route('billing.workflow.record'),{month:props.month,key:props.task.key,token:props.task.token,revision:props.revision,confirmed:true,undo,data},{preserveScroll:true,onFinish:()=>sending.busy=false})
}
</script>
<template>
 <div :class="compact?'':task.stale?'rounded-md border border-amber-300 bg-amber-50 p-3':'rounded-md border border-gray-200 bg-white p-3'">
  <div v-if="!compact" class="flex flex-wrap items-start justify-between gap-2"><div><p class="text-sm font-semibold">{{title}}</p><p v-if="task.name" class="mt-1 text-xs text-gray-600">{{task.label}}</p></div><span class="text-xs" :class="task.done?'text-green-700':task.stale?'text-amber-800':'text-gray-600'">{{task.done?'確認済み':task.stale?'内容変更・再確認':task.waiting?'相手からの受領待ち':'未完了'}}</span></div>
  <p v-else-if="task.done||task.stale" class="text-sm" :class="task.done?'text-green-700':'text-amber-800'">{{task.done?'実績を締めました。':'実績に変更があります。もう一度確認して締めてください。'}}</p>
  <p v-if="!hideReason&&task.reason&&!task.done" class="mt-2 text-sm text-amber-800">{{task.reason}}</p>
  <p v-if="task.recorded_at" class="mt-1 text-xs text-gray-500">記録 {{new Date(task.recorded_at).toLocaleString('ja-JP')}}</p>
  <component :is="compact?'div':'details'" v-if="!task.done&&task.can_record" class="mt-2"><summary v-if="!compact" class="cursor-pointer text-sm text-primary-700">確認内容を入力して記録</summary>
   <fieldset :disabled="sending.busy" class="mt-3 space-y-3">
    <template v-if="['list_received','list_sent'].includes(task.action)"><label class="flex items-start gap-2 text-sm"><input v-model="form.waived" type="checkbox" class="mt-1" /><span>{{task.action==='list_received'?'自事業所だけで上限額に達し、一覧表の提出不要を相手へ通知済み':'管理事業所から一覧表の提出不要の連絡を受領済み'}}</span></label><label v-if="form.waived" class="block text-sm">不要の理由・確認した連絡<input v-model="form.reason" maxlength="1000" class="mt-1 block w-full rounded border-gray-300" /></label></template>
    <div v-if="task.action==='list_received'&&!form.waived" class="grid gap-3 sm:grid-cols-2"><label class="text-sm">一覧表の総費用額（円）<input v-model.number="form.total_amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label><label class="text-sm">一覧表の利用者負担額（円）<input v-model.number="form.copayment_amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label></div>
    <div v-if="task.action==='result_other'" class="grid gap-3 sm:grid-cols-2"><label class="text-sm">結果票の自事業所負担額（円）<input v-model.number="form.amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label><label class="text-sm">管理結果区分<select v-model="form.result_code" class="mt-1 block w-full rounded border-gray-300"><option value="1">1：管理事業所のみで上限到達</option><option value="2">2：調整不要</option><option value="3">3：調整あり</option></select></label></div>
    <p v-if="['result_self','result_other'].includes(task.action)" class="text-sm">管理事業所番号：{{task.manager_code||'未登録'}}<span v-if="task.action==='result_self'"> ／ 管理後の自事業所負担額：{{Number(task.amount??0).toLocaleString()}}円</span></p>
    <label v-if="task.action==='acceptance'" class="block text-sm">外部システムで確認した受付結果<select v-model="form.receipt_status" class="mt-1 block w-full rounded border-gray-300"><option value="accepted">受付結果を確認・エラーなし</option><option value="rejected">受付結果にエラーあり</option></select></label>
    <div v-if="task.action==='grant'" class="grid gap-3 sm:grid-cols-2"><label class="text-sm">実際に入金を確認した額（円）<input v-model.number="form.amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label><label class="text-sm">入金日<input v-model="form.date" type="date" class="mt-1 block w-full rounded border-gray-300" /></label></div>
    <details v-if="compact"><summary class="cursor-pointer text-xs text-gray-600">確認メモを残す（任意）</summary><label class="mt-2 block text-sm">確認メモ<input v-model="form.reference" maxlength="300" class="mt-1 block w-full rounded border-gray-300" /></label></details>
    <label v-else class="block text-sm">書類番号・確認メモ（任意）<input v-model="form.reference" maxlength="300" class="mt-1 block w-full rounded border-gray-300" /></label>
    <button type="button" class="rounded bg-primary-600 px-3 py-2 text-sm text-white disabled:opacity-50" @click="save(false)">{{sending.busy?'保存中…':task.action==='actual'?'実績を締める':'確認して記録する'}}</button>
   </fieldset>
  </component>
  <button v-if="task.done||task.stale" type="button" :disabled="sending.busy" class="mt-2 text-xs text-gray-600 underline" @click="save(true)">確認を取り消す</button>
 </div>
</template>
