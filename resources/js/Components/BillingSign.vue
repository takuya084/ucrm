<script setup>
defineProps({kind:{type:String,required:true}})
</script>

<template>
  <svg class="billing-sign" :data-sign="kind" viewBox="0 0 20 20" fill="none"
    stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"
    aria-hidden="true" focusable="false">
    <path v-if="kind==='checked'" d="M3 10l5 5 9-10" stroke-width="2.6"/>
    <g v-else-if="kind==='waiting'"><circle cx="10" cy="10" r="8"/><path d="M10 5v5l3 2"/></g>
    <g v-else-if="kind==='fix'"><path d="M9 3q1-2 2 0l7 13q.6 1-1 1H3q-1.6 0-1-1Z"/><path d="M10 7v4m0 3v.1"/></g>
    <g v-else-if="kind==='entered'"><rect x="3" y="3" width="14" height="14" rx="3"/><path d="M7 8h6M7 12h4"/></g>
    <g v-else-if="kind==='unknown'"><circle cx="10" cy="10" r="8" stroke-dasharray="3 3"/><circle cx="10" cy="10" r="1"/></g>
    <g v-else-if="kind==='system'"><path d="M6 2h8l4 4v8l-4 4H6l-4-4V6Z M7 7l6 6m0-6-6 6"/></g>
    <g v-else-if="kind==='human'"><circle cx="10" cy="10" r="8"/><path d="M7.6 7.5a2.5 2.5 0 1 1 4 2c-1 .7-1.6 1-1.6 2M10 14.3v.1"/></g>
    <path v-else-if="kind==='outside'" d="M4 10h12"/>
  </svg>
</template>

<style scoped>
.billing-sign {display:inline-block;vertical-align:-.2em;width:1.2em;height:1.2em;flex:none}
[data-sign=checked] {color:var(--bill-ok)}
[data-sign=system],[data-sign=fix] {color:var(--bill-error)}
[data-sign=human],[data-sign=waiting] {color:var(--bill-wait)}
[data-sign=outside] {color:var(--bill-muted)}
</style>
