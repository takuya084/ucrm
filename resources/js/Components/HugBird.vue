<script setup>
defineProps({ happy: Boolean, small: Boolean })
</script>
<template>
  <svg aria-hidden="true" viewBox="0 0 142 130" fill="none" class="hug-bird">
    <g stroke-linecap="round" stroke-linejoin="round">
      <path d="M49 113l-7 10 13-2m32-9 7 10-13-2" stroke="#ffaf30" stroke-width="7"/>
      <path d="M41 68C24 74 6 57 5 68c-3 15 18 34 38 30m61-37c19-2 27-22 33-15 9 13-9 40-27 42" fill="#0054ad"/>
      <path d="M67 27C54 13 55 3 62 4c9 0 11 12 11 12s6-15 13-10c6 5-5 16-10 21" :fill="small ? '#ffad24' : '#0054ad'"/>
      <path d="M23 76C22 39 40 19 71 19s49 21 49 58c0 26-17 41-49 41S23 104 23 76" :fill="small?'#ffc449':'#0686f2'"/>
      <path d="M30 76c0-22 13-37 29-33 9 2 12 9 12 9s8-12 21-9c21 4 26 37 16 54-12 21-59 22-72 1-4-7-6-13-6-22" fill="#fff"/>
      <g fill="#ffaaa3"><ellipse cx="44" cy="82" rx="8" ry="4.8"/><ellipse cx="98" cy="82" rx="8" ry="4.8"/></g>
      <path v-if="happy" d="M44 72q6-12 13 0m28 0q6-12 13 0" stroke="#133960" stroke-width="5"/>
      <g v-else fill="#133960"><ellipse cx="51" cy="69" rx="4.8" ry="6.7"/><ellipse cx="91" cy="69" rx="4.8" ry="6.7"/></g>
      <path d="M61 78q10-13 20 0-10 16-20 0" fill="#ff8c32"/>
      <path d="M60 78q11-14 22 0-10 4-22 0" fill="#ffca39"/>
      <path d="M59 100q3 6 6 0m6 0q3 6 6 0" stroke="#d1ecff" stroke-width="3"/>
    </g>
  </svg>
</template>
