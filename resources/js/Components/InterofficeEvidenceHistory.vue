<script setup>
defineProps({entries: Array, statuses: Object, services: Object})
</script>

<template>
  <details v-if="entries.length" class="mt-3 text-sm">
    <summary class="cursor-pointer text-blue-800">確認履歴（{{ entries.length }}件）</summary>
    <ol class="mt-2 space-y-2">
      <li v-for="entry in entries" :key="entry.id" class="border-l-2 border-slate-200 pl-3">
        <p>{{ entry.recorded_at }}　{{ entry.actor ?? '担当者情報なし' }}　{{ statuses[entry.status] }}</p>
        <p v-if="entry.contact_date">連絡日 {{ entry.contact_date }}</p>
        <p v-if="entry.visits?.length">{{ entry.visits.map(visit => [visit.date, services[visit.type], visit.start ? `${visit.start}〜${visit.end}` : ''].filter(Boolean).join(' ')).join('、') }}</p>
        <p v-else-if="entry.status === 'complete'">利用0日を確認済み</p>
        <p class="whitespace-pre-wrap break-words text-slate-700">{{ entry.reference }}</p>
      </li>
    </ol>
  </details>
</template>
