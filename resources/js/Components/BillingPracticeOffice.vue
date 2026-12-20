<script setup>
import {computed,ref,nextTick,onMounted,watch} from 'vue'
import {useBillingDraft} from '@/billing/useBillingDraft'

const props=defineProps({office:Object,assignment:Object,busy:Boolean,error:String})
const emit=defineEmits(['send','back','reset','dismiss'])
const stage=['','実績','計算','上限管理','確定・提出','受付・審査','保護者請求','保護者入金','国保連入金','代理受領通知']
const impacts={
 close:'実績を固定し、計算の基準にします。',hold:'利用日は残し、自治体の回答まで請求を保留します。',
 days:'誤って算定対象に含めた日だけを除外します。原簿は残ります。',
 track:'回答が届くまで、この児童の確定を保留します。',
 finalize:'明細を固定します。ファイルはまだ作成されません。',
 refinal:'訂正後の明細を固定します。元の請求は履歴に残ります。',
 send:'控えと照合し、受付待ちにします。',resend:'返戻分を再受付待ちにします。',
 paid:'保護者の未収残高に反映します。',grant:'給付の入金が確認できると通知に進めます。',
 back:'返戻理由を残し、証の訂正に戻ります。',notify:'給付費の代理受領を知らせた記録を残します。'
}
const rowId=ref(''),choice=ref(''),value=ref(''),notice=ref('')
const heading=ref(),form=ref(),message=ref(),result=ref()
const selected=computed(()=>props.office.rows.find(r=>r.id===rowId.value))
const action=computed(()=>props.office.actions[choice.value])
const remaining=computed(()=>props.office.rows.filter(r=>!r.settled))
const mixed=computed(()=>props.office.key==='mixed_team')
const mayLeave=useBillingDraft(()=>value.value!=='',()=>props.busy)
function clear(){
 choice.value=''
 value.value=''
 emit('dismiss')
}
function change(id){
 if(!mayLeave())return
 clear()
 notice.value=''
 const closing=id===rowId.value
 rowId.value=closing?'':id
  nextTick(()=>{
  const button=document.getElementById('team-'+id)
  if(closing)button?.focus()
  else button?.scrollIntoView({block:'start'})
 })
}
function pick(key){
 if(!mayLeave())return
 clear()
 notice.value=''
 choice.value=key
 nextTick(()=> (key?form.value?.querySelector('input,button'):document.querySelector('[data-operation]'))?.focus())
}
function send(advance=false){
 if(props.busy||(!advance&&!action.value))return
 emit('send',{op:'submit',step:advance?'advance':choice.value,course:props.office.key,
  period:'2026-07',stage:advance?0:action.value[0],child:advance?'office':rowId.value,
  values:advance||!action.value[2]?[]:[String(value.value)]})
}
function back(){if(mayLeave())emit('back')}
function restart(){if(mayLeave())emit('reset')}
watch(()=>props.office,(office,old)=>{
 const label=old.rows.find(r=>r.id===rowId.value)?.name
 const event=office.date!==old.date
 notice.value=event?'日付が変わりました。届いた資料を確認してください。':
  action.value?label+'　'+action.value[1]+' → '+selected.value.status:''
 if(event||!notice.value||office.finished||selected.value?.settled)rowId.value=''
 clear()
 nextTick(()=>(notice.value?result:heading).value?.focus())
})
watch(()=>props.error,async text=>{if(text){await nextTick();message.value?.focus()}})
onMounted(()=>heading.value?.focus())
</script>
<template>
<section class="office py-4" data-testid="office">
 <nav class="flex items-center gap-3 text-sm" aria-label="パンくず">
  <button class="text-blue-800" :disabled="busy" @click="back">練習一覧に戻る</button>
  ／ <span aria-current="page">{{assignment.group}}</span>
 </nav>
 <div class="flex flex-wrap justify-between items-baseline gap-2 my-2">
  <h2 ref="heading" tabindex="-1" class="text-xl">{{assignment.title}}</h2>
  <span>2026年7月分　現在 {{office.date}}</span>
 </div>
 <p v-if="!office.finished">{{mixed?'提出準備を引き継ぎました。進められる児童を処理し、回答待ちと保留先を整理してください。':'2人分の原簿が届きました。実績の照合から入金・通知まで担当してください。'}}</p>
 <details class="text-sm my-2"><summary>9工程と担当の範囲</summary>
  <p class="py-2">1 実績 → 2 計算 → 3 該当時だけ上限管理 → 4 確定・提出 → 5 受付・審査</p>
  <p>6 請求 → 7 保護者入金と、8 国保連入金 → 9 通知は別に管理します。</p>
  <p v-if="mixed">今回は支払決定または返戻分の再受付まで。自治体への照会は保留で引き継げます。</p>
 </details>
 <div class="flex flex-wrap gap-3 my-3 items-center justify-between">
  <strong v-if="!office.finished">対応中 {{remaining.filter(r=>!r.wait).length}}人　回答・資料待ち {{remaining.filter(r=>r.wait).length}}人　保留 {{office.rows.filter(r=>r.held).length}}人</strong>
  <strong v-else class="text-emerald-800">担当演習完了</strong>
  <button v-if="office.canAdvance" class="billing-secondary" :disabled="busy||!!choice" @click="send(true)">{{office.event}}の資料を受け取る</button>
 </div>
 <p v-if="error&&!selected" role="alert" class="text-red-800">{{error}}</p>
 <p v-if="notice" ref="result" tabindex="-1" role="status" class="text-emerald-800 py-2" data-testid="team-result" style="margin-block: 1rem; width:fit-content">{{notice}}</p>
 <p v-if="office.finished" class="mb-4">{{mixed?'再受付分は審査待ちです。保留分は自治体の回答後に元の利用月で再確認します。支払決定分は入金照合へ。':'2人とも保護者と国保連の入金を照合し、通知書の配布まで記録しました。'}}</p>
 <div class="grouping border-y">
  <div class="case-row table-heading text-sm text-slate-600 border-b" aria-hidden="true">
   <span>児童</span><span>工程</span><span>現在の状況</span><span>個別対応</span>
  </div>
  <article v-for="row in office.rows" :key="row.id" :aria-label="row.name" class="border-b last:border-0">
   <button type="button" class="case-row" :id="'team-'+row.id" :aria-expanded="rowId===row.id" :aria-controls="rowId===row.id?'record-'+row.id:undefined" @click="change(row.id)" :disabled="busy">
    <strong>{{row.name}}</strong><span>{{row.stage}} {{stage[row.stage]}}</span>
    <span>{{row.status}}</span>
    <span :class="row.wait||row.held?'text-amber-900':row.settled?'text-slate-600':'text-blue-800'">{{row.held?'保留':row.wait||(row.settled?'担当分完了':'資料を照合')}} {{rowId===row.id?'−':'＋'}}</span>
   </button>
   <div v-if="rowId===row.id" :id="'record-'+row.id" class="case-detail" @keydown.esc.prevent="change(row.id)">
    <div>
     <h3 class="mb-2">7月分　{{row.name}}さんの資料</h3>
     <dl><div v-for="(v,k) in row.paper" :key="k" class="border-b py-2"><dt class="text-slate-600 text-sm">{{k}}</dt><dd>{{v}}</dd></div></dl>
     <details v-if="row.done.length" class="text-sm mt-3"><summary>操作履歴</summary><ol><li v-for="key in row.done" :key="key">{{office.actions[key][1]}}</li></ol></details>
    </div>
    <div>
     <template v-if="row.actions.length">
      <h3 class="mb-2">この児童に必要な操作</h3>
      <div v-if="!choice" class="grid gap-2">
       <button type="button" class="billing-secondary text-left" v-for="key in row.actions" :key="key" :disabled="busy" :data-operation="key" @click="pick(key)">{{office.actions[key][0]}}　{{office.actions[key][1]}}</button>
      </div>
      <form v-else :ref="el=>form=el" @submit.prevent="send()">
       <p>7月分 ／ {{row.name}}　{{action[1]}}</p>
       <label v-if="action[2]" class="block my-3">{{action[2]}}<input v-model="value" class="block mt-1" :type="action[3]" required :disabled="busy" maxlength="32" /></label>
       <p v-if="impacts[choice]" class="my-2 text-sm">{{impacts[choice]}}</p>
       <div class="flex gap-3 flex-wrap mt-3">
        <button type="submit" class="primary" :disabled="busy">{{action[1]}}</button>
        <button type="button" :disabled="busy" @click="pick('')">選び直す</button>
       </div>
      </form>
      <details class="my-3 text-sm"><summary>ヒントを見る</summary>{{row.hint}}</details>
     </template>
     <p v-else-if="row.wait">次の資料が届くまで、ほかの児童を進められます。</p>
     <p v-else-if="row.held">回答を受けた職員に、原本と利用日数の再確認を引き継ぎます。</p>
     <p v-if="error" role="alert" tabindex="-1" :ref="el=>message=el" class="text-red-800 py-2">{{error}}</p>
     <button class="text-blue-800" :disabled="busy" @click="change(row.id)">児童一覧へ戻る</button>
    </div>
   </div>
  </article>
 </div>
 <button :disabled="busy" class="my-3 text-sm text-slate-600" @click="restart">この担当演習をやり直す</button>
</section>
</template>
<style scoped>
.office button,.office summary{min-height:44px}
summary{cursor:pointer;color:#164c9c;padding-block:.65rem}
.office .case-row{display:grid;width:100%;grid-template-columns:1fr 1fr 2fr 1.2fr;align-items:center;gap:.65rem;padding:1rem .6rem;text-align:left}
.case-row[aria-expanded=true]{background:#f2f6fc;box-shadow:inset 3px 0 var(--bill-action)}
.case-detail{display:grid;grid-template-columns:1.4fr 1fr;gap:2rem;padding:1.1rem}
.office input{width:12rem;max-width:100%}
.primary{background:var(--bill-action);color:white;padding:.6rem 1rem;border-radius:6px}
.office :focus-visible{outline:2px solid var(--bill-action);outline-offset:3px}
.office :is(button,input,summary,[tabindex]){scroll-margin-block:9rem 2rem}
@media(max-width:700px){.office .table-heading{display:none}.office .case-row{grid-template-columns:1fr 1fr}.case-detail{grid-template-columns:minmax(0,1fr);gap:1rem;padding:.75rem .25rem}}
</style>
