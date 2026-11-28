<script setup>
const props=defineProps({modelValue:Object})
const emit=defineEmits(['update:modelValue'])
const set=(key,value)=>emit('update:modelValue',{...(props.modelValue||{}),[key]:value})
</script>
<template>
 <details class="rounded-md border p-3"><summary class="cursor-pointer text-sm font-semibold">延長支援の計画</summary>
  <label class="my-3 flex items-center gap-2 text-sm"><input type="checkbox" :checked="modelValue?.enabled" @change="set('enabled',$event.target.checked)" />延長支援を計画する</label>
  <div v-if="modelValue?.enabled" class="space-y-3">
   <div class="grid grid-cols-2 gap-3">
    <label class="text-sm">基本支援の前（分）<input type="number" min="0" max="720" :value="modelValue?.before_minutes||0" class="mt-1 w-full rounded border-gray-300" @change="set('before_minutes',Number($event.target.value))" /></label>
    <label class="text-sm">基本支援の後（分）<input type="number" min="0" max="720" :value="modelValue?.after_minutes||0" class="mt-1 w-full rounded border-gray-300" @change="set('after_minutes',Number($event.target.value))" /></label>
   </div>
   <label class="block text-sm">延長が必要な理由<textarea :value="modelValue?.reason||''" maxlength="1000" rows="2" class="mt-1 w-full rounded border-gray-300" @change="set('reason',$event.target.value)" /></label>
   <div class="grid grid-cols-2 gap-3">
    <label class="text-sm">延長の区分<select aria-label="延長の区分" :value="modelValue?.band||'ordinary'" class="mt-1 w-full rounded border-gray-300" @change="set('band',$event.target.value)"><option value="ordinary">通常</option><option value="medical">重症心身障害児・医療的ケア児</option></select></label>
    <label class="text-sm">事業所の取扱い<select aria-label="事業所の取扱い" :value="modelValue?.model||'standard'" class="mt-1 w-full rounded border-gray-300" @change="set('model',$event.target.value)"><option value="standard">通常の指定事業所</option><option value="other">その他（個別確認）</option></select></label>
   </div>
   <p class="text-xs text-gray-500">基本支援の開始・終了と保護者同意も登録してください。前後それぞれの計画時間を、適用日の算定ルールで確認します。</p>
  </div>
 </details>
</template>
