<script setup>
import {computed,ref,nextTick,onMounted,onBeforeUnmount} from 'vue'
import {Link} from '@inertiajs/vue3'
import {billingText} from '@/billing/text'
import {columns} from '@/billing/stageSheet.mjs'
import {useBillingDraft} from '@/billing/useBillingDraft'
import {prompts,takeaways} from '@/billing/practicePrompts.mjs'
import {checks,pairFor} from '@/billing/practicePairs.mjs'
import PracticePaper from '@/Components/BillingPracticePaper.vue'
import FlowMap from '@/Components/BillingFlowMap.vue'
import StageCells from '@/Components/BillingStageCells.vue'
import TimeInput from '@/Components/TimeInput.vue'
import '../../css/billing.css'

const emit=defineEmits(['ready'])
const props=defineProps({guide:Object,copy:Object,returnUrl:String})
const t=key=>billingText(props.copy,key)
const data=ref(null), busy=ref(false), error=ref(''), stopped=ref(false)
const editing=ref(false), values=ref([]), hints=ref(0)
const expanded=ref(false), paperDialog=ref(null)
const work=ref(null), period=ref(''), child=ref(''), message=ref(null), panel=ref(null), fieldset=ref(null)
const catalog=computed(()=>data.value?.catalog||{})
const lesson=computed(()=>data.value?.lesson)
const active=computed(()=>catalog.value[lesson.value?.key])
const next=computed(()=>Object.keys(catalog.value).find(k=>catalog.value[k].active)
  ||Object.keys(catalog.value).find(k=>!catalog.value[k].completed))
const stage=computed(()=>lesson.value?.flow?.[lesson.value.stage-1])
const labels=computed(()=>columns[stage.value?.key]||[])
const groups=computed(()=>[...new Set(Object.values(catalog.value).map(c=>c.group))])
const grouped=group=>Object.entries(catalog.value).filter(([,c])=>c.group===group)
const person=computed(()=>children.find(c=>c.child_id===lesson.value.child))
const defaults=()=>lesson.value.fields.map(f=>f.initial)
const selected=ref(null)
const guideOn=ref(false)
const prompt=computed(()=>prompts[lesson.value?.id])
const match=computed(()=>lesson.value?.comparison)
const aligned=computed(()=>lesson.value && active.value.month===period.value && lesson.value.child===(lesson.value.alternate?'hinata':'sora'))
const pair=computed(()=>guideOn.value && aligned.value ? pairFor(match.value,lesson.value.paper,selected.value) : null)
const registry=computed(()=>[match.value.title,match.value.headers,match.value.points.map(point=>point[2])])
const statement=computed(()=>lesson.value.paper[0]==='請求明細書')
const amounts=computed(()=>Object.fromEntries(lesson.value.paper[2].map(([name,,amount])=>[name,amount])))
const bench=ref(null)
const hintText=computed(()=>{
 const s=lesson.value
 if(!aligned.value)return '資料上部の利用月と、一覧上の選択月を合わせてください。'
 if(hints.value===1)return person.value.display_name+'さんの「'+labels.value[s.column]+'」と資料「'+s.paper[0]+'」の'+(pair.value?.label||'該当欄')+'を探します。'
 if(hints.value===2)return prompt.value.tip
 const fields=s.fields.filter(f=>f.type!=='optional').map(f=>f.label).join('・')
 return (editing.value?'':'一覧で「'+prompt.value.open+'」を開き、')+(fields?'「'+fields+'」を資料に合わせて':'対象の月と児童を確かめて')+'「'+s.submit+'」を押します。'
})
function showPair(index){
 selected.value=index
 guideOn.value=true
 nextTick(()=>{
  if(!pair.value)return
  const target=bench.value?.querySelector('[data-match]')
  if(target)target.scrollIntoView({block:'nearest'})
 })
}
function toggleGuide(){
 if(guideOn.value)guideOn.value=false
 else showPair(selected.value??match.value.focus)
}
function processing(){
 if(!busy.value)return ''
 if(!lesson.value||lesson.value.finished)return '練習を準備中…'
 if(editing.value)return lesson.value.submit+' ・ 処理中…'
 return '練習を読み込み中…'
}
const mayLeave=useBillingDraft(()=>editing.value&&values.value.some((x,i)=>x!==defaults()[i]),()=>busy.value)
const children=[
 {child_id:'sora',display_name:'青木 そら'},
 {child_id:'hinata',display_name:'白井 ひなた'}
]
const actionName=item=>item.active?'続きから再開':item.completed?'復習する':'練習を始める'
const move=async el=>{
 await nextTick()
 el.value?.focus({preventScroll:true})
 el.value?.scrollIntoView({block:'center'})
}
const help=ref(null), saved=ref(null)
function showHint(){
 hints.value++
 if(hints.value===1&&!guideOn.value&&aligned.value){selected.value=match.value.focus;guideOn.value=true}
 if(hints.value===3)move(help)
}
function resetForm(){
 editing.value=false
 values.value=[]
 hints.value=0
 error.value=''
}
function feedback(text){
 error.value=text
 move(message)
}
async function request(body){
 if(busy.value)return
 busy.value=true
 try {
  const response=await window.axios({
   url:route('practice.lab'), method:body?'post':'get',
   headers:{Accept:'application/json','X-Ucrm-Practice':'1'},
   data:body?{...body,version:data.value.version}:undefined,
   timeout:15000
  })
  if(!response.data?.version||!response.data?.catalog)throw Error('Invalid response')
  expanded.value=false
  data.value=response.data
  if(body && lesson.value){
   period.value=lesson.value.id==='release'&&!lesson.value.review?'2026-07':active.value.month
   child.value=lesson.value.review?lesson.value.child:''
   selected.value=match.value?.focus
   guideOn.value=!lesson.value.alternate&&lesson.value.key!=='ordinary'
  }
  stopped.value=false
  resetForm()
  if(body){
   if(lesson.value?.review){
    await move(saved)
    document.querySelector('[data-testid=practice-continue]')?.scrollIntoView({block:'nearest'})
   }
   else if(body.op==='verify' && !lesson.value?.finished)move(work)
   else move(panel)
  }
  else emit('ready')
 }catch(e){
  const status=e.response?.status
  if(status===422&&e.response.data.error){
   const field=lesson.value.fields.findIndex(f=>e.response.data.error.includes('「'+f.label+'」'))
   const index=match.value.points.findIndex(point=>point[3].includes(field))
   if(index>=0 && guideOn.value)selected.value=index
   feedback(e.response.data.error)
  }else{
   stopped.value=true
   resetForm()
   data.value=null
   feedback([401,403,419].includes(status)?'ログイン状態か権限が変わりました。操作を中止しました。':
    status===409?'別の画面で練習が更新されました。保存済みの状態を読み直してください。':
    '練習の状態を確認できません。操作を中止しました。再読み込みで保存状態を確認してください。')
  }
 }finally{busy.value=false}
}
function open(key){
 request({op:catalog.value[key].active?'resume':'start',course:key})
}
function reset(op,key){
 const effect=op==='clear'?'この練習の完了記録だけを消します。途中の操作と自己チェックは残ります。':
  'この練習の途中経過を消し、最初からやり直します。完了記録と自己チェックは残ります。'
 if(mayLeave()&&window.confirm('「'+catalog.value[key].title+'」\n'+effect+'\n実行しますか？'))request({op,course:key,confirmed:true})
}
function choose(key){
 if(key!==stage.value.key)feedback('今回は「'+stage.value.title+'」の工程です。この工程の対象欄で資料を照合してください。')
 else {
  error.value=''
  const el=fieldset.value?.querySelector('input,select,textarea,[type=submit]')||document.querySelector('[data-task^="exercise-"]')||saved.value||document.querySelector('#practice-month')
  el?.focus()
  el?.scrollIntoView({block:'center'})
 }
}
function projection(row){
 const s=lesson.value
 return labels.value.map((_,i)=>{
  if(row.child_id!==s.child)return i===s.column && !s.review?{tasks:[{key:'other',title:'練習対象外',child:row.child_id}]}:{text:i===s.column?'練習対象外':'—'}
  if(i===s.column&&!s.review)return {tasks:[{child:row.child_id,key:'exercise-'+s.id,title:[match.value.date,prompt.value.open].filter(Boolean).join(' '),mode:s.issue?'issue':'exercise'}]}
  const changed=s.review && i in s.results.at(-1).after
  return {tone:changed?'ok':undefined,text:s.context[i]}
 })
}
function begin(task){
 if(busy.value||editing.value)return
 error.value=''
 if(task.child!==lesson.value.child)return feedback('この児童は練習対象外です。資料にある児童名を確認しましょう。変更はありません。')
 child.value=task.child
 if(match.value.date)selected.value=match.value.focus
 editing.value=true
 values.value=defaults()
 nextTick(()=>{
  const field=fieldset.value?.querySelector('input,select,textarea,[type=submit]')
  field?.focus({preventScroll:true})
  fieldset.value?.scrollIntoView({block:'center'})
  field?.scrollIntoView({block:'nearest'})
 })
}
function cancel(){
 if(!mayLeave())return
 resetForm()
 nextTick(()=>document.querySelector('[data-task^="exercise-"]')?.focus())
}
function pause(){
 if(!mayLeave())return
 resetForm()
 data.value.lesson=null
 move(panel)
}
function save(){
 const s=lesson.value
 // Acknowledge the change displayed in the sheet without transcribing it.
 const answers=s.review?[s.current]:values.value.map(v=>String(v??''))
 const missing=s.review?-1:answers.findIndex((v,i)=>v===''&&s.fields[i].type!=='optional')
 if(missing>=0)return feedback('「'+s.fields[missing].label+'」が未入力です。'+s.paper[0]+'を確認してください。')
 request({op:s.review?'verify':'submit',course:s.key,child:child.value,period:period.value,stage:s.stage,step:s.id,values:answers})
}
function restore(e){if(e.persisted)window.location.reload()}
onMounted(()=>{request();window.addEventListener('pageshow',restore)})
onBeforeUnmount(()=>window.removeEventListener('pageshow',restore))
</script>

<template>
 <div class="workspace-shell billing-ui lab min-h-screen">
  <header class="lab-bar border-b bg-white">
   <div class="wrap flex flex-wrap items-center gap-3 py-3">
    <span class="rounded bg-emerald-800 px-3 py-1 text-sm font-semibold text-white" data-testid="practice-mode">{{t('practice_mode')}}</span>
    <h1 class="text-lg font-semibold">{{t('page_title')}}</h1>
    <Link :href="returnUrl" data-testid="practice-back" class="billing-secondary ml-auto">{{t('practice_back')}}</Link>
   </div>
  </header>
  <main id="main-content" class="wrap pb-14">
   <div v-if="stopped" class="mt-8">
    <p ref="message" tabindex="-1" role="alert" class="text-red-800">{{error}}</p>
    <button class="billing-secondary mt-3" @click="request()">練習を読み直す</button>
   </div>
   <p v-else-if="!data" role="status" class="py-8">あなたの練習を準備しています…</p>
   <template v-else>
    <div v-show="!lesson" class="pt-6">
     <h2 :ref="e=>{if(e&&!lesson)panel=e}" tabindex="-1" class="text-xl">練習を選ぶ</h2>
     <p class="mt-2 text-sm">{{t('practice_scope')}}</p>
     <p class="mt-1 text-sm">初めての方は「請求ボードの基本操作」から。完了後は別の事例に挑戦できます。</p>
     <p class="text-sm text-slate-600" data-testid="experience-private-note">{{t('private_note')}}</p>
     <section v-for="group in groups" :key="group" class="group">
      <h3>{{group}}</h3>
      <ul class="divide-y border-y">
      <li v-for="([key,course]) in grouped(group)" :key="key" :data-course="key" :class="{recommended:key===next}" class="course">
       <span aria-hidden="true" class="text-sm tabular-nums text-slate-500">{{String(Object.keys(catalog).indexOf(key)+1).padStart(2,'0')}}</span>
       <div>
        <h4>{{course.title}} <span v-if="key===next" class="ml-1 text-xs font-medium text-blue-800">{{course.active?'前回の続き':'おすすめ'}}</span></h4>
        <p class="mt-1 text-sm text-slate-600">{{course.goal}}</p>
       </div>
       <span class="state text-sm" :class="course.completed?'text-emerald-800':'text-slate-600'">{{course.active?(course.completed?'復習中':'練習中'):course.completed?'✓ 完了':'未練習'}}</span>
       <button type="button" :aria-label="course.title+' '+actionName(course)" :class="key===next?'primary':'billing-secondary'" :disabled="busy" @click="open(key)">{{actionName(course)}}</button>
      </li>
     </ul>
     </section>
     <details v-if="Object.values(catalog).some(c=>c.completed)" class="mt-5 text-sm">
      <summary class="cursor-pointer py-2">完了記録の管理</summary>
      <div v-for="(c,k) in catalog" :key="k">
       <div v-if="c.completed" class="flex flex-wrap items-center justify-between gap-3 border-t py-2">
        {{c.title}}<button class="billing-secondary" :disabled="busy" @click="reset('clear',k)">この完了記録を消す</button>
       </div>
      </div>
     </details>
     <slot />
    </div>
    <section v-if="lesson" data-testid="practice-board" class="pt-4">
     <nav class="flex flex-wrap items-center gap-2 text-sm text-slate-600" aria-label="パンくず">
      <button class="py-2 text-blue-800" :disabled="busy" @click="pause">練習一覧に戻る</button>
      ／ {{active.group}} ／ <span aria-current="page">{{lesson.finished?'振り返り':stage.title}}</span>
     </nav>
     <div class="my-3" role="status">
      <h2 :ref="e=>{if(e&&lesson)panel=e}" tabindex="-1" class="text-xl w-fit">{{lesson.finished?'練習完了　':''}}{{active.title}}</h2>
      <p v-if="lesson.finished" class="mt-1">{{active.goal}}</p>
      <p v-else class="text-sm text-slate-600">{{lesson.key==='ordinary'?'自分で一か月を通して操作':lesson.alternate?'自分で照合':'ガイド付き練習'}} ／ 架空の記録のみ</p>
      <p v-if="lesson.alternate" class="text-sm text-blue-800">応用事例　{{person.display_name}}さん</p>
     </div>
     <template v-if="lesson.finished">
      <p class="mt-5 font-medium text-emerald-800">{{person.display_name}}さんの練習記録に反映しました。</p>
      <ol class="my-4 divide-y border-y">
       <li v-for="item in lesson.results" :key="item.text" class="py-3">○　{{item.text}}</li>
      </ol>
      <h3>覚えておくこと</h3>
      <p class="my-2">{{takeaways[lesson.key]}}</p>
      <p class="text-sm text-slate-600">実務では原本と対象月・児童を再確認し、不一致があれば処理を止めてください。</p>
      <p v-if="next" class="mt-5">次の目標　{{catalog[next].goal}}</p>
      <p class="text-sm text-slate-600">この場面の操作結果を記録しました。実務の確認や資格判定には使いません。</p>
      <button v-if="next" type="button" class="primary mt-5" :disabled="busy" @click="open(next)">次の練習へ　{{catalog[next].title}}</button>
      <button v-if="!lesson.alternate" class="billing-secondary mt-5 ml-2" :disabled="busy" @click="request({op:'variant',course:lesson.key})">別の事例で練習</button>
     </template>
     <template v-else>
      <button type="button" :class="{short:lesson.key!=='ordinary'}" class="flow-toggle text-sm text-blue-800" :aria-expanded="expanded" aria-controls="lesson-map" @click="expanded=!expanded">{{expanded?'全工程を閉じる':'全9工程を見る'}}</button>
      <div id="lesson-map" :class="{'map-compact':!expanded,short:lesson.key!=='ordinary'}">
       <FlowMap :guide="guide" :flow="lesson.flow" :selected="stage.key" @select="choose" />
      </div>
      <div class="billing-sheet mt-4 pt-4">
       <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 ref="work" tabindex="-1">{{lesson.stage}}. {{stage.title}}</h3>
        <label class="text-sm" for="practice-month">利用月
         <select id="practice-month" class="ml-2 min-h-[44px]" v-model="period" :disabled="busy||editing||lesson.review" @change="error=''">
          <option v-for="m in ['2026-06','2026-07','2026-08']" :key="m">{{m}}</option>
         </select>
        </label>
       </div>
       <div v-if="period===active.month && !editing" :style="{'--n':labels.length}" data-testid="practice-sheet">
        <div class="line sheet-header hidden md:grid"><span>児童</span><span v-for="label in labels" :key="label">{{label}}</span></div>
        <article v-for="row in children" :key="row.child_id" class="line sheet-row grid border-b" :aria-label="row.display_name">
         <strong>{{row.display_name}}</strong>
         <StageCells :stage="stage.key" :row="row" :projection="projection(row)" :disabled="busy" @begin="begin" />
        </article>
       </div>
       <div v-if="aligned" class="flex flex-wrap items-center justify-between gap-x-3 py-2">
        <p class="instruction"><strong>{{person.display_name}}</strong> さん　{{match.date||''}}
         {{lesson.review ? (statement?'明細と根拠を見比べてください。':'一覧の ○ で反映内容を確認してください。') : editing && lesson.id==='close'?'全日一致したら、実績を締めてください。':prompt.task}}
        </p>
        <button type="button" class="text-sm text-blue-800" :aria-expanded="guideOn" @click="toggleGuide">{{guideOn?'ガイドを閉じる':'確認箇所を見る'}}</button>
       </div>
       <section v-if="aligned&&guideOn" aria-label="照合ガイド" class="guide">
        <div v-if="match.points.length>1&&!match.date" class="flex flex-wrap gap-x-1" role="group" aria-label="比較する項目">
         <button v-for="([name],i) in match.points" :key="name" type="button" :aria-pressed="selected===i" @click="showPair(i)">{{name}}</button>
        </div>
        <p v-if="pair" role="status">比較中　{{pair.label}}　{{statement ? checks[pair.label] : prompt.rule}}
         <span v-if="statement">違えば確定せず、実績と条件を見直します。</span>
        </p>
        <p v-else role="status">対応する記録を特定できません。対象の月と資料を確認してください。</p>
       </section>
       <dialog v-if="editing" ref="paperDialog" aria-label="照合資料" class="max-w-lg w-11/12 rounded-md p-3">
        <div class="flex items-center justify-between gap-2">
         <span class="text-emerald-800">練習中</span>
         <button type="button" autofocus class="text-blue-800" @click="paperDialog.close()">入力に戻る</button>
        </div>
        <PracticePaper :paper="lesson.paper" :person="person.display_name" :month="active.month" :selected="pair?.source" />
       </dialog>
       <div class="bench" ref="bench">
        <PracticePaper :paper="lesson.paper" :person="person.display_name" :month="active.month" :selected="pair?.source" data-testid="practice-paper" />
        <PracticePaper v-if="aligned" :paper="registry" :person="person.display_name" :month="active.month" :selected="[pair?.record]" record data-testid="practice-register" />
        <div v-else role="status" class="my-4 text-amber-900">この月に対象の記録はありません。資料の利用月を選び直してください。</div>
       </div>
       <p v-if="statement" class="equation">総費用額 {{amounts.総費用額}} ＝ 国保連 {{amounts.国保連請求}} ＋ 保護者 {{amounts.保護者負担}}</p>
       <p v-if="aligned&&!lesson.review&&lesson.paper[0]!=='出欠原簿'" class="my-2 text-sm text-slate-700">{{lesson.current}}</p>

       <div class="work-area">
         <form v-if="editing" ref="fieldset" class="space-y-3" @submit.prevent="save">
          <div class="flex flex-wrap items-center justify-between gap-2">
           <h4>{{lesson.fields.length?'入力':'実行前の確認'}}　{{period}} ／ {{person.display_name}} {{match.date||''}}</h4>
           <button type="button" class="paper-link billing-secondary" @click="paperDialog.showModal()">資料を見直す</button>
          </div>
          <div v-if="lesson.fields.length" class="fields">
           <label v-for="(field,i) in lesson.fields" :key="field.label" :data-compare="pair?.fields.includes(i)||undefined" :class="{wide:['checkbox','reason','optional'].includes(field.type)}">
            <template v-if="field.type==='checkbox'">
             <input type="checkbox" true-value="yes" false-value="" v-model="values[i]" required :disabled="busy" />{{field.label}}
            </template>
            <template v-else>
             {{field.label}}
             <select v-if="Array.isArray(field.type)" v-model="values[i]" :disabled="busy" :aria-label="field.label">
              <option value="">選んでください</option>
              <option v-for="option in field.type" :key="option" :value="option">{{option}}</option>
             </select>
             <TimeInput v-else-if="field.type==='time'" v-model="values[i]" :disabled="busy" :aria-label="field.label" />
             <textarea v-else-if="field.type==='reason'" v-model="values[i]" rows="2" maxlength="60" :disabled="busy" :aria-label="field.label" />
             <input v-else :type="field.type==='optional'?'text':field.type" v-model="values[i]" :aria-label="field.label"
              :disabled="busy" maxlength="60" autocomplete="off" />
            </template>
           </label>
          </div>
          <p class="text-sm">{{prompt.effect}}</p>
          <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
           <button type="submit" class="primary" :disabled="busy">{{lesson.submit}}</button>
           <button type="button" class="text-sm text-blue-800" :disabled="busy" @click="cancel">保存せずに一覧へ戻る</button>
          </div>
         </form>
         <div v-else-if="lesson.review" class="outcome" data-testid="practice-saved">
          <h4 ref="saved" role="status" tabindex="-1">{{lesson.id==='calculate'?'自動処理完了（模擬）':'練習記録を保存しました'}}　{{lesson.current}}</h4>
          <p>{{prompt.after}}</p>
          <button class="primary mt-4" data-testid="practice-continue" :disabled="busy" @click="save">{{lesson.next?'次へ　'+prompts[lesson.next].open:'振り返りへ進む'}}</button>
         </div>
         <p v-if="busy" role="status">{{processing()}}</p>
         <p v-if="error" ref="message" role="alert" tabindex="-1" class="my-3 text-red-800">{{error}}</p>
         <div v-if="!lesson.review" class="mt-2 text-sm">
          <button v-if="hints<3" type="button" class="text-blue-800" @click="showHint">{{['ヒントを見る','判断方法を見る','操作方法を見る'][hints]}}</button>
          <p v-if="hints" tabindex="-1" ref="help" role="status" class="hint">{{hintText}}</p>
         </div>
        </div>
       <div class="mt-5 flex flex-wrap items-start justify-between gap-3 border-t text-sm">
        <details v-if="lesson.results.length" class="py-3"><summary>ここまでの操作結果</summary>
         <p v-for="item in lesson.results" :key="item.id" class="py-1">○ {{item.text}}</p>
        </details>
        <button class="ml-auto text-slate-600" :disabled="busy" @click="reset('restart',lesson.key)">この練習を最初からやり直す</button>
       </div>
      </div>
     </template>
    </section>
   </template>
  </main>
 </div>
</template>
<style scoped>
.wrap {max-width:68rem;margin:auto;padding-inline:1.5rem;overflow-wrap:anywhere}
.lab-bar {position:sticky;top:0;z-index:20}
.lab h2[tabindex="-1"]:focus-visible{outline-width:2px;width:fit-content}
.course {display:grid;grid-template-columns:2rem minmax(0,1fr) 6rem 9rem;align-items:center;gap:1rem;padding:1rem}
.recommended {background:#f5f8ff;box-shadow:inset 3px 0 var(--bill-action)}
.primary {background:var(--bill-action);color:white;border-radius:6px;font-size:.9375rem;padding:.65rem 1rem;font-weight:600}
.course button {justify-content:center}
button {min-height:44px}
button:disabled {opacity:.6}

.line {grid-template-columns:1.45fr repeat(var(--n),minmax(0,1fr));align-items:center;text-align:center;padding:.65rem;font-size:.875rem}
.line :deep([data-task="other"]){background:transparent;color:var(--bill-muted)}
.line > :first-child {text-align:left}
.fields {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,14rem),1fr));gap:1rem}
.fields label {display:grid;min-width:0;gap:.4rem;font-size:.9rem}
.fields :is(input:not([type=checkbox]),select,textarea){width:100%;min-width:0;min-height:44px}
.lab .paper-link,.flow-toggle{display:none}
.flow-toggle.short{display:block}
.map-compact.short{display:none}
dialog::backdrop{background:#14283a66}
@media(max-width:767px),(max-height:560px){
 .lab .paper-link{display:inline-flex}
}
.instruction{flex:1 1 25rem}
.guide{border-inline-start:3px solid var(--bill-action);padding:.5rem .8rem;font-size:.94rem}
.guide button{padding:.4rem .65rem;color:var(--bill-action)}
.guide button[aria-pressed=true]{background:#edf4ff;box-shadow:inset 0 -2px currentColor}
.guide p{line-height:1.7}
.equation{padding-block:.75rem;font-weight:600;font-variant-numeric:tabular-nums}
.work-area {border-top:1px solid var(--bill-line);padding-top:1rem}
.fields label[data-compare]{border-inline-start:3px solid var(--bill-action);padding-inline-start:.6rem}
.bench :deep([data-match]){scroll-margin-top:9rem}
[data-testid=practice-sheet]{margin-top:.75rem}
.group{margin-top:1.6rem}
.group h3{color:var(--bill-muted);font-size:.9rem;margin-bottom:.5rem}
h4{font-weight:600}
.bench{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:2rem;align-items:start;margin-block:.9rem 1.35rem}
.hint{border-left:2px solid #a7bbda;padding-inline:.75rem}
.outcome h4{color:var(--bill-ok);margin-bottom:.5rem}
.outcome p{margin-top:.4rem;font-size:.9375rem}
.fields .wide{grid-column:1/-1}
.fields .wide:has([type=checkbox]){display:flex;align-items:center;min-height:44px}
.fields input[type=checkbox]{width:1.25rem;height:1.25rem}
.fields input[type=number]{max-width:14rem}
.lab :is(h3,h4,p,[role=status])[tabindex="-1"]:focus-visible{outline:2px solid var(--bill-action);outline-offset:3px;width:fit-content}
@media(max-width:767px){
 .bench{grid-template-columns:minmax(0,1fr);gap:1rem}
 .flow-toggle{display:block}
 .map-compact{display:none}
 .lab-bar .wrap{gap:.3rem;padding-block:.5rem}
 .lab-bar .billing-secondary{padding-block:.4rem}
 .source{margin-block:.75rem}
 .wrap{padding-inline:1rem}
 .course{grid-template-columns:1.5rem minmax(0,1fr) auto;gap:.5rem;padding:.9rem .5rem}
 .course div{grid-column:2/-1}
 .state{grid-column:2}
 .line{grid-template-columns:repeat(2,minmax(0,1fr));text-align:left}
 .line strong{grid-column:1/-1}
 .lab-bar h1{font-size:1rem}
}
@media(max-height:560px){.lab-bar{position:static}}
@media(min-height:561px){.lab :is(button,input,select,a,[tabindex]){scroll-margin-top:9rem}}
</style>
