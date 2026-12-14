<script setup>
import {computed} from 'vue'
import {cells,columns,taskLabel} from '@/billing/stageSheet.mjs'
const reservationHref=id=>route('billing.reservation-review.index',{month:props.board.month,child_id:id})
const props=defineProps({row:Object,board:Object,stage:String,current:Object,disabled:Boolean})
defineEmits(['begin'])
const list=computed(()=>cells(props.row,props.stage,props.board))
const first=t=>props.current?.child===props.row.child_id && props.current.key===t.key
const locked=t=>t.wait && !t.item?.href && !t.target && !t.item?.target
const fix=t=>t.item?.kind==='fix'||t.item?.blocking||t.mode==='issue'
</script>
<template>
 <div v-for="(cell,i) in list" :key="stage+i" :id="'cell-'+stage+'-'+row.child_id+'-'+i" tabindex="-1" data-cell
      :data-column="i" class="min-w-0 break-words px-1 py-2 text-sm focus:ring-2 sm:text-center">
  <span class="block text-xs font-semibold text-slate-600 md:sr-only">{{columns[stage][i]}}</span>
  <div v-if="cell.tasks" class="text-sm">
   <div class="flex flex-wrap gap-1 sm:justify-center">
   <span v-if="cell.tasks[0].key.startsWith('guardian:')" class="w-full text-xs text-amber-900">確認待ち {{cell.tasks.length}}日</span>
   <template v-for="task in cell.tasks"  :key="task.key">
    <span v-if="locked(task)||(row.finalized&&(task.item?.record||task.item?.missing))" class="text-amber-950">{{task.title}}　{{task.why}}</span>
    <button v-else type="button" :disabled="disabled" :data-task="task.key" :data-work="'work-'+row.child_id+'-'+task.key" :data-testid="first(task)?'start-current':undefined"
      :aria-label="[row.display_name,columns[stage][i],task.title,taskLabel(task)].join('　')"  :title="task.why"
      class="min-h-[44px] min-w-[44px] max-w-full rounded-md border px-1.5 py-1 font-semibold underline underline-offset-2 focus-visible:ring-2 focus-visible:ring-blue-800"
      :class="[task.key.startsWith('guardian:')&&!task.item?.blocking?'pending-day':'',fix(task)?'border-red-300 bg-red-50 text-red-900':task.wait?'border-slate-300 bg-slate-50 text-slate-800':'border-blue-200 bg-blue-50 text-blue-900',first(task)?'ring-2 ring-blue-700':'']"
      @click="$emit('begin',{...task,source:$event.currentTarget.closest('[data-cell]')})">
     <span v-if="fix(task)">× </span><span v-else-if="task.wait">待ち </span><template v-if="task.item?.record||task.item?.missing"><span class="whitespace-nowrap">{{taskLabel(task).split(' ')[0]}}</span> <span class="block">{{taskLabel(task).split(' ').slice(1).join(' ')}}</span></template><template v-else>{{taskLabel(task)}}</template>
     <span v-if="/^(return|claim):/.test(task.key)" class="block text-xs">{{task.wait?'外部回答待ち':task.item?.kind==='fix'?'修正が必要':'要対応'}}</span>
     <span v-if="task.due && task.key.startsWith('cap:')" class="block text-xs">期限 {{task.due}}</span>
    </button>
   </template>
   </div>
  </div>
  <button v-else-if="stage==='actual'&&i===3&&row.reservation_unchecked&&!row.finalized" type="button"
    class="min-h-[44px] text-blue-900 underline" :disabled="disabled"
    @click="$emit('begin',{mode:'link',key:'reservation',title:'予約と実績を照合',child:row.child_id,source:$event.currentTarget.closest('[data-cell]'),href:reservationHref(row.child_id)})">
    予約未照合 {{row.reservation_unchecked}}件
  </button>
  <span v-else class="font-medium"  :class="cell.tone==='ok'?'text-emerald-800':cell.tone==='wait'?'text-amber-900':'text-slate-600'">
   <span v-if="cell.tone==='ok'" class="font-bold">○ </span>{{cell.text}}
  </span>
 </div>
</template>

<style scoped>
.pending-day {padding-inline:2px;font-size:.8125rem;font-weight:500;background:white;border-color:#cbd5e1}
</style>
