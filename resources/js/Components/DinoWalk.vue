<script setup>
import SchoolDino from './SchoolDino.vue'
</script>
<template>
  <svg class="dino-walk" aria-hidden="true" viewBox="0 0 610 435" fill="none">
    <path d="M43 326C4 253 57 178 131 159 206 140 185 23 352 22c166-1 162 166 218 227 87 97-37 161-184 161H201C111 410 65 379 43 326" fill="#bee5bb"/>
    <path d="M54 329q-63-108 28-78-18-99 36-67 30 18 27 115 57-67 77 13l-22 36Z" fill="#6ab88b"/>
    <path d="M438 362c-8-99 70-225 107-182 18 20-2 74-27 116 102-98 114 33-4 65" fill="#589e79"/>
    <ellipse cx="294" cy="368" rx="254" ry="39" fill="#82c595"/>
    <ellipse cx="297" cy="379" rx="144" ry="12" fill="#4f956b"/>
    <SchoolDino x="126" y="20" width="391" height="376"/>
    <g stroke-linecap="round" stroke-linejoin="round">
      <g transform="translate(99 329) rotate(-13)">
        <path d="M0 32V-7m0 36q0-24-24-23 2 22 24 23m0-9Q1 0 17 0 15 19 0 20" fill="#327653" stroke="#327653" stroke-width="4"/>
        <g fill="#fffdf2">
          <ellipse v-for="i in 6" :key="i" :transform="'translate(0 -21) rotate('+60*i+')'" cy="-13" rx="9" ry="13"/>
        </g>
        <circle cy="-21" r="9" fill="#ffb438"/>
      </g>
      <path d="m145 355-4-10m12 10 5-14m292 37 2-10m6 10 9-10" stroke="#28674b" stroke-width="5"/>
      <path d="M502 296q15 27-8 62m10-26 23-18" stroke="#255f48" stroke-width="5"/>
      <path d="M485 292q-2-24 11-10 11-27 16-1 19-13 11 7-15 34-38 4" fill="#ff8861"/>
      <path d="M420 114q29-6 41 14m-46 24q18-11 35 0" stroke="#fffcee" stroke-width="8"/>
      <g transform="translate(118 91) rotate(-22)">
        <path d="M-59 66q-39-37 4-46c29-6 9 31-10 12-22-21 28-59 58-35" stroke="#418662" stroke-dasharray="3 10" stroke-width="3"/>
        <path d="M0 10C-44 5-25-45-4-5 5-48 35-24 12 1L1 11" fill="#ffcc58" stroke="#254e37" stroke-width="3"/>
        <path d="m-3 0 5 12" stroke="#254e37" stroke-width="5"/>
      </g>
    </g>
  </svg>
</template>
