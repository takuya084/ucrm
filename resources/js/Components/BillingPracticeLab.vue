<script setup>
import {computed,ref,nextTick,onMounted,onBeforeUnmount} from 'vue'
import {Link} from '@inertiajs/vue3'
import {billingText} from '@/billing/text'
import {columns} from '@/billing/stageSheet.mjs'
import {useBillingDraft} from '@/billing/useBillingDraft'
import FlowMap from '@/Components/BillingFlowMap.vue'
import StageCells from '@/Components/BillingStageCells.vue'
import TimeInput from '@/Components/TimeInput.vue'
import '../../css/billing.css'

const emit=defineEmits(['ready'])
const props=defineProps({guide:Object,copy:Object,returnUrl:String})
const t=key=>billingText(props.copy,key)
const data=ref(null), busy=ref(false), error=ref(''), stopped=ref(false)
const editing=ref(false), values=ref([]), hints=ref(0)
const expanded=ref(false)
const work=ref(null), period=ref(''), child=ref(''), message=ref(null), panel=ref(null), fieldset=ref(null)
const catalog=computed(()=>data.value?.catalog||{})
const lesson=computed(()=>data.value?.lesson)
const active=computed(()=>catalog.value[lesson.value?.key])
const next=computed(()=>Object.keys(catalog.value).find(k=>catalog.value[k].active)
  ||Object.keys(catalog.value).find(k=>!catalog.value[k].completed))
const stage=computed(()=>lesson.value?.flow?.[lesson.value.stage-1])
const labels=computed(()=>columns[stage.value?.key]||[])
const last=computed(()=>lesson.value.results.at(-1)?.text)
const mayLeave=useBillingDraft(()=>(editing.value||lesson.value?.review)&&values.value.some(x=>x!==''),()=>busy.value)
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
const help=ref(null)
function showHint(){
 hints.value++
 if(hints.value===2)move(help)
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
   child.value=lesson.value.review?'sora':''
  }
  stopped.value=false
  resetForm()
  if(body){
   if(lesson.value?.review || (body.op==='verify' && !lesson.value?.finished))move(work)
   else move(panel)
  }
  else emit('ready')
 }catch(e){
  const status=e.response?.status
  if(status===422&&e.response.data.error){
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
  const el=fieldset.value?.querySelector('input,select')||document.querySelector('[data-task^="exercise-"]')||document.querySelector('#practice-month')
  el?.focus()
  el?.scrollIntoView({block:'center'})
 }
}
function projection(row){
 const s=lesson.value
 return labels.value.map((_,i)=>{
  if(row.child_id!=='sora')return i===s.column?{tasks:[{key:'other',title:'照合済み',child:row.child_id}]}:{text:'—'}
  if(i===s.column&&!s.review)return {tasks:[{child:row.child_id,key:'exercise-'+s.id,title:s.button,mode:s.issue?'issue':'exercise'}]}
  if(s.key==='rejected' && s.id==='receipt' && i===1)return {text:'再提出の結果待ち'}
  if(s.key==='attendance' && s.id!=='close')return {text:s.context[i]}
  const past=s.results.filter(r=>r.stage===s.stage&&r.column===i).at(-1)
  return past?{tone:'ok',text:past.text}:{text:s.context[i]}
 })
}
function begin(task){
 if(busy.value)return
 error.value=''
 if(task.child!=='sora')return feedback('白井 ひなたさんは照合済みです。資料にある児童名を確認しましょう。変更はありません。')
 child.value=task.child
 editing.value=true
 values.value=lesson.value.fields.map(()=>'')
 nextTick(()=>{
  const field=fieldset.value?.querySelector('input,select')
  field?.focus({preventScroll:true})
  work.value?.scrollIntoView({block:'center'})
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
 const answers=s.review?[values.value[0]||'']:values.value.map(v=>String(v??''))
 if(answers.some(v=>v===''))return feedback('空欄があります。資料で値を確認してください。0円の場合も「0」を入力します。')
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
     <p class="text-sm text-slate-600" data-testid="experience-private-note">{{t('private_note')}}</p>
     <ol class="mt-5 divide-y border-y">
      <li v-for="(course,key,i) in catalog" :key="key" :data-course="key" :class="{recommended:key===next}" class="course">
       <span aria-hidden="true" class="text-sm tabular-nums text-slate-500">{{String(i+1).padStart(2,'0')}}</span>
       <div>
        <h3>{{course.title}} <span v-if="key===next" class="ml-1 text-xs font-medium text-blue-800">{{course.active?'前回の続き':'おすすめ'}}</span></h3>
        <p class="mt-1 text-sm text-slate-600">{{course.goal}}</p>
       </div>
       <span class="state text-sm" :class="course.completed?'text-emerald-800':'text-slate-600'">{{course.active?(course.completed?'復習中':'練習中'):course.completed?'✓ 完了':'未練習'}}</span>
       <button type="button" :aria-label="course.title+' '+actionName(course)" :class="key===next?'primary':'billing-secondary'" :disabled="busy" @click="open(key)">{{actionName(course)}}</button>
      </li>
     </ol>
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
      ／ {{active.title}} ／ <span aria-current="page">{{lesson.finished?'振り返り':stage.title}}</span>
     </nav>
     <div :ref="e=>{if(e&&lesson)panel=e}" tabindex="-1" class="my-3" role="status">
      <h2 class="text-xl">{{lesson.finished?'練習完了　':''}}{{active.title}}</h2>
      <p class="mt-1">{{active.goal}}</p>
      <p v-if="!lesson.finished" class="mt-2 text-sm text-slate-600">【練習】青空教室　資料の利用月 {{active.month}}　架空の資料・外部送信なし</p>
     </div>
     <template v-if="lesson.finished">
      <p class="mt-5 font-medium text-emerald-800">青木 そらさんの記録を照合し、白井 ひなたさんの記録を変更せずに完了しました。</p>
      <ol class="my-4 divide-y border-y">
       <li v-for="item in lesson.results" :key="item.text" class="py-3">○　{{item.text}}</li>
      </ol>
      <p class="text-sm text-slate-600">この場面の操作結果を記録しました。実務の確認や資格判定には使いません。</p>
      <button v-if="next" type="button" class="primary mt-5" :disabled="busy" @click="open(next)">次の練習へ　{{catalog[next].title}}</button>
     </template>
     <template v-else>
      <button type="button" class="flow-toggle text-sm text-blue-800" :aria-expanded="expanded" aria-controls="lesson-map" @click="expanded=!expanded">{{expanded?'全工程を閉じる':'全9工程を見る'}}</button>
      <div id="lesson-map" :class="{'map-compact':!expanded}">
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
       <div class="source">
        <p class="font-semibold">練習用資料　青木 そらさん</p>
        <p>{{lesson.source}}</p>
        <template v-if="lesson.id==='close' && lesson.key==='attendance'">
         <p v-for="item in lesson.results" :key="item.text">{{item.text}}</p>
        </template>
       </div>
       <p v-if="period!==active.month" role="status" class="text-amber-900">この月に対象の記録はありません。資料の利用月を選び直してください。</p>
       <div v-else-if="!lesson.review && !editing" :style="{'--n':labels.length}" data-testid="practice-sheet">
        <div class="line sheet-header hidden md:grid"><span>児童</span><span v-for="label in labels" :key="label">{{label}}</span></div>
        <article v-for="row in children" :key="row.child_id" class="line sheet-row grid border-b" :aria-label="row.display_name">
         <strong>{{row.display_name}}</strong>
         <StageCells :stage="stage.key" :row="row" :projection="projection(row)" :disabled="busy" @begin="begin" />
        </article>
       </div>
       <form v-else ref="fieldset" class="billing-editor space-y-4 py-4" @submit.prevent="save">
        <template v-if="lesson.review">
         <p role="status" class="font-semibold text-emerald-800">照合できました　{{last}}</p>
         <p>{{lesson.why}}</p>
        </template>
        <p v-else class="font-semibold">{{active.month}} ／ 青木 そら ／ {{lesson.button}}</p>
        <div class="fields">
         <label v-for="(field,i) in lesson.fields" :key="lesson.id+field.label">{{field.label}}
          <select v-if="Array.isArray(field.type)" v-model="values[i]" :disabled="busy" :aria-label="field.label">
           <option value="">選んでください</option>
           <option v-for="option in field.type" :key="option" :value="option">{{option}}</option>
          </select>
          <TimeInput v-else-if="field.type==='time'" v-model="values[i]" :disabled="busy" :aria-label="field.label" />
          <input v-else :type="field.type" v-model="values[i]" :aria-label="field.label" :disabled="busy" autocomplete="off" />
         </label>
        </div>
        <button type="submit" class="primary" :disabled="busy">{{lesson.review?'結果を確認して進む':lesson.issue?'修正を保存':lesson.button}}</button>
        <button v-if="!lesson.review" type="button" class="ml-3 text-blue-800" :disabled="busy" @click="cancel">保存せずに一覧へ戻る</button>
       </form>
       <p v-if="error" ref="message" role="alert" tabindex="-1" class="my-3 text-red-800">{{error}}</p>
       <div class="mt-3 flex flex-wrap items-center justify-between gap-3 text-sm">
        <button v-if="hints<2" class="billing-secondary" @click="showHint">{{hints?'操作方法を見る':'ヒントを見る'}}</button>
        <button class="py-3 text-slate-600" :disabled="busy" @click="reset('restart',lesson.key)">この練習を最初からやり直す</button>
       </div>
       <div v-if="hints" ref="help" tabindex="-1" aria-live="polite" class="source">
        <p v-if="period!==active.month">資料の利用月は {{active.month}} です。「利用月」を変更します。</p>
        <p v-else>{{lesson.review?'直前の保存結果を確認します。':'青木 そらさんの「'+labels[lesson.column]+'」と資料を照合します。'}}</p>
        <p v-if="hints===2 && period===active.month">{{lesson.hint}}</p>
       </div>
       <details v-if="lesson.results.length" class="mt-4 border-t py-3 text-sm"><summary>ここまでの操作結果</summary>
        <p v-for="item in lesson.results" :key="item.text" class="py-1">○ {{item.text}}</p>
       </details>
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
.course {display:grid;grid-template-columns:2rem minmax(0,1fr) 6rem 9rem;align-items:center;gap:1rem;padding:1rem}
.recommended {background:#f5f8ff;box-shadow:inset 3px 0 var(--bill-action)}
.primary {background:var(--bill-action);color:white;border-radius:6px;font-size:.9375rem;padding:.65rem 1rem;font-weight:600}
.course button {justify-content:center}
button {min-height:44px}
button:disabled {opacity:.6}
.source {margin-block:1rem;padding:.8rem 1rem;background:var(--bill-soft);border-left:3px solid #93abc9;font-size:.9375rem}
.line {grid-template-columns:1.45fr repeat(var(--n),minmax(0,1fr));align-items:center;text-align:center;padding:.65rem;font-size:.875rem}
.line :deep([data-task="other"]){background:transparent;color:var(--bill-muted)}
.line > :first-child {text-align:left}
.fields {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,14rem),1fr));gap:1rem}
.fields label {display:grid;min-width:0;gap:.4rem;font-size:.9rem}
.fields :is(input,select){width:100%;min-width:0;min-height:44px}
.flow-toggle{display:none}
@media(max-width:767px){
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
