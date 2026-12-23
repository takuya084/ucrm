<script setup>
defineProps({tip:Object,disabled:Boolean})
defineEmits(['follow'])
</script>
<template>
 <div v-if="tip.message||tip.button" class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-slate-200 py-2" data-testid="coach">
  <p role="status" class="min-w-0 flex-1 basis-64 break-words">{{tip.message}}</p>
  <button v-if="tip.button&&tip.action" type="button" class="min-h-[44px] rounded-md bg-blue-800 px-3 py-2 text-white" :disabled="disabled" @click="$emit('follow',tip.action)">{{tip.button}}</button>
 </div>
</template>
