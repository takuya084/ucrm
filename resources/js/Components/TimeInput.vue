<script>
export default {inheritAttrs: false}
</script>
<script setup>
import {onMounted, onBeforeUnmount, onUpdated, ref} from 'vue'
import {bindCandidatePicker} from '../../../public/transport-grid/grid.js'
import '../../../public/transport-grid/grid.css'
import {computed} from 'vue'
import {timeChoices, displayTime, parseTime} from '@/lib/timeInput.mjs'
const props = defineProps({modelValue: {type: String, default: ''}, step: {type: Number, default: 5}, choices: Array})
const choices = computed(() => props.choices ?? timeChoices(props.step))
const current = computed(() => displayTime(props.modelValue))
const emit = defineEmits(['update:modelValue', 'change'])
const input = ref(null)
let destroyPicker
onMounted(() => {
  destroyPicker = bindCandidatePicker(input.value, () =>
    current.value && !choices.value.includes(current.value)
      ? [...choices.value, current.value].sort()
      : choices.value)
})
onUpdated(() => {
  const toggle = input.value?.nextElementSibling
  if (toggle) {toggle.disabled = input.value.disabled;if (input.value.disabled) input.value.dispatchEvent(new KeyboardEvent('keydown', {key:'Escape'}))}
})
onBeforeUnmount(() => destroyPicker?.())
const commit = event => {
  try {
    const value = parseTime(event.target.value, {choices: choices.value, existing: props.modelValue, message: props.step === 5 && !props.choices ? '時刻は00:00〜23:55の5分刻みで指定してください。変更していません。' : '候補にある時刻を指定してください。変更していません。'})
    event.target.value = value
    if (value !== current.value) { emit('update:modelValue', value); emit('change') }
  } catch (error) { event.target.value = current.value; window.alert(error.message) }
}
</script>

<template>
  <span class="attendance-time-picker">
    <input ref="input" v-bind="$attrs" type="text" :value="current" :aria-label="$attrs['aria-label'] || '時刻'" placeholder="未設定" autocomplete="off"
      @change="commit" @keydown.esc="$event.target.value = current" />
  </span>
</template>

<style scoped>
.attendance-time-picker {position:relative;display:block;width:100%;margin-top:.25rem}
.attendance-time-picker > input {margin-top:0;padding-right:36px;min-width:0;max-width:100%}
.attendance-time-picker :deep(.tg-picker-toggle) {position:absolute;right:1px;top:1px;bottom:1px;width:30px;min-height:0;border:0;border-radius:0 5px 5px 0;padding:0;background:#f1f5f9;color:#475569;box-shadow:none}
.attendance-time-picker :deep(.tg-picker-toggle:hover) {background:#e0efff;color:#0052a3}
</style>
