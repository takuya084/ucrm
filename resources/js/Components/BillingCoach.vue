<script setup>
import {groupTitle} from '@/billing/indicators.mjs'
import BillingSign from './BillingSign.vue'
defineProps({deadline:String,tip:Object,disabled:Boolean,primary:Object})
defineEmits(['follow'])
</script>
<template>
 <div v-if="tip.message||tip.button" class="flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-slate-200 py-1 text-sm" data-testid="coach">
  <span v-if="primary?.blocks" class="font-semibold text-red-900"><BillingSign kind="fix"/> {{primary.action?.household?'世帯の確認':'要対応'}}</span>
  <span v-else-if="primary?.status==='waiting'"><BillingSign kind="waiting"/> 回答待ち</span>
  <p role="status" class="min-w-0 flex-1 basis-64 break-words">{{primary?.children.length>1 && tip.action?.task && tip.action.task.key!=='receipt' ? groupTitle(primary)+(tip.reason||'') : tip.message}}</p>
  <strong v-if="primary?.due&&primary.due!==deadline" class="text-red-900">期限 {{primary.due}}</strong>
  <button v-if="tip.button&&tip.action" type="button" class="min-h-[44px] rounded-md bg-blue-800 px-3 py-2 text-white" :disabled="disabled" @click="$emit('follow',tip.action)">{{tip.button}}<span v-if="tip.action.task?.key==='receipt'">（1名）</span></button>
 </div>
</template>
