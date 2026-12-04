<script setup>
import {billingText} from '@/billing/text'
import Layout from '@/Layouts/Authenticated.vue'
import {Head,Link} from '@inertiajs/vue3'
const props=defineProps({review:Object,history:Object,guide:Object})
const t=(key,values={})=>billingText(props.guide,key,values)
const money=value=>Number(value).toLocaleString()+t('ui_08002c6675')
</script>
<template>
 <Head :title="t('ui_c8c20016b7')" />
 <Layout>
  <template #header><h1 class="text-xl font-bold">{{t('ui_c8c20016b7')}}</h1><p class="mt-1 text-sm">{{review.month_label}} ／ {{review.name}}</p></template>
  <div class="mx-auto max-w-4xl space-y-5 px-4 py-6">
   <section class="rounded-lg border bg-white p-5"><h2 class="font-semibold">{{t('ui_ee5c39fd0b')}}</h2><dl class="mt-4 grid gap-4 sm:grid-cols-3"><div><dt>{{t('ui_168f40f68c')}}</dt><dd class="mt-1 font-semibold">{{money(review.total)}}</dd></div><div><dt>{{t('ui_569651d9d0')}}</dt><dd data-testid="review-paid" class="mt-1 font-semibold">{{money(review.paid)}}</dd></div><div><dt>{{t('ui_60fd86964b')}}</dt><dd class="mt-1">{{review.paid_at||t('ui_e5c0826623')}}</dd></div></dl><p v-if="review.overpayment" role="alert" class="mt-4 rounded border border-amber-300 bg-amber-50 p-3">{{t('ui_da66921016')}}{{money(review.overpayment)}}{{t('ui_d2dc27d802')}}</p><p class="mt-4 text-sm text-slate-600">{{t('ui_1e1fb84ea9')}}</p></section>
   <section class="rounded-lg border bg-white p-5"><h2 class="font-semibold">{{t('ui_5f33c80b4d')}}</h2><p class="mt-2 text-xs text-slate-600">{{t('ui_f8f4d4276b')}}</p><div v-for="(entry,index) in history.data" :key="index" class="mt-4 border-t pt-3"><p class="text-sm font-semibold">{{entry.recorded_at}}</p><ul class="mt-2 space-y-1 text-sm"><li v-for="change in entry.changes" :key="change.label">{{change.label}}：{{change.before}} → {{change.after}}</li></ul><p v-if="!entry.changes.length" class="mt-1 text-sm text-slate-500">{{t('ui_aae0e7f5bc')}}</p></div><p v-if="!history.data.length" class="mt-4 text-sm">{{t('ui_62d4a555a8')}}</p><nav :aria-label="t('ui_c0a0a483f2')" class="mt-5 flex gap-5"><Link v-if="history.prev_page_url" :href="history.prev_page_url" class="text-blue-800 underline">{{t('ui_c0ca954ce0')}}</Link><Link v-if="history.next_page_url" :href="history.next_page_url" class="text-blue-800 underline">{{t('ui_66c6d79e6b')}}</Link></nav></section>
  </div>
 </Layout>
</template>
