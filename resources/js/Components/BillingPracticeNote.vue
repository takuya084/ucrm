<script setup>
defineProps({text:String})
</script>
<template><p v-if="text" class="bridge">{{text}}</p></template>
<style scoped>
.bridge{line-height:1.65;max-width:46em;overflow-wrap:anywhere}
@media(prefers-reduced-motion:no-preference){
 .bridge{animation:appear 160ms ease-out}
 @keyframes appear{from{opacity:.35;transform:translateY(-2px)}to{opacity:1;transform:none}}
}
</style>
