<script setup>
const props=defineProps({modelValue:Object,plan:Object})
const emit=defineEmits(['update:modelValue','change'])
const set=(key,value)=>{emit('update:modelValue',{...(props.modelValue||{}),[key]:value,...(key==='extension_confirmed'?{}:{extension_confirmed:false})});emit('change')}
const sides=[['before','基本支援の前'],['after','基本支援の後']]
const numbers=[['minutes','延長実績（分）'],['children','時間帯の最大児童数'],['staff','配置職員数'],['qualified','うち基準職員数'],['nurses','うち看護職員等']]
</script>
<template>
 <details class="m-4 rounded-md border p-3"><summary class="cursor-pointer text-sm font-semibold">請求条件（短縮・延長）</summary>
  <div class="mt-3 space-y-3">
   <p v-if="plan" class="text-xs text-gray-600">計画：{{plan.planned_start_time?.slice(0,5)}}〜{{plan.planned_end_time?.slice(0,5)}} ／ {{plan.planned_duration_minutes}}分</p>
   <p v-else class="text-xs text-amber-800">有効な個別支援計画を確認してください。</p>
   <label class="block text-sm">基本支援の実施時間（分・任意）<input type="number" min="0" max="1440" :value="modelValue?.actual_support_minutes??''" placeholder="空欄は実績時刻から確認" class="mt-1 block w-full rounded border-gray-300" @change="set('actual_support_minutes',$event.target.value===''?null:Number($event.target.value))" /></label>
   <label class="block text-sm">支援が計画より短くなった理由<select aria-label="支援が計画より短くなった理由" :value="modelValue?.shortening_reason||'none'" class="mt-1 block w-full rounded border-gray-300" @change="set('shortening_reason',$event.target.value)"><option value="none">短縮なし・未確認</option><option value="user">児童・保護者の都合</option><option value="school">学校の都合</option><option value="traffic">交通事情など事業所外の事情</option><option value="facility">事業所の都合</option></select></label>
   <label class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="modelValue?.extension_requested" @change="set('extension_requested',$event.target.checked)" />延長支援の算定を確認する</label>
   <div v-if="modelValue?.extension_requested" class="space-y-3">
    <p class="text-xs text-gray-600">送迎・待機時間を除いた支援実績と、その時間帯の配置を記録します。</p>
    <div v-for="[side,label] in sides" :key="side" class="rounded border p-3">
     <h5 class="mb-2 text-sm font-semibold">{{label}}（計画 {{plan?.extension_plan?.[side+'_minutes']||0}}分）</h5>
     <div class="grid grid-cols-2 gap-3 sm:grid-cols-3"><label v-for="[key,title] in numbers" :key="key" class="text-xs">{{title}}<input type="number" min="0" max="1440" :aria-label="label+' '+title" :value="modelValue?.[side+'_'+key]??0" class="mt-1 block w-full rounded border-gray-300" @change="set(side+'_'+key,Number($event.target.value))" /></label></div>
    </div>
    <label class="block text-sm">延長が計画より短くなった理由<select aria-label="延長が計画より短くなった理由" :value="modelValue?.extension_shortening_reason||'none'" class="mt-1 block w-full rounded border-gray-300" @change="set('extension_shortening_reason',$event.target.value)"><option value="none">短縮なし・未確認</option><option value="user">児童・保護者の都合</option><option value="facility">事業所の都合</option></select></label>
    <label class="block text-sm">運営規程の営業時間（分）<input type="number" min="0" max="1440" :value="modelValue?.opening_minutes??''" class="mt-1 block w-full rounded border-gray-300" @change="set('opening_minutes',Number($event.target.value))" /></label>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="modelValue?.transport_excluded" @change="set('transport_excluded',$event.target.checked)" />送迎時間を除いて記録した</label>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="modelValue?.requirements_confirmed" @change="set('requirements_confirmed',$event.target.checked)" />届出・計画・同意と、全延長時間帯の配置を確認した</label>
    <label class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="modelValue?.extension_confirmed" @change="set('extension_confirmed',$event.target.checked)" />延長支援の実施記録を確認済み</label>
   </div>
  </div>
 </details>
</template>
