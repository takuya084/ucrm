<script>
export default {inheritAttrs: false}
</script>
<script setup>
import {ref, watch} from 'vue'
import TimeInput from './TimeInput.vue'
const props = defineProps({modelValue: {type:String, default:''}})
const emit = defineEmits(['update:modelValue','change'])
const date=ref(''),time=ref('')
let lastEmitted
watch(()=>props.modelValue, value=>{
  if(value===lastEmitted)return
  const match=String(value??'').match(/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/)
  date.value=match?.[1]??'';time.value=match?.[2]??''
},{immediate:true})
function commit(){
  lastEmitted=date.value&&time.value?`${date.value}T${time.value}`:''
  emit('update:modelValue',lastEmitted);emit('change')
}
</script>
<template>
 <span class="date-time-input">
  <input v-bind="$attrs" type="date" v-model="date" :aria-label="($attrs['aria-label']||'日時')+'の日付'" :required="($attrs.required!==undefined&&$attrs.required!==false)||!!time" @change="commit" />
  <TimeInput v-bind="$attrs" v-model="time" :step="1" :aria-label="($attrs['aria-label']||'日時')+'の時刻'" :required="($attrs.required!==undefined&&$attrs.required!==false)||!!date" @change="commit" />
 </span>
</template>
<style scoped>.date-time-input{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:.5rem;align-items:end}.date-time-input>input{min-width:0;max-width:100%}</style>
