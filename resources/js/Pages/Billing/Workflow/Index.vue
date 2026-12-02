<script setup>
import {onMounted} from 'vue'
import {router} from '@inertiajs/vue3'
const props=defineProps({workflow:Object})
onMounted(()=>router.visit(route('billing.workflow.index',{month:props.workflow?.month}),{replace:true}))
</script>
<template><p role="status">請求ボードを開いています。</p></template>
