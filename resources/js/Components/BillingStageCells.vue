<script setup>
import {computed} from 'vue'
import {cells,columns,taskLabel} from '@/billing/stageSheet.mjs'
const props=defineProps({row:Object,board:Object,stage:String,current:Object,disabled:Boolean})
defineEmits(['begin'])
const list=computed(()=>cells(props.row,props.stage,props.board))
const optional=cell=>cell.tasks.length>1&&cell.tasks.every(t=>t.item?.kind==='check'&&!t.item.blocking)&&cell.tasks.every(t=>/^(guardian|transport|reservation):/.test(t.key))
const first=t=>props.current?.child===props.row.child_id && props.current.key===t.key
const locked=t=>t.wait && !t.item?.href && !t.target && !t.item?.target
const fix=t=>t.item?.kind==='fix'||t.item?.blocking||t.mode==='issue'
</script>
<template>
 <div v-for="(cell,i) in list" :key="stage+i" :id="'cell-'+stage+'-'+row.child_id+'-'+i" tabindex="-1" data-cell
      :data-column="i" class="min-w-0 break-words px-1 py-2 text-sm focus:ring-2 sm:text-center">
  <span class="block text-xs font-semibold text-slate-600 md:sr-only">{{columns[stage][i]}}</span>
  <component v-if="cell.tasks" :is="optional(cell)?'details':'div'" class="text-sm">
   <summary v-if="optional(cell)" class="cursor-pointer py-3 font-semibold text-blue-900 underline underline-offset-2">{{i===4?'待ち':'照合'}}{{cell.tasks.length}}{{i===4?'日':'件'}}</summary>
   <div class="flex flex-wrap gap-1 sm:justify-center">
   <span v-if="!optional(cell)&&cell.tasks[0].key.startsWith('guardian:')" class="w-full text-xs text-amber-900">確認待ち {{cell.tasks.length}}日</span>
   <template v-for="task in cell.tasks"  :key="task.key">
    <span v-if="locked(task)" class="text-amber-950">{{task.why}}</span>
    <button v-else type="button" :disabled="disabled" :data-task="task.key" :data-testid="first(task)?'start-current':undefined"
      :aria-label="[row.display_name,columns[stage][i],task.title,taskLabel(task)].join('　')"  :title="task.why"
      class="min-h-[44px] min-w-[44px] max-w-full rounded-md border px-1.5 py-1 font-semibold underline underline-offset-2 focus-visible:ring-2 focus-visible:ring-blue-800"
      :class="[fix(task)?'border-red-300 bg-red-50 text-red-900':task.wait?'border-slate-300 bg-slate-50 text-slate-800':'border-blue-200 bg-blue-50 text-blue-900',first(task)?'ring-2 ring-blue-700':'']"
      @click="$emit('begin',task)">
     <span v-if="fix(task)">× </span><span v-else-if="task.wait">待ち </span><template v-if="task.item?.record||task.item?.missing"><span class="whitespace-nowrap">{{taskLabel(task).split(' ')[0]}}</span> <span class="block">{{taskLabel(task).split(' ').slice(1).join(' ')}}</span></template><template v-else>{{taskLabel(task)}}</template>
     <span v-if="task.due && task.key.startsWith('cap:')" class="block text-xs">期限 {{task.due}}</span>
    </button>
   </template>
   </div>
  </component>
  <span v-else class="font-medium" :class="cell.tone==='ok'?'text-emerald-800':cell.tone==='wait'?'text-amber-900':'text-slate-600'">
   <span v-if="cell.tone==='ok'" class="font-bold">○ </span>{{cell.text}}
  </span>
 </div>
</template>
