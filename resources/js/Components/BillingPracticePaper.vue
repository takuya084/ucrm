<script setup>
defineProps({paper:Array,person:String,month:String,selected:Array,standalone:Boolean})
</script>
<template>
 <section class="paper" :aria-label="paper[0]">
  <h4 class="mb-2 font-semibold">{{paper[0]}}</h4>
  <p :class="standalone?'my-2 text-sm':'sr-only print:not-sr-only'">{{person}}　{{month}} 利用分<span class="hidden print:inline">（練習用）</span></p>
  <table>
   <thead><tr><th v-for="h in paper[1]" :key="h" scope="col">{{h}}</th></tr></thead>
   <tbody>
    <tr v-for="(line,n) in paper[2]" :key="n" :data-match="selected?.includes(line) || undefined">
     <component :is="i===0?'th':'td'" v-for="(cell,i) in line" :key="i" :scope="i===0?'row':undefined">
      <span v-if="i===0&&selected?.includes(line)" class="pointer"><span class="sr-only">比較中 </span><span aria-hidden="true">› </span></span>{{cell}}
     </component>
    </tr>
   </tbody>
  </table>
  <p v-if="paper[0]==='請求明細書'||paper[0]==='算定条件表'" class="mt-2 text-sm text-slate-600">教材用の模擬計算です。単価・負担条件は事例ごとに異なります。</p>
 </section>
</template>
<style scoped>
.paper {min-width:0;overflow-wrap:anywhere}
table {width:100%;font-size:.925rem;font-variant-numeric:tabular-nums}
td,th {padding:.6rem .4rem;text-align:left;border-bottom:1px solid #dae1eb;font-weight:400}
thead th {background:#f4f6f9;font-size:.875rem;color:#47556a}
[data-match] {background:#edf4ff;box-shadow:inset 3px 0 #215fc1;color:#143e79}
.pointer {font-weight:bold}
@media(max-width:900px){td,th{padding:.55rem .25rem}}
</style>
