<script setup>
import {computed,nextTick,onMounted,ref,watch} from 'vue'
import FlowMap from './BillingFlowMap.vue'
import StageCells from './BillingStageCells.vue'
import {columns} from '@/billing/stageSheet.mjs'
import {useBillingDraft} from '@/billing/useBillingDraft'

const props=defineProps({office:Object,guide:Object,busy:Boolean,error:String})
const emit=defineEmits(['send','back','reset','dismiss'])
const people=[
 {child_id:'a',display_name:'架空児童Ａ',days:'11/5・6 出席、11/10 欠席連絡あり'},
 {child_id:'b',display_name:'架空児童Ｂ',days:'11/5 出席'},
 {child_id:'c',display_name:'架空児童Ｃ（きょうだい）',days:'11/5 出席'},
 {child_id:'d',display_name:'架空児童Ｄ（きょうだい）',days:'11/6 出席'},
]
const first=computed(()=>props.office.actions[0]?.stage??9)
const number=ref(first.value)
const stage=computed(()=>props.office.flow[number.value-1])
const labels=computed(()=>columns[stage.value.key])
const actions=computed(()=>props.office.actions.filter(a=>a.stage===number.value))
const current=computed(()=>actions.value[0])
const saved=ref(null), detail=ref(''), modal=ref(), editing=ref(null), title=ref(), summary=ref()
const fields=ref([]), dirty=ref(false)
const difference=computed(()=>editing.value?.step==='grant' && fields.value[1]!=='' &&
 Number(fields.value[1])!==props.office.claims[editing.value.child][1])
const mayLeave=useBillingDraft(()=>dirty.value,()=>props.busy)
const has=id=>props.office.steps.includes(id)
const names=id=>people.find(r=>r.child_id===id)?.display_name
const yen=n=>n.toLocaleString('ja-JP')+'円'
const targets=computed(()=>people.filter(r=>{
 const a=editing.value
 if(!a)return false
 if(a.child!=='group')return r.child_id===a.child
 if(a.stage<3)return true
 return (a.stage===3)!==!!props.office.claims[r.child_id]
}))
const taskColumn={accept:1,paid:1,grant:2}
const taskText={accept:'結果を照合',paid:'保護者の入金を照合',grant:'国保連の入金を照合'}
const changed={close:[5],calc:[3],household:[2],finalize:[0,1,2],send:[2],accept:[1],invoice:[1],deliver:[2],paid:[1],grant:[1,2],notify:[1,2]}
const results={close:'4名の実績を締めました',calc:'4名を計算しました',household:'きょうだい2名は管理結果待ち',finalize:'2名のZIPを作成・2名を保留',send:'2名の送信を記録しました',accept:'受付済',invoice:'2名の請求書を作成しました',deliver:'2名の配布を記録しました',paid:'保護者入金済',grant:'国保連入金済',notify:'2名の通知を記録しました'}
function highlights(id){
 const a=saved.value
 if(!a||a.stage!==number.value||a.child!=='group'&&a.child!==id)return []
 if(a.stage===3&&props.office.claims[id])return []
 return changed[a.step]
}
function project(row){
 const id=row.child_id
 const claim=props.office.claims[id]
 const [guardian,grant]=claim||[]
 const ok=has('accept.'+id), paid=has('paid.'+id), given=has('grant.'+id)
 const text=({
  actual:[id==='a'?'3日':'1日','記録済','記録済','連携なし','保護者確認済み',has('close')?'締め済':'未締め'],
  calculation:[has('close')?'締め済':'未締め','自動検査済','確認済み',has('calc')?'計算済':'未計算'],
  cap:claim?['対象外','対象外','対象外']:['世帯管理','きょうだい2名',has('household')?'管理結果待ち':'要確認'],
  submission:[has('finalize')?'確定済':'共通 1件',has('finalize')?'確定済':'未確定',has('send')?'送信済':has('finalize')?'送信前':'確定待ち'],
  acceptance:[has('send')?'提出済':'未提出',ok?'受付済':'未記録','対象外','対象外'],
  guardian_invoice:[ok?'受付済':'受付前',has('invoice')?yen(guardian??0):'作成前',has('deliver')?'配布済':'配布前'],
  guardian_payment:[has('invoice')?yen(guardian??0):'作成前',paid?yen(guardian??0):'未記録','対象外'],
  grant:[has('send')?yen(grant??0):'未提出',given?yen(grant??0):'未記録',given?'記録済':'未記録'],
  proxy:[given?'記録済':'入金待ち',has('notify')?'交付済':given?'作成可':'入金待ち',has('notify')?'配布済':'記録前'],
 })[stage.value.key]
 const action=actions.value.find(a=>a.child===id)
 return text.map((value,i)=>action&&i===taskColumn[action.step]
  ?{tasks:[{key:action.step,child:id,title:taskText[action.step]}]}
  :{text:value,tone:highlights(id).includes(i)?'ok':undefined})
}
function select(n){
 number.value=n
 detail.value=''
}
function open(action){
 if(!action||props.busy)return
 emit('dismiss')
 editing.value=action
 fields.value=action.step==='grant'?['',String(props.office.claims[action.child][1])]:action.step==='send'?['','11月分.zip']:[]
 dirty.value=false
 nextTick(()=>modal.value.showModal())
}
function close(){
 if(!mayLeave())return
 modal.value.close()
 dirty.value=false
 editing.value=null
 emit('dismiss')
}
function submit(){
 if(props.busy)return
 const {stage,step,child}=editing.value
 emit('send',{op:'submit',course:props.office.key,period:props.office.period,stage,step,child,values:fields.value.map(String)})
}
watch(()=>props.office,async()=>{
 saved.value=editing.value
 if(modal.value.open)modal.value.close()
 editing.value=null
 dirty.value=false
 detail.value=''
 if(!saved.value)select(first.value)
 await nextTick()
 summary.value?.focus({preventScroll:true})
 summary.value?.scrollIntoView({block:'nearest'})
})
onMounted(()=>title.value.focus())
</script>
<template>
 <section class="month" data-testid="practice-month-board">
  <div class="tools">
   <button :disabled="busy" @click="$emit('back')">‹ 練習一覧に戻る</button>
   <h2 tabindex="-1" ref="title">請求ボード　2026年11月分</h2>
   <button :disabled="busy" @click="$emit('reset')">やり直す</button>
  </div>
  <FlowMap :flow="office.flow" :selected="stage.key" :guide="guide" :held="office.held?2:0"
   @select="key=>select(office.flow.findIndex(s=>s.key===key)+1)" />
  <div ref="summary" tabindex="-1" class="summary" role="status">
   <strong>{{number}}. {{stage.title}}</strong>
   <span v-if="office.finished">練習完了　交付済 2名・保留 2名</span>
   <span v-else-if="saved?.stage===number">{{names(saved.child)}} {{results[saved.step]}}</span>
   <span v-else-if="current?.step==='send'">ZIP作成済み・送信前</span>
   <span v-else-if="current&&current.child!=='group'">残り {{actions.length}}名</span>
   <span v-else-if="!current">{{stage.status==='complete'?'完了':stage.key==='cap'&&has('household')?'管理結果待ち':'この工程の作業はまだありません'}}</span>
  </div>
  <div class="sheet" :style="{'--n':labels.length}">
   <div class="line head"><span>児童</span><span v-for="label in labels" :key="label">{{label}}</span></div>
   <article v-for="row in people" :key="row.child_id">
    <div class="line" :class="{updated:highlights(row.child_id).length}">
     <button class="person" :aria-expanded="detail===row.child_id" @click="detail=detail===row.child_id?'':row.child_id">{{row.display_name}}<span class="block font-normal text-emerald-800">{{detail===row.child_id?'詳細を閉じる':'詳細'}}</span></button>
     <span v-if="!office.claims[row.child_id]&&number>3" class="hold">{{office.held?'保留中':'上限管理待ち'}}</span>
     <StageCells v-else :row="row" :projection="project(row)" :stage="stage.key" :disabled="busy"
       :saved-columns="highlights(row.child_id)" @begin="open(actions.find(a=>a.child===row.child_id))"/>
    </div>
    <div v-if="detail===row.child_id" class="detail">
     <p>{{row.days}}</p>
     <p>出席日の来所 15:30　退所 17:30</p>
     <p v-if="!office.claims[row.child_id]">きょうだいの管理結果が未着です。今回の提出は保留します。</p>
     <p v-else-if="has('calc')">保護者 {{yen(office.claims[row.child_id][0])}}　国保連 {{yen(office.claims[row.child_id][1])}}</p>
    </div>
   </article>
  </div>
  <details v-if="current?.step==='send'" class="detail">
   <summary class="cursor-pointer">提出用ZIPを確認（練習用）</summary>
   <p>11月分.zip　架空児童Ａ・Ｂ　国保連請求額 {{yen(office.claims.a[1]+office.claims.b[1])}}</p>
   <p>通常業務ではZIPをダウンロードし、外部の受付システムで送信します。</p>
  </details>
  <div class="bottom">
   <template v-if="current">
    <span>{{current.child==='group'?(current.stage<3?'対象 4名':'対象 2名'):names(current.child)}}</span>
    <button class="primary" :disabled="busy" @click="open(current)">{{current.title}}</button>
   </template>
   <button v-else-if="!office.finished" class="primary" @click="select(first)">{{first}}. {{office.flow[first-1].title}}へ</button>
   <button v-else class="primary" @click="$emit('back')">練習一覧に戻る</button>
  </div>
  <dialog ref="modal" aria-labelledby="month-operation" @cancel.prevent="close">
   <form v-if="editing" @submit.prevent="submit" @input="dirty=true">
    <h2 id="month-operation">{{editing.title}}</h2>
    <p class="muted">練習中　2026年11月分　対象 {{targets.length}}名</p>
    <div v-for="r in targets" :key="r.child_id" class="target">
     <b>{{r.display_name}}</b>
     <span v-if="editing.stage===1">{{r.days}}　15:30〜17:30</span>
     <span v-else-if="editing.stage===2">{{r.child_id==='a'?3:1}}日・締め済</span>
     <span v-else-if="editing.stage>=4">{{yen(office.claims[r.child_id][editing.stage>=8||editing.stage<=5?1:0])}} {{editing.stage>=8||editing.stage<=5?'国保連':'保護者負担'}}</span>
    </div>
    <template v-if="editing.step==='household'">
     <p>管理先に照会中です。結果票はまだ届いていません。</p>
     <label>この世帯の状況<select v-model="fields[0]" required><option :value="undefined" disabled>選択してください</option><option value="wait">管理結果待ち</option><option value="done">調整済み</option></select></label>
    </template>
    <template v-if="editing.step==='finalize'">
     <p>総合チェック　予約日時と利用実績の照合資料が不足（共通1件）</p>
     <label class="ack"><input type="checkbox" required v-model="fields[0]" true-value="yes" false-value=""/>未確認 1件を残して確定することを了承します</label>
     <p>今回の対象外　架空児童Ｃ・Ｄ（きょうだい）</p>
     <label>今回の提出ファイルに含めない理由（必須）
      <textarea required maxlength="200" v-model="fields[1]" placeholder="例　きょうだいの上限管理の確認待ち" rows="2"></textarea>
     </label>
    </template>
    <template v-if="editing.date">
     <p class="paper">練習資料　{{({send:'外部で送信済み・送信控え 11月分.zip',accept:'受付通知・受付完了',deliver:'請求書の配布台帳',paid:'保護者の入金台帳',grant:'国保連の支払通知',notify:'通知書の配布台帳'})[editing.step]}}　{{editing.date}}
      <b v-if="['paid','grant'].includes(editing.step)">{{yen(office.claims[editing.child][editing.step==='paid'?0:1])}}</b>
     </p>
     <label v-if="editing.step==='paid'">入金額（累計・円）<input v-model="fields[0]" type="number" min="0" required /></label>
     <label>{{['paid','grant'].includes(editing.step)?'入金日':['deliver','notify'].includes(editing.step)?'配布日':editing.step==='send'?'送信日':'受付日'}}
      <input type="date" v-model="fields[editing.step==='paid'?1:0]" required/>
     </label>
     <label v-if="editing.step==='send'">送信したZIP<select v-model="fields[1]" required><option>11月分.zip</option><option>10月分.zip</option></select></label>
     <label v-if="editing.step==='accept'" >受付結果<select v-model="fields[1]" required><option :value="undefined" disabled>選択してください</option><option value="accepted">受付完了・エラーなし</option><option value="error">受付エラーあり</option></select></label>
     <label v-if="editing.step==='grant'">この児童の入金額（円）<input v-model="fields[1]" type="number" min="0" required /></label>
     <label v-if="difference">請求額と入金額が異なる場合の理由<textarea rows="2" required maxlength="200"></textarea></label>
     <label v-if="['deliver','notify'].includes(editing.step)">配布方法・メモ（任意）<input type="text" maxlength="200"/></label>
    </template>
    <p v-if="error"  role="alert" class="text-red-800">{{error}}</p>
    <div class="bottom"><button type="button" :disabled="busy" @click="close">戻る</button>
     <button class="primary" type="submit" :disabled="busy">{{editing.submit}}</button>
    </div>
   </form>
  </dialog>
 </section>
</template>
<style scoped>
.month{padding-top:.6rem;font-size:.94rem}
h2{font-weight:700;font-size:1.15rem}
.tools,.summary,.bottom,.target{display:flex;align-items:center;flex-wrap:wrap;gap:.6rem 1rem;justify-content:space-between}
.tools,.summary{margin-bottom:.5rem}
.tools button,.person{color:var(--bill-action);min-height:44px}
.summary{margin-top:1.2rem;scroll-margin-top:9rem}
.summary span,.muted{color:#456258;font-size:.875rem}
.line{display:grid;grid-template-columns:1.6fr repeat(var(--n),minmax(0,1fr));align-items:center;gap:.4rem;min-height:3.8rem;border-bottom:1px solid #dbe6e0;padding:.4rem}
.head{font-size:.85rem;background:#edf5ef;text-align:center;min-height:2.8rem}
.person,.head span:first-child{text-align:left;font-weight:600}
.person span::after{content:'';display:inline-block;width:.45rem;height:.45rem;margin:0 .5rem .1rem;border:solid currentColor;border-width:1.5px 1.5px 0 0;transform:rotate(45deg)}
.person[aria-expanded=true] span::after{transform:rotate(135deg)}
.updated{background:#eef8f4}
.hold{color:#86470f;grid-column:2/-1}
article:has(>.detail){background:#f0f7f3;box-shadow:inset 3px 0 var(--bill-action);padding-bottom:1rem}
article:has(>.detail) .line{border-bottom:0}
.detail{padding:1rem;border:1px solid #d7e6de;background:white;border-radius:1rem;margin-inline:clamp(.875rem,3vw,2.75rem) .75rem;box-shadow:0 3px 10px -5px rgb(21 69 52 / .17)}
.detail p+p{margin-top:.375rem}
.bottom{margin-top:1rem;justify-content:flex-end}
button{min-height:44px}
.primary{background:var(--bill-action);color:white;border-radius:10px;padding:.65rem 1rem;font-weight:600}
dialog{width:min(94vw,34rem);padding:1.3rem;border-radius:14px;margin:auto;max-height:92dvh}
dialog::backdrop{background:#1a2c3980}
form{display:grid;gap:.8rem}
.target{padding-bottom:.45rem;border-bottom:1px solid #dbe6e0}
.paper{background:#eff6f2;padding:.8rem}
label{display:grid;gap:.35rem;min-width:0}
label.ack{display:flex;align-items:center;gap:.6rem}
textarea,input:not([type=checkbox]),select{width:100%;min-width:0;border:1px solid #a9bbb4;border-radius:8px;min-height:44px}
@media(max-width:767px){
 .line{grid-template-columns:repeat(2,minmax(0,1fr));gap:.125rem}
 .head{display:none}
 .person,.hold{grid-column:1/-1}
 .tools h2{order:1;width:100%}
}
</style>
