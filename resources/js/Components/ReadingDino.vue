<script setup>
import SchoolDino from './SchoolDino.vue'
</script>

<template>
  <svg class="reading-dino" aria-hidden="true" viewBox="0 0 370 193" fill="none">
    <!-- A study desk. The book overlaps the figure to hide the legs. -->
    <path d="M33 193C43 70 116 147 143 65S334 2 350 193" fill="#bcdfb9"/>
    <path d="M19 193C-1 164 6 142 31 160 7 100 54 88 65 163 97 117 110 173 88 193M302 193C291 116 342 58 334 140 374 98 376 163 338 193" fill="#65a87b"/>
    <SchoolDino x="99" y="11" width="267" height="246" reading transform="rotate(-8 205 112)"/>
    <g stroke="#193f34" stroke-linejoin="round" stroke-linecap="round" stroke-width="3.3">
      <path d="M76 131q42-8 74 13 27-19 77-14l-8 62H84Z" fill="#fffdf5"/>
      <path d="M65 133q38-5 85 13 31-16 85-13l-9 63H78Z" fill="#ffcb57"/>
      <path d="M150 146v47m-74-54 39 9m57 2 48-11" stroke="#db9033" stroke-width="2"/>
      <path d="M150 146v47" stroke-width="3.2"/>
      <path d="M73 158q-17 2-10 19c7 14 29 7 26-4q2-6-5-8-1-10-11-7Zm160 0q17 2 10 19c-7 14-29 7-26-4q-2-6 5-8 1-10 11-7Z" fill="#7fbe94"/>
      <path d="m75 166 9-1m-6 7 10 1m142-7-8-1m6 7-10 1" stroke-width="2"/>
      <path d="M118 163q-9-12-14-4t14 21q18-12 14-21t-14 4" fill="#ff7356" stroke="none"/>
    </g>
    <path d="m89 99-13 3m16-17-17-6m26-6-7-13" stroke="#267951" stroke-width="5.5" stroke-linecap="round"/>
  </svg>
</template>
