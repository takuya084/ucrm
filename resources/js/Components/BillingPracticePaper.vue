<script setup>
defineProps({paper:Array,person:String,month:String})
</script>

<template>
  <section class="paper" :aria-label="paper[0]">
   <div class="flex items-center justify-between gap-2">
    <h4 class="font-semibold">{{paper[0]}}</h4><span class="stamp">練習用</span>
   </div>
   <p class="my-2 text-sm">{{person}}　{{month}} 利用分</p>
   <table>
    <thead><tr><th v-for="h in paper[1]" :key="h" scope="col">{{h}}</th></tr></thead>
    <tbody><tr v-for="(line,n) in paper[2]" :key="n">
     <td v-for="(cell,i) in line" :key="i">{{cell}}</td>
    </tr></tbody>
   </table>
   <p class="mt-2 text-sm text-slate-600">架空の資料　青空教室</p>
  </section>
</template>

<style scoped>
.paper{padding:1rem 1.25rem;background:#fafbfc;border:1px solid var(--bill-line);border-radius:.4rem}
.paper h4{letter-spacing:.05em}
.stamp{flex:none;border:1px solid #8495a4;padding:1px .4rem;color:#455a71;font-size:.8rem}
table{width:100%;font-size:.9rem;font-variant-numeric:tabular-nums}
td,th{padding:.45rem .3rem;text-align:left;border-bottom:1px solid #dae1eb}
th{border-block:1px solid #a4b1bf;font-size:.85rem;color:#47556a}
@media(max-width:767px){
 .paper{padding:.75rem}
 .paper :is(th,td){font-size:.85rem;padding:.35rem .2rem}
}
</style>
