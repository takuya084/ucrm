<script setup>
import {computed} from 'vue'
const props=defineProps({paper:Array,person:String,month:String,selected:Array,standalone:Boolean})
const title=computed(()=>props.paper[0])
const kind=computed(()=>{
 const name=title.value
 if(name==='請求明細書')return 'statement'
 if(name.includes('受給者証'))return 'certificate'
 if(name.startsWith('利用者負担'))return 'agency'
 if(name.includes('通知')||name.includes('控え')||name.includes('結果票'))return 'notice'
 if(name==='出欠原簿'||name.includes('台帳')||name.includes('管理簿'))return 'ledger'
 return 'basis'
})
const issuer=computed(()=>{
 if(kind.value==='statement')return '障害児通所給付費　／　青空教室'
 if(kind.value==='agency')return title.value.includes('一覧表')?'星の家 → 青空教室（管理）':'管理事業所　星の家　／　上限月額 4,600円'
 if(kind.value==='certificate')return '通所給付決定　／　みどり市'
 if(title.value.includes('申立'))return 'みどり市　過誤受付'
 if(title.value.includes('送信')||title.value.includes('再提出'))return '電子請求受付システム'
 if(kind.value==='notice')return '国保連'
 return '青空教室'
})
const sections=computed(()=>{
 const rows=props.paper[2]
 if(kind.value==='statement')return [['給付費明細',rows.slice(0,3)],['請求額集計',rows.slice(3)]]
 if(kind.value==='certificate')return [['受給者欄',rows.slice(0,1)],['決定内容',rows.slice(1)]]
 return [['',rows]]
})
</script>
<template>
 <section class="paper" :class="kind" :aria-label="title">
  <h4 class="mb-2 font-semibold">{{title}}<span v-if="title==='出欠原簿'" class="float-right font-normal text-sm text-slate-600">{{issuer}}</span></h4>
  <p :class="standalone||!['basis','ledger'].includes(kind)?'my-2 text-sm':'sr-only print:not-sr-only'">{{person}}　{{month}} 利用分<span class="hidden print:inline">（練習用）</span></p>
  <div v-if="kind!=='basis'&&title!=='出欠原簿'" class="issuer">{{issuer}}</div>
  <table>
   <thead v-if="!['notice','certificate'].includes(kind)||paper[1].length>2"><tr><th v-for="h in paper[1]" :key="h" scope="col">{{h}}</th></tr></thead>
   <tbody v-for="[part,rows] in sections" :key="part">
    <tr v-if="part"><th scope="rowgroup" class="part" :colspan="paper[1].length">{{part}}</th></tr>
    <tr v-for="(line,n) in rows" :key="n" :data-match="selected?.includes(line) || undefined">
     <component :is="i===0?'th':'td'" v-for="(cell,i) in line" :key="i" :scope="i===0?'row':undefined">
      <span v-if="i===0&&selected?.includes(line)" class="pointer"><span class="sr-only">比較中 </span></span>{{cell}}
     </component>
    </tr>
   </tbody>
  </table>
  <div v-if="kind==='statement'" class="mt-2 text-sm text-slate-600">事例の単価・負担条件を使った抜粋です。</div>
 </section>
</template>
<style scoped>
.paper{min-width:0;overflow-wrap:anywhere}
table{width:100%;font-size:.925rem;font-variant-numeric:tabular-nums}
td,th{padding:.58rem .45rem;text-align:left;border-bottom:1px solid #dae1eb;font-weight:400}
thead th,.part{background:#f4f6f9;font-size:.875rem;color:#47556a}
.issuer{font-size:.875rem;color:#526176;margin-bottom:.65rem;text-align:right}
.statement,.agency,.certificate,.notice{border:1px solid #9baabd;padding:1rem}
:is(.statement,.agency,.certificate,.notice) h4{font:600 1.1rem/1.6 "Hiragino Mincho ProN",serif;text-align:center;letter-spacing:.065em}
:is(.statement,.agency,.certificate,.ledger) :is(th,td){border:1px solid #c3ccd6}
.statement td:last-child,.agency td:last-child{text-align:right;font-weight:600}
.statement tbody:last-child tr:last-child{border-top:2px solid #637488}
.part{font-weight:600;color:#263950}
.certificate th[scope=row],.notice th[scope=row]{width:40%;font-weight:600}
.certificate{border-top:4px double #60798d}
.notice{border-top:2px solid #60798d}
.notice td{font-weight:500}
.basis td{color:#344256}
[data-match]{background:var(--bill-soft);box-shadow:inset 3px 0 var(--bill-action);color:var(--bill-ink)}
[data-match] th{font-weight:600;border-left:3px solid currentColor}
@media(max-width:900px){td,th{padding:.55rem .25rem}.statement,.agency,.certificate,.notice{padding:.5rem}}
</style>
