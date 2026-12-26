<script setup>
defineProps({ kind: { type:String, required:true } })

// Centers of the nine drawings in tools.webp, in source pixels.
const centers = {
  visit:[226,223], ride:[620,223], notes:[1028,223],
  home:[232,623], team:[623,623], bag:[623,623], bill:[1028,623],
  office:[226,1028], settings:[623,1028], sprout:[1028,1028],
}
const position = kind => (centers[kind] ?? centers.bag)
  .map(n => ((n - 200) / (1254 - 400) * 100) + '%').join(' ')
</script>

<template>
  <span aria-hidden="true" class="task-art" :style="{ backgroundPosition: position(kind) }"></span>
</template>

<style scoped>
.task-art {
  display:inline-block;
  aspect-ratio:1;
  flex:none;
  vertical-align:middle;
  background:url('/picturebook/tools.webp') no-repeat;
  background-size:313.5%;
}
</style>
