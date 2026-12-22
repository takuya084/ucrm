<script setup>
import {computed} from 'vue'
import {cells,columns,taskLabel} from '@/billing/stageSheet.mjs'
const reservationHref=id=>route('billing.reservation-review.index',{month:props.board.month,child_id:id})
const props=defineProps({row:Object,board:Object,stage:String,current:Object,disabled:Boolean,projection:Array})
defineEmits(['begin','inspect'])
const list=computed(()=>props.projection ?? cells(props.row,props.stage,props.board))
const first=t=>props.current?.child===props.row.child_id && props.current.key===t.key
const locked=t=>t.wait && !t.item?.href && !t.target && !t.item?.target
const fix=t=>t.item?.kind==='fix'||t.item?.blocking||t.mode==='issue'
const shown=cell=>cell.tasks
</script>
<template>
 <div v-for="(cell,i) in list" :key="stage+i" :id="'cell-'+stage+'-'+row.child_id+'-'+i" tabindex="-1" data-cell
      :data-column="i" class="min-w-0 break-words px-1 py-2 text-sm focus:ring-2 md:text-center">
  <span class="block text-xs font-semibold text-slate-600 md:sr-only">{{columns[stage][i]}}</span>
  <button v-if="cell.conflict&&!row.finalized" class="task repair" type="button" :disabled="disabled" @click="$emit('inspect',cell.conflict)">{{cell.text}}</button>
  <div v-if="cell.tasks" class="text-sm">
   <div class="flex flex-wrap gap-1 md:justify-center">
   <span v-if="stage==='actual'&&i===4" class="w-full text-sm text-slate-700">{{cell.text}}</span>
   <template v-for="task in shown(cell)"  :key="task.key">
    <span v-if="locked(task)||(row.finalized&&(task.item?.record||task.item?.missing))" class="text-amber-950">{{task.title}}　{{task.why}}</span>
    <button v-else type="button" :disabled="disabled" :aria-expanded="task.expanded" :aria-controls="task.controls" :data-tone="task.tone" :data-task="task.key" :data-work="'work-'+row.child_id+'-'+task.key" :data-testid="first(task)?'start-current':undefined"
      :aria-label="[row.display_name,columns[stage][i],...new Set([task.title,taskLabel(task),task.direct?task.code==='nhif_decision_code_missing'?'入力する':'確認する':''])].join('　')"  :title="task.why"
      class="task"
      :class="{repair:fix(task), waiting:task.wait, 'pending-day':task.key.startsWith('guardian:')&&!task.item?.blocking}"
      @click="$emit('begin',{...task,source:$event.currentTarget.closest('[data-cell]')})">
     <span v-if="fix(task)">× </span><span v-else-if="task.wait">待ち </span><template v-if="task.item?.record||task.item?.missing"><span class="whitespace-nowrap">{{taskLabel(task).split(' ')[0]}}</span> <span class="inline-block max-w-full">{{taskLabel(task).split(' ').slice(1).join(' ')}}</span></template><template v-else>{{taskLabel(task)}}</template>
     <span v-if="task.direct" class="block font-semibold text-blue-800 underline underline-offset-4">{{task.code==='nhif_decision_code_missing'?'入力する':'確認する'}}</span>
     <span v-if="/^(return|claim):/.test(task.key)" class="block text-xs">{{task.wait?'外部回答待ち':task.item?.kind==='fix'?'修正が必要':'要対応'}}</span>
     <span v-if="task.due && task.key.startsWith('cap:')" class="block text-xs">期限 {{task.due}}</span>
    </button>
   </template>
   </div>
  </div>
  <button v-else-if="stage==='actual'&&i===3&&row.reservation_unchecked&&!board.reservation_review?.unchecked&&!row.finalized" type="button"
    class="min-h-[44px] text-blue-900 underline" :disabled="disabled"
    @click="$emit('begin',{mode:'link',key:'reservation',title:'予約と実績を照合',child:row.child_id,source:$event.currentTarget.closest('[data-cell]'),href:reservationHref(row.child_id)})">
    予約未照合 {{row.reservation_unchecked}}件
  </button>
  <span v-else-if="!cell.conflict||row.finalized" class="value" :data-tone="cell.tone">
   <template v-if="cell.text==='入力済'||cell.text==='保護者確認済み'"><span class="mark">○ </span><span class="sr-only">{{cell.text==='入力済'?columns[stage][i]+cell.text:cell.text}}</span></template>
   <template v-else-if="cell.tone==='ok'&&cell.text.endsWith('円')">{{cell.text}}</template>
   <template v-else><span v-if="cell.tone==='ok'" class="mark">○ </span>{{cell.text}}</template>
  </span>
 </div>
</template>

<style scoped>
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
.mark {color:var(--bill-ok)}
</style>
