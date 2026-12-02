<script setup>
import {computed} from 'vue'
import {Link,usePage} from '@inertiajs/vue3'
const page=usePage()
const month=computed(()=>page.props.billingMonth)
const claim=computed(()=>{if(!month.value)return '';const [y,m]=month.value.split('-').map(Number);return `${m===12?1:m+1}月10日提出`})
const active=computed(()=>month.value&&route().current('billing.*')&&!route().current('billing.settings.*')&&!route().current('billing.workflow.*')&&['admin','leader'].includes(page.props.auth.staff_role))
</script>
<template><div v-if="active" class="border-b border-primary-100 bg-primary-50 px-4 py-2 text-sm"><div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-2"><span><strong>{{Number(month.slice(0,4))}}年{{Number(month.slice(5,7))}}月利用分</strong><span class="ml-3 text-gray-600">{{claim}}</span></span><Link :href="route('billing.workflow.index',{month})" class="font-medium text-primary-800 underline">請求ボードへ戻る</Link></div></div></template>
