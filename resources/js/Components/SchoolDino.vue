<script setup>
defineProps({ portrait: Boolean, reading: Boolean })
</script>

<template>
  <svg class="school-dino" :viewBox="portrait ? '8 0 252 182' : '0 0 446 410'"
       aria-hidden="true" fill="#7fbe94" stroke="#173e34" :stroke-width="portrait ? 10 : 5"
       stroke-linecap="round" stroke-linejoin="round">
    <g v-if="!portrait">
      <!-- Tail, back foot and the far arm -->
      <path d="M238 307q55-39 88-19c26 16 68 14 94-36 5-9 13-6 13 4-2 78-76 134-188 95Z"/>
      <path d="M295 342q86 7 132-67c-17 65-83 93-132 82Z" fill="#ffe4a0" stroke="none"/>
      <path d="M326 287q15-19 24 7m5-1q6-19 19-1m3-3q2-18 15-8" fill="#40936d"/>
      <path d="M156 319c-14 18-18 39-18 47-27 2-38 24-20 26h67q15 0 15-14l14-47Z" fill="#56a779"/>
      <path d="M114 391q3-14 14-12m2 12q2-11 13-12" fill="#fff3d7" stroke-width="3"/>
      <path d="M159 231c-37-13-61 11-48 31q8 15 44 3" fill="#5aa97d"/>
      <!-- School bag -->
      <g transform="rotate(12 300 234)">
        <rect x="283" y="155" width="36" height="29" rx="14" fill="#fe6a54"/>
        <rect x="249" y="169" width="112" height="124" rx="26" fill="#df453d"/>
        <path d="M297 170h39q28 0 28 30v23q0 14-16 14h-45q-9 0-9-10v-31q0-20-15-23Z" fill="#ff6853"/>
        <rect x="305" y="244" width="47" height="34" rx="10" fill="#ff7457" stroke-width="4"/>
        <path d="M313 190h26" stroke="#ffac89" stroke-width="6"/>
        <rect x="320" y="224" width="18" height="18" rx="5" fill="#ffda73" stroke-width="4"/>
      </g>
      <path d="M208 68C267 74 252 187 275 228c20 36 50 80 16 115-32 34-126 44-158-5-19-30-8-76 17-115 13-20 25-52-4-81Z"/>
      <path d="M153 147c26 35 12 58-5 87-34 58-29 121 44 131 60-39 46-85 18-121-36-45 24-82-49-126Z" fill="#ffe7a6" stroke="none"/>
      <path d="M154 231q16 9 35 7m-52 31q31 13 61 5m-65 33q26 14 63 11" fill="none" stroke="#e6bc76" stroke-width="4"/>
      <path d="M146 142q37 29 4 81c-25 39-36 85-17 115 13 19 35 29 61 30" fill="none"/>
      <path d="M236 182q29-13 48 1l9 18q-21-8-49 1c-25 9-45 41-59 79l-21-5c6-32 39-82 72-93Z" fill="#ff634f"/>
      <path d="M200 276q35-40 92-35l8 21q-48-1-74 25" fill="#df453d"/>
      <path d="M260 230c12 41-43 63-76 41-18-12-2-35 17-28 9 3 13-1 19-10"/>
      <path d="M181 259q2-4 9-4m-3 17q2-6 8-6" stroke-width="3" fill="none"/>
      <path d="M237 303c-27 9-18 46-15 61-24 2-37 30-13 30h69c20 0 16-22 12-41q24-43-10-62"/>
      <path d="M206 392q2-16 14-13l5 13m3 0q2-15 13-12l6 12" stroke-width="3" fill="#fff3d7"/>
      <g fill="#4c9b72" stroke="none">
        <ellipse cx="273" cy="318" rx="11" ry="9"/><circle cx="286" cy="335" r="5"/>
        <circle cx="251" cy="304" r="5"/><circle cx="338" cy="317" r="7"/><circle cx="358" cy="320" r="4"/>
      </g>
    </g>
    <!-- The same silhouette at logo and illustration sizes. -->
    <path d="M103 44Q112 7 136 28Q164-9 181 26Q219 6 220 49Q248 44 244 79" fill="#45926c"/>
    <path :d="'M56 69C84 63 91 23 147 22c55-2 94 29 100 81' +
       (portrait ? 'Q259 172 169 161' : 'Q259 124 259 177') +
       (portrait ? 'Q118 177 65 165' : 'M185 124Q145 173 65 165') +
       'C1 160 5 79 56 69'"/>
    <path v-if="!portrait" d="M182 88l61 0 13 84-54 5q-2-30-30-45Z" stroke="none"/>
    <path d="M33 144q44 18 105-20 27-1 43-1C149 160 65 179 33 144" fill="#ffe7a6" stroke="none"/>
    <path d="M27 137q45 33 115-17m-9-1 16 3" :stroke-width="portrait?7:4.5" fill="none"/>
    <ellipse cx="45" cy="109" rx="5" ry="6.5" stroke="none" fill="#18372f"/>
    <g :transform="reading ? 'translate(-6 7)' : undefined">
      <ellipse cx="144" cy="86" rx="16" ry="19" fill="#16342d" stroke="none"/>
      <circle cx="139" cy="79" r="5" stroke="none" fill="#fff"/>
    </g>
    <ellipse cx="183" cy="106" rx="16" ry="8" stroke="none" fill="#ff9578"/>
    <g stroke="none" fill="#489971">
      <ellipse cx="183" cy="48" rx="12" ry="7" transform="rotate(22 183 48)"/>
      <circle cx="206" cy="65" r="6"/><circle cx="159" cy="43" r="4"/>
    </g>
  </svg>
</template>
