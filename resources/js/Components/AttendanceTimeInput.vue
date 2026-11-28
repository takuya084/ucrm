<script setup>
import {attendanceTime} from '@/lib/attendanceTimeClipboard.mjs'
const props = defineProps({modelValue: {type: String, default: ''}, listId: {type: String, required: true}})
const emit = defineEmits(['update:modelValue', 'change'])
const commit = event => {
  try {
    const value = attendanceTime(event.target.value, props.modelValue)
    event.target.value = value
    if (value !== props.modelValue) { emit('update:modelValue', value); emit('change') }
  } catch (error) { event.target.value = props.modelValue; window.alert(error.message) }
}
</script>

<template>
  <input type="text" :list="listId" :value="modelValue" placeholder="未設定" autocomplete="off"
    @change="commit" @keydown.esc="$event.target.value = modelValue" />
</template>
