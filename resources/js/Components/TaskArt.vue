<script setup>
defineProps({ kind: { type:String, required:true } })
</script>
<template>
  <svg class="task-art" viewBox="0 0 48 48" width="48" height="48" aria-hidden="true"
    stroke="#184838" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" fill="#fffdf6">
    <g v-if="kind==='visit'" transform="rotate(-6 24 24)">
      <rect x="6" y="9" width="36" height="33" rx="7"/>
      <path d="M6 19v-3q0-7 7-7h22q7 0 7 7v3Z" fill="#ff866b"/>
      <path d="M15 5v8m18-8v8M16 30l5 5 10-10" fill="none" stroke-width="3.5"/>
    </g>
    <g v-else-if="kind==='ride'">
      <path d="M3 35V16q0-6 6-6h23q5 0 7 6l5 12v7Z" fill="#ffcf62"/>
      <path d="M9 16h13v9H9zm19 0h6l4 9H28z" stroke-width="2"/>
      <circle cx="13" cy="35" r="5" fill="#305847"/><circle cx="35" cy="35" r="5" fill="#305847"/>
      <path d="M6 29h15" stroke="#e57944"/>
    </g>
    <g v-else-if="kind==='notes'" transform="rotate(7 24 24)">
      <path d="M5 9q9-4 19 1 10-5 19-1v30q-8-4-19 1-10-5-19-1z" fill="#b3e3c3"/>
      <path d="M24 10v29m-13-21 7 1m-7 6 7 1" fill="none"/>
      <path d="M30 27 38 5l7 3-9 22-6 4z" fill="#ffbf52"/>
    </g>
    <g v-else-if="kind==='home'">
      <path d="m7 21 17-15 17 15v20H7z" fill="#ffe29a"/>
      <path d="M3 23 24 5l21 18" fill="none" stroke-width="4"/>
      <path d="M19 41V29q5-7 10 0v12"/>
    </g>
    <g v-else-if="kind==='team'">
      <circle cx="15" cy="16" r="8" fill="#ffd374"/><circle cx="33" cy="18" r="7" fill="#ff9578"/>
      <path d="M24 40v-6c0-12 20-12 21 3v3Z" fill="#fee4ab"/>
      <path d="M3 40v-3c0-16 25-16 25 0v3Z" fill="#9fd5b1"/>
    </g>
    <g v-else-if="kind==='bill'">
      <path d="M10 5h28v38l-7-4-7 4-7-4-7 4Z" fill="#fff6db"/>
      <path d="m17 13 7 7 7-7m-7 7v11m-6-10h12m-12 5h12" fill="none"/>
    </g>
    <g v-else-if="kind==='office'">
      <rect x="7" y="6" width="34" height="36" rx="5" fill="#a1d6b2"/>
      <path d="M15 15h3m12 0h3m-18 8h3m12 0h3M20 42V31h8v11"/>
    </g>
    <g v-else-if="kind==='settings'">
      <path d="M5 15h38M5 33h38" stroke-width="3.5"/>
      <circle cx="16" cy="15" r="7" fill="#ff9276"/><circle cx="32" cy="33" r="7" fill="#ffdc7c"/>
    </g>
    <g v-else>
      <path d="M17 12V9c0-8 14-8 14 0v3"/>
      <rect x="7" y="10" width="34" height="33" rx="9" fill="#ff866c"/>
      <path d="M7 23h34M16 31h16v7H16Z" fill="#ffce64"/>
      <rect x="20" y="19" width="8" height="8" rx="2" fill="#ffdb85"/>
    </g>
  </svg>
</template>
