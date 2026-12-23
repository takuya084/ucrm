<script setup>
import HugBird from './HugBird.vue'
</script>
<template>
  <svg viewBox="0 0 440 175" fill="none" aria-hidden="true" class="hug-meadow">
    <g fill="white">
      <path d="M8 72c-7-9 2-19 13-18 0-25 38-28 42-4 19-5 28 21 10 22Z"/>
      <path d="M258 40c-5-7 2-13 10-13 3-19 26-16 28 0 12-2 18 13 6 13Z"/>
    </g>
    <g transform="translate(372 43)" stroke="#ffce48" stroke-width="5.5" stroke-linecap="round">
      <path v-for="n in 10" :key="n" :transform="'rotate('+36*n+')'" d="M0 31v6"/>
      <circle r="23" fill="#ffe873" stroke="none"/>
    </g>
    <path class="hug-grass" d="M15 175Q215 224 440 175L365 163H63Z" fill="#96df84"/>
    <path fill="#6dd7bc" d="M115 175Q376 33 440 175Z"/>
    <path fill="#bce996" d="M15 175q111-89 293 0"/>
    <g transform="translate(308 74)">
      <path fill="#fff9dc" d="M2 29 32 3l31 26v37H2z"/><path d="M-2 31 31 1l36 30" stroke="#ff8066" stroke-linecap="round" stroke-linejoin="round" stroke-width="10"/>
      <path fill="#258be8" d="M12 67V48a8 8 0 0 1 16 0v19"/><rect x="39" y="37" width="14" height="15" rx="3" fill="#87d7ff"/>
    </g>
    <path fill="#96df84" d="M178 175Q383 83 440 175Z"/>
    <HugBird x="87" y="17" width="154" height="145" happy transform="rotate(-10 160 90)"/>
    <HugBird x="215" y="76" width="94" height="86" small transform="rotate(9 268 115)"/>
    <g stroke="#fff" stroke-width="4.5" stroke-linecap="round">
      <path d="M94 46l-9-4m21-11-5-9m135 30 8-9m-2 21 10-1"/>
      <path v-for="x in [65,202,334,397]" :key="x" :transform="'translate('+x+' '+(158-x%13)+')'" d="M-5 0H5m-8-5 6 10m-6 0 6-10"/>
    </g>
  </svg>
</template>
