<script setup>
import {computed} from 'vue'
import {coach} from '@/billing/coach.mjs'
const props=defineProps({context:Object,detail:Boolean,disabled:Boolean})
defineEmits(['follow'])
const tip=computed(()=>coach(props.context))
</script>
<template>
 <section class="border-l-4 border-blue-700 bg-slate-50 px-4 py-3" aria-label="請求業務ガイド" data-testid="coach">
  <div class="flex flex-wrap items-center justify-between gap-2">
   <p class="font-semibold text-blue-950">請求業務ガイド</p>
   <span class="text-sm tabular-nums">{{context.stage.done}} / {{context.stage.total}}名 完了　残り{{context.stage.total-context.stage.done}}名</span>
  </div>
  <p v-if="detail" class="mt-1 text-sm text-slate-700">{{tip.purpose}}</p>
  <div class="flex flex-wrap items-center gap-2">
   <p role="status" class="min-w-0 flex-auto break-words py-1 font-medium">{{tip.message}}</p>
   <button v-if="tip.action" type="button" class="min-h-[44px] rounded-md bg-blue-800 px-3 py-2 text-white" :disabled="disabled" @click="$emit('follow',tip.action)">{{tip.button}}</button>
  </div>
  <p v-if="detail&&context.stage.done<context.stage.total" class="text-sm text-slate-600">完了の目安　{{tip.goal}}</p>
 </section>
</template>
