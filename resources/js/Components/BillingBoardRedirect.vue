<script setup>
// 旧画面で、請求の状態を変える作業を請求ボードへ案内する（フェーズ5：道を1本にする）。
import { Link } from '@inertiajs/vue3'
defineProps({
  month: { type: String, default: null },
  task: { type: String, required: true },
})
</script>

<template>
  <div role="note" class="rounded-lg border border-blue-200 bg-blue-50 p-4 text-sm text-slate-800" data-testid="billing-board-redirect">
    <p class="font-semibold text-blue-900">この画面は確認用です</p>
    <p class="mt-1">{{ task }}は、請求ボードで行います。請求ボードでは、児童ごとに次の作業とその理由を確認しながら進められます。</p>
    <Link :href="route('billing.workflow.index', month ? { month } : {})" class="mt-3 inline-block rounded-md bg-blue-700 px-4 py-2 font-semibold text-white hover:bg-blue-800">請求ボードを開く</Link>
  </div>
</template>
