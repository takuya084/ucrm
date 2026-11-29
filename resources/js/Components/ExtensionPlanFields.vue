<script setup>
import AttendanceTimeInput from '@/Components/AttendanceTimeInput.vue'
import {attendanceTimes} from '@/lib/attendanceTimeClipboard.mjs'
const props=defineProps({modelValue:Object})
const emit=defineEmits(['update:modelValue'])
const set=(key,value)=>emit('update:modelValue',{...(props.modelValue||{}),[key]:value})
const days=[['school_day','学校日'],['holiday','学校休業日・児童発達支援']]
const daySet=(day,key,value)=>{
 const data={enabled:false,start_time:'',end_time:'',minutes:null,before_minutes:0,after_minutes:0,...(props.modelValue?.[day]||{}),[key]:value}
 if(data.start_time && data.end_time){const toMinutes=t=>Number(t.slice(0,2))*60+Number(t.slice(3,5));data.minutes=toMinutes(data.end_time)-toMinutes(data.start_time)}
 set(day,data)
}
</script>
<template>
 <details class="rounded-md border p-3"><summary class="cursor-pointer text-sm font-semibold">学校日・休業日の時間と延長支援</summary>
  <div v-for="[day,label] in days" :key="day" class="my-3 rounded border p-3">
   <label class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="modelValue?.[day]?.enabled" @change="daySet(day,'enabled',$event.target.checked)" />{{label}}の時間を個別に設定する</label>
   <div v-if="modelValue?.[day]?.enabled" class="mt-3 grid grid-cols-2 gap-3">
    <label class="text-xs">基本支援の開始<AttendanceTimeInput :model-value="modelValue?.[day]?.start_time||''" :aria-label="label+'の基本支援開始'" list-id="plan-day-time-options" class="mt-1 w-full rounded border-gray-300" @update:model-value="daySet(day,'start_time',$event)" /></label>
    <label class="text-xs">基本支援の終了<AttendanceTimeInput :model-value="modelValue?.[day]?.end_time||''" :aria-label="label+'の基本支援終了'" list-id="plan-day-time-options" class="mt-1 w-full rounded border-gray-300" @update:model-value="daySet(day,'end_time',$event)" /></label>
    <label class="text-xs">前の延長計画（分）<input type="number" min="0" max="720" :value="modelValue?.[day]?.before_minutes||0" class="mt-1 w-full rounded border-gray-300" @change="daySet(day,'before_minutes',Number($event.target.value))" /></label>
    <label class="text-xs">後の延長計画（分）<input type="number" min="0" max="720" :value="modelValue?.[day]?.after_minutes||0" class="mt-1 w-full rounded border-gray-300" @change="daySet(day,'after_minutes',Number($event.target.value))" /></label>
    <p class="col-span-2 text-xs text-gray-600">基本支援：{{modelValue?.[day]?.minutes??'未設定'}}分</p>
   </div>
  </div>
  <datalist id="plan-day-time-options"><option v-for="time in attendanceTimes" :key="time" :value="time" /></datalist>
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
