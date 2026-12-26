<script setup>
defineProps({ portrait: Boolean, reading: Boolean })
</script>

<template>
  <span v-if="portrait" class="school-dino" aria-hidden="true"></span>
  <img v-else-if="reading" class="reading-dino" alt="" src="/picturebook/reading.webp" width="900" height="600">
  <img v-else class="dino-walk" alt="" src="/picturebook/walk.webp" width="1080" height="1080" fetchpriority="high">
</template>

<style scoped>
/* Reuse the illustration at logo scale, framing the face and neck. */
.school-dino {
  display:inline-block;
  aspect-ratio:1;
  flex:none;
  border-radius:50%;
  background:#e1ecd6 url('/picturebook/walk.webp') 43% 3% / 152% auto no-repeat;
  box-shadow:inset 0 0 0 1px #315a3922;
  vertical-align:middle;
}
</style>
