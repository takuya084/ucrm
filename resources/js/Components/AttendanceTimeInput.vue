<script setup>
import TimeInput from './TimeInput.vue'
defineProps({modelValue: {type: String, default: ''}})
defineEmits(['update:modelValue', 'change'])
</script>
<template><TimeInput :model-value="modelValue" @update:model-value="$emit('update:modelValue', $event)" @change="$emit('change')" /></template>
