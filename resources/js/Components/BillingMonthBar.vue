<script setup>
import {computed} from 'vue'
import {Link,usePage} from '@inertiajs/vue3'
const page=usePage()
const month=computed(()=>page.props.billingMonth)
defineProps({hasBoardLink:Boolean})
const active=computed(()=>month.value&&route().current('billing.*')&&!route().current('billing.settings.*')&&!route().current('billing.workflow.*')&&['admin','leader'].includes(page.props.auth.staff_role))
</script>
<template>
 <div v-if="active" class="border-b bg-slate-50 px-4 py-2 text-sm text-slate-700">
  <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-2">
   <span>{{page.props.billingMonthLabel}}</span>
   <Link v-if="!hasBoardLink" :href="route('billing.workflow.index',{month})" class="text-blue-800 underline">請求ボードへ戻る</Link>
  </div>
 </div>
</template>
