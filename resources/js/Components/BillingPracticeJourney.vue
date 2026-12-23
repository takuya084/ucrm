<script setup>
defineProps({situation:String,task:String,steps:Array,progress:String})
</script>
<template>
 <div class="journey">
  <dl>
   <dt><span aria-hidden="true">○</span> 状況</dt><dd data-testid="course-goal">{{situation}}</dd>
   <dt><span aria-hidden="true">◇</span> 課題</dt><dd>{{task}}</dd>
  </dl>
  <div class="plan" data-testid="resolution">
   <div class="line"><strong>解決手順</strong><span data-testid="count">進捗　{{progress}}</span></div>
   <ol>
    <li v-for="(item,i) in steps" :key="i" :aria-current="['current','review'].includes(item.state)?'step':undefined">
     <span>{{({done:'完了',current:'いまここ',review:'明細の照合待ち',later:'未完了',wait:'待機'})[item.state]||i+1}}</span>
     {{item.title}}
    </li>
   </ol>
  </div>
 </div>
</template>
<style scoped>
.journey{margin:1rem 0;line-height:1.6}
dl{display:grid;grid-template-columns:max-content 1fr;gap:.45rem 1rem}
dt,.line{font-weight:500;color:#40536a}
dt span{font-weight:700}
.plan{margin-top:1rem}
.line,ol{display:flex;flex-wrap:wrap;gap:.4rem 1.2rem}
.line{justify-content:space-between;font-size:.94rem;margin-bottom:.4rem}
li{max-width:100%;color:#526478;overflow-wrap:anywhere}
li span{font-size:.88rem;margin-right:.25rem}
li[aria-current]{color:var(--bill-action);font-weight:600}
</style>
