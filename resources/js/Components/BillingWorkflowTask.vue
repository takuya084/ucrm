<script setup>
import {reactive,computed} from 'vue'
import {Link,router} from '@inertiajs/vue3'
const props=defineProps({task:Object,month:String,revision:Number,compact:Boolean,hideReason:Boolean,initialOpen:Boolean,calculation:Object})
const form=reactive({reference:'',total_amount:'',copayment_amount:'',amount:props.task.amount??'',result_code:props.task.result_code??'2',date:new Date().toLocaleDateString('sv-SE',{timeZone:'Asia/Tokyo'}),receipt_status:'accepted',waived:false,reason:''})
const sending=reactive({busy:false})
const title=computed(()=>props.task.name?`${props.task.name}${props.task.party_name?' ／ '+props.task.party_name:''}`:props.task.label)
const money=value=>value==null?'未計算':Number(value).toLocaleString()+'円'
const inputLabel=computed(()=>({list_received:'受け取った一覧表の金額を入力',list_sent:'一覧表の送付を記録',result_self:'管理結果を確認して反映',result_other:'受け取った管理結果を入力',result_sent:'管理結果票の送付を記録',acceptance:'受付結果を記録',grant:'国保連からの入金を記録',invoice_delivered:'保護者への請求書配布を記録',proxy_delivered:'保護者への通知書配布を記録'})[props.task.action]||'確認内容を記録')
const saveLabel=computed(()=>({actual:'実績を締める',list_received:form.waived?'提出不要の通知を記録':'一覧表の受領を記録',list_sent:form.waived?'提出不要の連絡を記録':'一覧表の送付を記録',result_self:'管理結果を請求へ反映',result_other:'管理結果を請求へ反映',result_sent:'管理結果票の送付を記録',acceptance:'受付結果を記録',grant:'入金を記録',invoice_delivered:'請求書の配布を記録',proxy_delivered:'通知書の配布を記録'})[props.task.action]||'確認して記録する')
const insufficientCap=computed(()=>props.task.action==='list_received'&&props.calculation&&(props.calculation.monthly_cap<=0||props.calculation.copayment_before_cap<props.calculation.monthly_cap))
function save(undo=false){
 const data={reference:form.reference};
 if(!undo&&['list_received','list_sent','result_other','result_sent','invoice_delivered','proxy_delivered'].includes(props.task.action))data.date=form.date;
 if(undo){const reason=prompt('確認を取り消す理由を入力してください。');if(!reason)return;data.reason=reason}
 else{
  if(['list_received','list_sent'].includes(props.task.action)&&form.waived)Object.assign(data,{waived:true,reason:form.reason})
  if(props.task.action==='list_received'&&!form.waived)Object.assign(data,{total_amount:form.total_amount,copayment_amount:form.copayment_amount})
  if(props.task.action==='result_other')Object.assign(data,{amount:form.amount,result_code:form.result_code})
  if(props.task.action==='acceptance')data.receipt_status=form.receipt_status
  if(props.task.action==='grant')Object.assign(data,{amount:form.amount,date:form.date})
  if(!confirm(props.task.action==='actual'?'当月の出欠・利用時間・送迎実績を確認して締めますか？':`${saveLabel.value}します。実際の書類・操作結果を確認しましたか？`))return
 }
 sending.busy=true
 router.post(route('billing.workflow.record'),{month:props.month,key:props.task.key,token:props.task.token,event_revision:props.task.event_revision,revision:props.revision,confirmed:true,undo,data},{preserveScroll:true,onFinish:()=>sending.busy=false})
}
</script>
<template>
 <section :aria-label="compact?undefined:title+'の確認記録'" :class="compact?'':task.stale?'rounded-md border border-amber-300 bg-amber-50 p-3':'rounded-md border border-gray-200 bg-white p-3'">
  <div v-if="!compact" class="flex flex-wrap items-start justify-between gap-2"><div><p class="text-sm font-semibold">{{title}}</p><p v-if="task.name" class="mt-1 text-xs text-gray-600">{{task.label}}</p></div><span class="text-xs" :class="task.done?'text-green-700':task.stale?'text-amber-800':'text-gray-600'">{{task.done?'確認済み':task.stale?'内容変更・再確認':task.waiting?'相手からの受領待ち':'未完了'}}</span></div>
  <p v-else-if="task.done||task.stale" class="text-sm" :class="task.done?'text-green-700':'text-amber-800'">{{task.done?'実績を締めました。':'実績に変更があります。もう一度確認して締めてください。'}}</p>
  <p v-if="task.stale&&task.stale_reason" class="mt-2 text-sm text-amber-900">{{task.stale_reason}}</p>
  <p v-if="!hideReason&&task.reason&&!task.done" class="mt-2 text-sm text-amber-800">{{task.reason}}</p>
  <p v-if="task.recorded_at" class="mt-1 text-xs text-gray-500">記録 {{new Date(task.recorded_at).toLocaleString('ja-JP')}}</p>
  <div v-if="task.done&&task.record" class="mt-2 space-y-1 text-sm text-gray-700">
   <p v-if="task.action==='list_received'&&!task.record.waived">受領した一覧表：総費用額 {{money(task.record.total_amount)}} ／ 利用者負担額 {{money(task.record.copayment_amount)}}</p>
   <p v-if="task.record.waived">提出不要の連絡を記録済み：{{task.record.reason}}</p>
   <p v-if="task.record.amount!=null">記録した額：{{money(task.record.amount)}}<span v-if="task.record.date"> ／ 入金日 {{task.record.date}}</span></p>
   <p v-if="task.record.reference" class="whitespace-pre-wrap break-words">メモ：{{task.record.reference}}</p>
  </div>
  <component :is="compact?'div':'details'" v-if="!task.done&&task.can_record" :open="initialOpen" class="mt-2"><summary v-if="!compact" class="cursor-pointer text-sm text-primary-700">{{inputLabel}}</summary>
   <fieldset :disabled="sending.busy" class="mt-3 space-y-3">
    <div v-if="task.action==='list_received'&&calculation" class="rounded bg-gray-50 p-3 text-sm">
     <p>自事業所の上限管理前の負担額：<strong>{{money(calculation.copayment_before_cap)}}</strong> ／ 月額上限 {{money(calculation.monthly_cap)}}</p>
     <Link :href="route('billing.details.show',calculation.detail_id)" class="mt-1 inline-block text-xs text-primary-700 underline">計算の内訳を確認</Link>
    </div>
    <div v-if="task.action==='list_received'&&!form.waived" class="grid gap-3 sm:grid-cols-2">
     <p class="text-xs text-gray-600 sm:col-span-2">相手事業所から受け取った一覧表の金額を、そのまま入力してください。</p>
     <label class="text-sm">相手事業所の総費用額（円）<input v-model.number="form.total_amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label>
     <label class="text-sm">相手事業所の利用者負担額（円）<input v-model.number="form.copayment_amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label>
    </div>
    <p v-if="['list_sent','result_sent','invoice_delivered','proxy_delivered'].includes(task.action)" class="text-xs text-gray-600">実際に相手へ送付・配布した後に記録します。このボタンでは送信されません。</p>
    <details v-if="['list_received','list_sent'].includes(task.action)" class="rounded border p-3">
     <summary class="cursor-pointer text-sm text-primary-700">一覧表の提出が不要になった場合</summary>
     <p class="mt-2 text-xs text-gray-600">{{task.action==='list_received'?'自事業所の上限管理前の負担額だけで月額上限に達している場合に使います。相手へ提出不要と連絡した後、その事実を記録します。連絡は自動送信されません。':'管理事業所から提出不要の連絡を受けた場合だけ使います。'}} </p>
     <p v-if="insufficientCap" class="mt-2 text-xs text-amber-800">現在の計算額は条件を満たしていません。一覧表を受け取って記録してください。</p>
     <label class="mt-3 flex items-start gap-2 text-sm"><input v-model="form.waived" :disabled="insufficientCap" type="checkbox" class="mt-1" /><span>{{task.action==='list_received'?'一覧表の提出不要を相手へ連絡済み':'管理事業所から提出不要の連絡を受領済み'}}</span></label>
     <label v-if="form.waived" class="mt-3 block text-sm">連絡先・日付・不要となった理由<input v-model="form.reason" maxlength="1000" class="mt-1 block w-full rounded border-gray-300" /></label>
    </details>
    <div v-if="task.action==='result_other'" class="grid gap-3 sm:grid-cols-2"><label class="text-sm">結果票の自事業所負担額（円）<input v-model.number="form.amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label><label class="text-sm">管理結果区分<select aria-label="管理結果区分" v-model="form.result_code" class="mt-1 block w-full rounded border-gray-300"><option value="1">1：管理事業所のみで上限到達</option><option value="2">2：調整不要</option><option value="3">3：調整あり</option></select></label></div>
    <p v-if="['result_self','result_other'].includes(task.action)" class="text-sm">管理事業所番号：{{task.manager_code||'未登録'}}<span v-if="task.action==='result_self'"> ／ 管理後の自事業所負担額：{{Number(task.amount??0).toLocaleString()}}円</span></p>
    <label v-if="task.action==='acceptance'" class="block text-sm">外部システムで確認した受付結果<select aria-label="外部システムで確認した受付結果" v-model="form.receipt_status" class="mt-1 block w-full rounded border-gray-300"><option value="accepted">受付結果を確認・エラーなし</option><option value="rejected">受付結果にエラーあり</option></select></label>
    <div v-if="task.action==='grant'" class="grid gap-3 sm:grid-cols-2"><label class="text-sm">実際に入金を確認した額（円）<input v-model.number="form.amount" type="number" min="0" step="1" class="mt-1 block w-full rounded border-gray-300" /></label><label class="text-sm">入金日<input v-model="form.date" type="date" class="mt-1 block w-full rounded border-gray-300" /></label></div>
    <details v-if="compact"><summary class="cursor-pointer text-xs text-gray-600">確認メモを残す（任意）</summary><label class="mt-2 block text-sm">確認メモ<input v-model="form.reference" maxlength="300" class="mt-1 block w-full rounded border-gray-300" /></label></details>
    <label v-if="['list_received','list_sent','result_other','result_sent'].includes(task.action)" class="block text-sm">実際の受領・送付日<input v-model="form.date" type="date" class="mt-1 block w-full rounded border-gray-300" /></label>
    <label v-if="!compact" class="block text-sm">書類番号・確認メモ（任意）<input v-model="form.reference" maxlength="300" class="mt-1 block w-full rounded border-gray-300" /></label>
    <button type="button" class="rounded bg-primary-600 px-3 py-2 text-sm text-white disabled:opacity-50" @click="save(false)">{{sending.busy?'保存中…':saveLabel}}</button>
   </fieldset>
  </component>
  <button v-if="task.done||task.stale" type="button" :disabled="sending.busy" class="mt-2 text-xs text-gray-600 underline" @click="save(true)">確認を取り消す</button>
 </section>
</template>
