<script setup>
import {ref,computed,watch,nextTick,onMounted} from 'vue'
import {useBillingDraft} from '@/billing/useBillingDraft'
import Journey from './BillingPracticeJourney.vue'
import PracticeNote from './BillingPracticeNote.vue'

const props=defineProps({desk:Object,assignment:Object,busy:Boolean,error:String,category:String})
const emit=defineEmits(['send','back','dismiss'])
const selected=ref(''),action=ref(''),inputs=ref([]),highlight=ref(false)
const title=ref(null), alert=ref(null), outcome=ref(null), form=ref(null), detail=ref(null)
const stages=['','利用実績の確認・締め','請求の計算','上限管理','確定・提出','受付結果の確認','保護者への請求','保護者の入金','国保連の入金','代理受領通知']
const row=computed(()=>props.desk.rows.find(r=>r.id===selected.value))
const many=computed(()=>props.desk.rows.length>1)
const current=computed(()=>row.value||(!many.value?props.desk.rows[0]:null))
const remaining=computed(()=>props.desk.rows.filter(r=>r.form))
const multiPlan=['台帳の確認','期限と資料を照合','処理と照会','回答を反映','未決分の引継ぎ'].map(title=>({title}))
const dirty=computed(()=>inputs.value.some(v=>v!==''))
defineExpose({dirty})
const mayLeave=useBillingDraft(()=>dirty.value,()=>props.busy)
const result=ref('')
const terminal=computed(()=>['transmit','retry_send'].includes(props.desk.key))
const activeTitle=computed(()=>row.value?.form?row.value.plan[row.value.pos].title:'完了')
const statusLabels={done:'担当分終了',hold:'保留',wait:'回答待ち',work:'対応中'}
function clear(){
 action.value=''
 inputs.value=[]
 emit('dismiss')
}
async function toggle(id){
 if(!mayLeave())return
 clear()
 result.value=''
 highlight.value=false
 selected.value=id===selected.value?'':id
 await nextTick()
 if(selected.value)detail.value?.querySelector('h3')?.focus()
 else document.getElementById('assignment-'+id)?.focus()
}
async function pick(op){
 if(!mayLeave())return
 const was=action.value
 clear()
 action.value=op
 if(op)inputs.value=row.value.form.labels.map(()=> '')
 await nextTick()
 if(op)form.value?.querySelector('input,select,[type=submit]')?.focus()
 else Array.from(detail.value.querySelectorAll('[data-choice]')).find(b=>b.innerText===was)?.focus()
}
function send(){
 const r=row.value
 if(!r?.form||!action.value||props.busy)return
 emit('send',{course:props.desk.key,op:'submit',child:r.id,stage:r.form.stage,step:r.form.step,period:r.month,values:[action.value,...inputs.value.map(x=>x.trim())]})
}
watch(()=>props.desk,async d=>{
 clear()
 highlight.value=false
 const last=d.rows.find(r=>r.id===d.last)
 if(!last)return
 result.value=last.name+'　'+last.status+'。'+last.note
 if(d.finished||!last.form||['wait','hold'].includes(last.statusKind))selected.value=''
 await nextTick()
 outcome.value?.focus()
})
watch(()=>props.error,async val=>{if(val){await nextTick();alert.value?.focus()}})
onMounted(()=>title.value?.focus())
</script>

<template>
<section class="desk pt-4" data-testid="practice-desk">
 <nav aria-label="パンくず" class="flex flex-wrap gap-2 items-center">
  <button type="button" :disabled="busy" @click="mayLeave()&&emit('back')">練習一覧に戻る</button>
  <span aria-current="page">／ {{category}}</span>
 </nav>
 <h2 ref="title" tabindex="-1" class="mt-3 text-xl">{{assignment.title}}</h2>
 <p class="text-sm mt-1 text-slate-600">架空の{{terminal?'取込送信システム・電子請求受付システム':'事業所記録'}}　／　送信・連絡・入出金はすべて模擬</p>
 <Journey :situation="current?.pos?current.name+'　'+current.month+'　'+current.status:assignment.situation"
  :task="assignment.goal" :steps="current?.plan||multiPlan"
  :progress="current?current.pos+' / '+current.plan.length+' 完了':(desk.rows.length-remaining.length)+' / '+desk.rows.length+' 人の担当分終了'" />
 <div class="flex flex-wrap items-center justify-between gap-3 mb-2">
  <h3>{{current?.form?current.form.stage+'. '+stages[current.form.stage]:desk.finished?'担当分の結果':'児童と利用月'}}</h3>
  <details><summary>全9工程を見る</summary><ol><li v-for="(s,i) in stages.slice(1)" :key="s" :aria-current="current?.form?.stage===i+1?'step':undefined">{{i+1}}. {{s}}</li></ol></details>
 </div>
 <p v-if="many&&!desk.finished" class="my-2">対応中 {{remaining.filter(r=>r.statusKind==='work').length}}人　回答待ち {{remaining.filter(r=>r.statusKind==='wait').length}}人　保留 {{remaining.filter(r=>r.statusKind==='hold').length}}人</p>
 <div v-if="result&&!row" ref="outcome" class="result" tabindex="-1" role="status"><PracticeNote :text="result" /></div>
 <p v-if="desk.finished" class="text-emerald-800 py-2" data-testid="desk-done">担当範囲の練習完了　{{many?'照会中・審査中の案件は引継ぎ済みです。':'履歴で処理と残件を確認できます。'}}</p>
 <div class="divide-y border-y">
  <button type="button" v-for="r in desk.rows" :key="r.id" :id="'assignment-'+r.id" :disabled="busy"
   :aria-expanded="selected===r.id" :aria-controls="selected===r.id?'assignment-detail':undefined" @click="toggle(r.id)" class="summary">
   <span>{{r.name}}　{{r.month}}</span><span v-if="many">{{r.due}}</span>
   <span>{{r.status}}</span><span v-if="r.statusKind!=='work'||r.pos" :class="['hold','wait'].includes(r.statusKind)?'text-amber-900':'text-slate-600'">{{statusLabels[r.statusKind]}}</span>
   <span>{{selected===r.id?'閉じる':r.form?'資料を開く':'履歴を見る'}}</span>
  </button>
 </div>
 <div v-if="row" :key="row.id" ref="detail" class="pane" id="assignment-detail" @keydown.esc.prevent="action?pick(''):toggle(row.id)">
  <div class="flex flex-wrap justify-between gap-2 items-center">
   <h3 tabindex="-1">{{row.name}}　{{row.month}} 利用分　{{activeTitle}}</h3>
   <button v-if="row.form" type="button" :aria-pressed="highlight" @click="highlight=!highlight">{{highlight?'確認箇所は見ない':'確認箇所を見る'}}</button>
  </div>
  <div class="columns">
   <section aria-label="照合資料">
    <details v-for="(v,k) in row.papers" :key="k" :open="row.newPapers.includes(k)" :class="{marked:highlight&&row.focusPapers.includes(k)}">
     <summary>{{k}}<span v-if="highlight&&row.focusPapers.includes(k)">　照合対象</span></summary><p>{{v}}</p>
    </details>
    <details v-if="row.history.length" :open="!row.form"><summary>操作履歴</summary><ol><li v-for="(v,i) in row.history" :key="i">{{v}}</li></ol></details>
   </section>
   <section class="work" aria-label="処理">
    <div v-if="result" ref="outcome" role="status" tabindex="-1" class="result"><PracticeNote :text="result"/></div>
    <p v-else-if="row.note">{{row.note}}</p>
    <template v-if="row.form">
     <div v-if="!action" class="flex flex-wrap gap-2">
      <button v-for="v in row.form.choices" :disabled="busy" :key="v" :class="row.form.choices.length===1?'primary':'billing-secondary'" data-choice type="button" @click="pick(v)">{{v}}</button>
     </div>
     <form v-else ref="form" @submit.prevent="send">
      <label v-for="(label,i) in row.form.labels" :key="label">{{label}}
       <input v-if="!row.form.options?.[label]" v-model="inputs[i]" :disabled="busy" maxlength="90" autocomplete="off">
       <select v-else v-model="inputs[i]" :disabled="busy"><option value="">選択</option><option v-for="v in row.form.options[label]" :key="v">{{v}}</option></select>
      </label>
      <p class="text-sm mt-2">{{row.month}}　{{row.name}}の演習記録に反映します。</p>
      <div class="flex flex-wrap gap-2 mt-3">
       <button type="submit" class="primary" :disabled="busy">{{busy?'照合中…':action+'（実行）'}}</button>
       <button type="button" @click="pick('')" :disabled="busy">戻る</button>
      </div>
     </form>
     <p v-if="error" ref="alert" tabindex="-1" role="alert" class="text-red-800">{{error}}</p>
     <details v-if="row.form.hint" :key="row.form.step"><summary>ヒントを見る</summary><p>{{row.form.hint}}</p></details>
    </template>
   </section>
  </div>
 </div>
</section>
</template>

<style scoped>
.desk{overflow-wrap:anywhere}
.desk h3{font-weight:600}
.desk button,.desk summary{min-height:44px;overflow-wrap:anywhere;white-space:normal;text-align:left}
button:not(.primary),summary{color:var(--bill-action)}
.desk .primary{background:var(--bill-action);color:white;border-radius:6px;padding:.65rem 1rem;font-weight:600}
.desk button:disabled{opacity:.65}
.desk button:focus-visible,.desk h3:focus{outline:2px solid var(--bill-action);outline-offset:3px}
.summary{display:flex;width:100%;align-items:center;flex-wrap:wrap;gap:.55rem 1rem;padding:.8rem 0}
.summary span:first-child{font-weight:600;color:#233345}
.summary span:not(:first-child,:last-child){color:#526478}
.summary span:last-child{margin-left:auto}
.summary[aria-expanded=true]{box-shadow:inset 3px 0 #235cbb;padding-left:.65rem}
.pane{padding-block:1.25rem;scroll-margin:6rem}
.columns{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(0,1fr);gap:1.75rem;margin-top:.9rem}
.work{display:grid;gap:1rem;align-content:start;min-width:0}
summary{cursor:pointer;padding-block:.55rem}
details{border-bottom:1px solid #d8e1ea}
details p,li{padding-bottom:.7rem;white-space:pre-line;line-height:1.75;font-variant-numeric:tabular-nums}
.marked summary,li[aria-current]{font-weight:600;text-decoration:underline}
.result{padding-block:.65rem;color:#174637}
label{display:grid;margin-bottom:.75rem;gap:.3rem}
input,select{width:100%;max-width:100%;min-width:0;border:1px solid #94a3b8;border-radius:.35rem;min-height:44px;padding:.45rem}
@media(max-width:760px){.columns{grid-template-columns:minmax(0,1fr);gap:1rem}}
@media(prefers-reduced-motion:no-preference){
 .pane,details[open] p,form{animation:reveal .16s ease-out}
 @keyframes reveal{from{opacity:.4;transform:translateY(-2px)}to{opacity:1;transform:none}}
}
</style>
