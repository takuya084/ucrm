<script setup>
import BillingSign from './BillingSign.vue'
import {monthTasks,acknowledgement} from '@/billing/boardSummary.mjs'
import {presentation} from '@/billing/indicators.mjs'
import {computed} from 'vue'
import {cells,columns,taskLabel,clockIndicator} from '@/billing/stageSheet.mjs'
const reservationHref=id=>route('billing.reservation-review.index',{month:props.board.month,child_id:id})
const props=defineProps({row:Object,board:Object,stage:String,current:Object,disabled:Boolean,projection:Array,activeCell:String,savedColumns:Array})
defineEmits(['begin','inspect'])
const list=computed(()=>props.projection ?? cells(props.row,props.stage,props.board))
const shortcuts=computed(()=>list.value.map(monthTasks))
const first=t=>props.current?.child===props.row.child_id && props.current.key===t.key
const locked=t=>t.wait && !t.item?.href && !t.target && !t.item?.target
// Keep interactive lesson prompts. Normal rows have one mark per field,
// with a shortcut to the current repair and every date available in 詳細.
const clocks=computed(()=>list.value.map((cell,i)=>{
 if(props.stage!=='actual'||![1,2].includes(i)||(props.projection&&cell.tasks))return null
 const mark=clockIndicator(cell)
 const task=cell.tasks?.find(first)??cell.tasks?.[0]
 const repair=!props.row.finalized&&task&&!locked(task)?task:null
 const title=columns.actual[i]+'　'+mark.label
 return {...mark,repair,title:repair?title+'　'+repair.title:title}
}))
const scope=computed(()=>acknowledgement([props.row]).parts)
const fix=t=>t.item?.kind==='fix'||t.item?.blocking||t.mode==='issue'
const values=computed(()=>list.value.map((cell,i)=>presentation(cell.text,props.stage,i)))
</script>
<template>
 <div v-for="(cell,i) in list" :key="stage+i" :id="'cell-'+stage+'-'+row.child_id+'-'+i" tabindex="-1" data-cell :data-field="stage==='actual'&&i===5?'close':undefined"
      :class="{'active-cell':activeCell==='cell-'+stage+'-'+row.child_id+'-'+i,'saved-cell':savedColumns?.includes(i)}" :data-column="i" class="min-w-0 break-words px-1 py-1 text-sm focus:ring-2 md:text-center">
  <span class="block text-xs font-semibold text-slate-600 md:sr-only">{{columns[stage][i]}}</span>
  <template v-if="clocks[i]">
   <button v-if="clocks[i].repair" type="button" class="task clock-mark" data-sign="fix" data-mark="×" :disabled="disabled"
     :data-task="clocks[i].repair.key" :data-work="'work-'+row.child_id+'-'+clocks[i].repair.key"
     :data-testid="first(clocks[i].repair)?'start-current':undefined"
     :aria-label="row.display_name+'　'+clocks[i].title" :title="clocks[i].title"
     @click="$emit('begin',{...clocks[i].repair,source:$event.currentTarget.closest('[data-cell]')})">×</button>
   <button v-else-if="cell.conflict&&!row.finalized" type="button" class="task clock-mark" data-sign="fix" data-mark="×" :disabled="disabled"
     :aria-label="row.display_name+'　'+clocks[i].title" :title="clocks[i].title" @click="$emit('inspect',cell.conflict)">×</button>
   <span v-else class="clock-mark" :data-sign="clocks[i].symbol==='○'?'entered':clocks[i].symbol==='×'?'fix':undefined" :data-mark="clocks[i].symbol" :title="clocks[i].title">
    <span aria-hidden="true">{{clocks[i].symbol}}</span><span class="sr-only">{{clocks[i].title}}</span>
   </span>
  </template>
  <template v-else>
  <button v-if="cell.conflict&&!row.finalized" class="task repair" type="button" :disabled="disabled" @click="$emit('inspect',cell.conflict)"><BillingSign kind="fix"/> {{cell.text.replace(/^× /,'')}}</button>
  <div v-if="cell.tasks" class="text-sm">
   <div class="flex flex-wrap gap-1 md:justify-center">
   <span v-if="stage==='actual'&&(i===4||(i===0&&!projection))&&!shortcuts[i].some(t=>t.summary===cell.text)" class="w-full text-sm text-slate-700">{{cell.text}}</span>
   <template v-for="task in shortcuts[i]"  :key="task.key">
    <span v-if="locked(task)||(row.finalized&&(task.item?.record||task.item?.missing))" class="text-amber-950"><BillingSign v-if="task.wait" kind="waiting"/> {{taskLabel(task)}}　{{task.why}}<span v-if="task.due" class="block">期限 {{task.due}}</span></span>
    <button v-else type="button" :disabled="disabled" :aria-expanded="task.expanded" :aria-controls="task.controls" :data-tone="task.tone" :data-task="task.key" :data-work="'work-'+row.child_id+'-'+task.key" :data-testid="first(task)?'start-current':undefined"
      :aria-label="[row.display_name,columns[stage][i],...new Set([task.summary,task.title,taskLabel(task),task.due?'期限 '+task.due:'',task.direct?task.code==='nhif_decision_code_missing'?'入力する':'確認する':''])].join('　')"  :title="task.why"
      class="task"
      :class="{repair:fix(task), waiting:task.wait, 'pending-day':task.key.startsWith('guardian:')&&!task.item?.blocking}"
      @click="$emit('begin',{...task,source:$event.currentTarget.closest('[data-cell]')})">
     <template v-if="fix(task)"><BillingSign kind="fix"/><span class="sr-only">× 要対応 </span></template><BillingSign v-else-if="task.wait" kind="waiting"/> <template v-if="task.summary">{{task.summary}}</template><template v-else-if="task.item?.record||task.item?.missing"><span class="whitespace-nowrap">{{taskLabel(task).split(' ')[0]}}</span> <span class="inline-block max-w-full">{{taskLabel(task).split(' ').slice(1).join(' ')}}</span></template><template v-else>{{taskLabel(task)}}</template>
     <span v-if="task.direct" class="block font-semibold text-blue-800 underline underline-offset-4">{{task.code==='nhif_decision_code_missing'?'入力する':'確認する'}}</span>
     <span v-if="/^(return|claim):/.test(task.key)" class="block text-xs">{{task.wait?'外部回答待ち':task.item?.kind==='fix'?'修正が必要':'要対応'}}</span>
     <span v-if="task.due && task.key.startsWith('cap:')" class="block text-sm">期限 {{task.due}}</span>
    </button>
   </template>
   </div>
  </div>
  <button v-else-if="stage==='actual'&&i===3&&row.reservation_unchecked&&!board.reservation_review?.unchecked&&!row.finalized" type="button"
    class="min-h-[44px] text-blue-900 underline" :disabled="disabled"
    @click="$emit('begin',{mode:'link',key:'reservation',title:'予約と実績を照合',child:row.child_id,source:$event.currentTarget.closest('[data-cell]'),href:reservationHref(row.child_id)})">
    予約未照合 {{row.reservation_unchecked}}件
  </button>
  <span v-else-if="!cell.conflict||row.finalized" class="value" :title="values[i].sign?values[i].label:undefined" :data-tone="cell.tone">
   <BillingSign v-if="values[i].sign" :kind="values[i].sign" />
   <span v-if="cell.tone==='ok' && ['保護者確認済み','締め済'].includes(cell.text)" class="sr-only">○ </span>
   <span :class="{'sr-only':['checked','outside','entered'].includes(values[i].sign)}">{{values[i].label}}</span>
   <span v-if="stage==='submission'&&i===0&&cell.text.startsWith('未確認')&&(scope.office||scope.system)" class="block text-sm text-slate-600">本人{{scope.local}}・共通{{scope.office+scope.system}}</span>
  </span>
  </template>
 </div>
</template>

<style scoped>
@media(max-width:767px){
 /* Place the close status next to the day count so the clocks share a row. */
 [data-field=close] {grid-column:2;grid-row:2}
}
.clock-mark {font-size:1.25rem;font-weight:600;line-height:1.25;color:var(--bill-muted)}
.clock-mark[data-mark="○"] {color:var(--bill-ok)}
.clock-mark[data-mark="×"],button.task.clock-mark {color:var(--bill-error);font-size:1.5rem;font-weight:700}
button.task.clock-mark {background:#fff2f0;border-radius:.5rem}
.active-cell {outline:2px solid var(--bill-action);outline-offset:-2px}
.saved-cell {background:#d9f3e4;box-shadow:inset 0 -3px var(--bill-ok);border-radius:.375rem}
.saved-cell .value {font-weight:700;color:var(--bill-ink)}
@media (forced-colors:active){.saved-cell {border-bottom:3px solid Highlight}}

.task {
 min-height:44px; min-width:44px; max-width:100%; padding:.375rem .5rem;
 font-weight:500; color:var(--bill-action); background:transparent;
}
.task.waiting {color:var(--bill-wait); background:transparent}
.task.pending-day:not(.repair) {padding:.25rem; background:transparent; color:var(--bill-action); text-decoration:underline; text-decoration-color:#b1c6e9; text-underline-offset:.25em}
.task.repair {color:var(--bill-error);background:#fff5f4;font-weight:600}
.task[data-testid=start-current] {border-inline-start:3px solid currentColor}
.task[data-tone=ok] {color:var(--bill-ok)}
.task:hover {box-shadow:inset 0 0 0 1px currentColor}
.value {color:var(--bill-muted)}
.value[data-tone=wait] {color:var(--bill-wait)}
.value:has([data-sign=fix]) {color:var(--bill-error);font-weight:600}
.value {font-variant-numeric:tabular-nums}
.value .billing-sign + span:not(.sr-only) {margin-inline-start:.25em}
</style>
