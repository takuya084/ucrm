<script setup>
import Layout from '@/Layouts/Authenticated.vue'
import {Head,Link} from '@inertiajs/vue3'
defineProps({review:Object,history:Object})
const money=value=>Number(value).toLocaleString()+'円'
</script>
<template>
 <Head title="請求書・入金記録の確認" />
 <Layout>
  <template #header><h1 class="text-xl font-bold">請求書・入金記録の確認</h1><p class="mt-1 text-sm">{{review.month_label}} ／ {{review.name}}</p></template>
  <div class="mx-auto max-w-4xl space-y-5 px-4 py-6">
   <Link :href="route('billing.workflow.index',{month:review.month})" class="text-blue-800 underline">請求ボードへ戻る</Link>
   <section class="rounded-lg border bg-white p-5"><h2 class="font-semibold">現在の請求書と入金記録</h2><dl class="mt-4 grid gap-4 sm:grid-cols-3"><div><dt>請求額</dt><dd class="mt-1 font-semibold">{{money(review.total)}}</dd></div><div><dt>累計入金</dt><dd data-testid="review-paid" class="mt-1 font-semibold">{{money(review.paid)}}</dd></div><div><dt>入金日</dt><dd class="mt-1">{{review.paid_at||'記録なし'}}</dd></div></dl><p v-if="review.overpayment" role="alert" class="mt-4 rounded border border-amber-300 bg-amber-50 p-3">入金記録が請求額を{{money(review.overpayment)}}超えています。振込明細・領収書と、下の変更記録を照合してください。</p><p class="mt-4 text-sm text-slate-600">この画面は確認専用です。実際の入金と入力内容が異なる場合は、元の記録を残して訂正内容を確認してください。返金などの取扱いは、事業所の責任者へ確認してください。</p></section>
   <section class="rounded-lg border bg-white p-5"><h2 class="font-semibold">請求額・入金の変更記録</h2><p class="mt-2 text-xs text-slate-600">日時はアプリで変更を記録した時刻です。記録のない入金や返金を推測して表示することはありません。</p><div v-for="(entry,index) in history.data" :key="index" class="mt-4 border-t pt-3"><p class="text-sm font-semibold">{{entry.recorded_at}}</p><ul class="mt-2 space-y-1 text-sm"><li v-for="change in entry.changes" :key="change.label">{{change.label}}：{{change.before}} → {{change.after}}</li></ul><p v-if="!entry.changes.length" class="mt-1 text-sm text-slate-500">入金額・請求額以外の変更記録</p></div><p v-if="!history.data.length" class="mt-4 text-sm">この請求書の変更記録はありません。現在の入金記録と振込明細を確認してください。</p><nav aria-label="変更記録のページ" class="mt-5 flex gap-5"><Link v-if="history.prev_page_url" :href="history.prev_page_url" class="text-blue-800 underline">前の記録</Link><Link v-if="history.next_page_url" :href="history.next_page_url" class="text-blue-800 underline">次の記録</Link></nav></section>
  </div>
 </Layout>
</template>
