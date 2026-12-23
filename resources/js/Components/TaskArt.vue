<script setup>
defineProps({ kind:String })
</script>
<template>
  <svg aria-hidden="true" viewBox="0 0 72 64" width="66" height="60" fill="none" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round">
    <g v-if="kind==='visit'" transform="rotate(-9 36 32)">
      <rect x="12" y="12" width="48" height="46" rx="9" fill="#fff" stroke="#1683dd"/>
      <path d="M14 25h44" stroke="#1683dd"/><path d="M25 7v10m22-10v10" stroke="#07589c" stroke-width="6"/>
      <path d="m25 40 8 8 14-16" stroke="#0aaf85" stroke-width="6"/>
    </g>
    <g v-else-if="kind==='ride'">
      <path d="M6 48V23q0-11 12-11h29q9 0 12 10l7 20v7H6" fill="#ffcf48" stroke="#dd831e"/>
      <path fill="#fff" d="M12 20h12v13H12zm17 0h11v13H29zm16 0h8l5 13H45z"/>
      <path d="M10 41h35" stroke="#f48728"/>
      <g fill="#fff" stroke="#244871" stroke-width="5"><circle cx="20" cy="50" r="7"/><circle cx="53" cy="50" r="7"/></g>
    </g>
    <g v-else transform="rotate(8 36 32)">
      <path d="M36 17Q27 9 7 13v39q15-3 29 4 13-7 29-4V13q-20-4-29 4v39" fill="white" stroke="#00947a"/>
      <path d="M15 24l12 2m-12 7 12 2m-12 7 12 2" stroke="#5ac5af"/>
      <path d="M43 40 57 9l9 4-14 31-10 5z" fill="#ffb84e" stroke="#df7d26"/>
    </g>
  </svg>
</template>
