<script setup>
defineProps({stage:Object,tip:Object,detail:Boolean,disabled:Boolean})
defineEmits(['follow'])
</script>
<template>
 <section class="border-l-4 border-blue-700 bg-slate-50 px-4 py-3" aria-label="請求業務ガイド" data-testid="coach">
  <div class="flex flex-wrap items-center justify-between gap-2">
   <p class="font-semibold text-blue-950">請求業務ガイド</p>
   <span class="text-sm tabular-nums">{{stage.done}} / {{stage.total}}名 完了　残り{{stage.total-stage.done}}名</span>
  </div>
  <p v-if="detail" class="mt-1 text-sm text-slate-700">{{tip.purpose}}</p>
  <div class="flex flex-wrap items-center gap-2">
   <p role="status" class="min-w-0 flex-auto break-words py-1 font-medium">{{tip.message}}</p>
   <button v-if="tip.action" type="button" class="min-h-[44px] rounded-md px-3 py-2" :class="tip.action.kind==='dock'?'text-blue-900 underline':'bg-blue-800 text-white'" :disabled="disabled" @click="$emit('follow',tip.action)">{{tip.button}}</button>
  </div>
  <p v-if="detail&&stage.done<stage.total" class="text-sm text-slate-600">完了の目安　{{tip.goal}}</p>
 </section>
</template>
