<script setup>
import BillingSign from './BillingSign.vue'
import {computed} from 'vue'
import {dailyRows,conflicts} from '@/billing/stageSheet.mjs'
const props=defineProps({row:Object,board:Object,reading:String,recordId:Number})
defineEmits(['open','edit','check'])
const days=computed(()=>dailyRows(props.row))
const labels={attended:'出席',absent:'欠席',absent_notice:'欠席連絡',cancel:'取消'}
const fields=['check_in_time','check_out_time']
const problem=(day,field)=>day.problems.find(w=>w.field===field)
const correction=(item)=>item.key.startsWith('guardian:')?(item.blocking?'相違を照合':'保護者未確認'):item.title.replace(/^\d{4}-\d\d-\d\d /,'')
</script>
<template>
 <p v-if="reading" class="font-medium">保存前の日別実績　{{row.display_name}}</p>
 <div v-else class="flex flex-wrap items-baseline justify-between gap-1 py-2 text-sm">
  <p><b>登録{{new Set(row.actual.snapshot[0].map(d=>d.date)).size}}日分</b>　{{row.actual.issues.length||days.some(d=>conflicts(d.record).length)?'原簿と照合し、不備を修正':'時刻の自動検査済み。原簿と一致すれば修正不要です。'}}</p>
  <p class="text-slate-700">{{row.actual.done&&!row.actual.issues.length?'実績締め済み':board.close_available?'職員の照合・締め前':board.close_from+' から締め可能'}}</p>
 </div>
 <div v-if="row.actual.changed" role="alert" class="mb-2 border-l-4 border-amber-600 bg-amber-50 p-2">
  <b>締め後の変更を再確認</b>
  <p v-if="!row.differences.length">変更箇所を特定できません。前回の原簿と照合してください。</p>
  <p v-for="diff in row.differences"  :key="diff">{{diff}}</p>
 </div>
 <table class="days w-full table-fixed text-left text-sm" aria-label="出欠と利用実績を確認">
  <thead class="bg-slate-100 text-slate-700"><tr>
   <th scope="col">日付</th><th scope="col">出欠</th><th scope="col">来所</th><th scope="col">退所</th><th scope="col" class="w-1/4">照合・確認</th><th scope="col">登録内容</th>
  </tr></thead>
  <tbody>
   <template v-for="day in days" :key="day.date+'-'+day.record?.id">
   <tr :data-day="day.date" class="border-b"
       :class="day.missing||day.problems.length||day.checks.some(w=>w.blocking)?'bg-amber-50/50':'bg-white'">
    <th scope="row"><span v-if="reading===day.date" class="block text-blue-900">編集中</span><time :datetime="day.date">{{day.date.slice(5)}}</time></th>
    <td data-label="出欠">
     <button v-if="day.missing&&!row.finalized&&!reading" type="button" class="fix" :aria-label="day.missing.title+'　'+day.missing.link" @click="$emit('open',day.missing)"><BillingSign kind="fix"/> 未登録<span class="sr-only">{{day.missing.title}}</span></button>
     <span v-else>{{day.missing?(row.finalized?'未登録・確定済み':'未登録'):labels[day.record?.status]||'記録なし'}}</span>
     <small v-if="day.missing" class="block text-amber-950">送迎予定あり</small>
    </td>
    <td v-for="(field,i) in fields" :key="field" :data-label="i?'退所':'来所'">
     <span v-if="!day.record" class="text-xs text-slate-600">{{day.missing?'出欠登録後':'記録なし'}}</span>
     <template v-else-if="problem(day,field)">
      <button v-if="!reading&&!row.finalized" type="button" class="fix" :aria-label="problem(day,field).title+'　'+problem(day,field).link" @click="$emit('open',problem(day,field))">
       <BillingSign kind="fix"/> {{day.record[field]||'未入力'}}<small :class="day.record[field]?'block':'sr-only'">{{problem(day,field).title}}</small>
      </button>
      <span v-else class="text-red-900">{{problem(day,field).title}}<span v-if="row.finalized">（確定済み）</span></span>
     </template>
     <span v-else>{{day.record[field]?.slice(0,5)||(day.record.status==='attended'?'記録なし':'—')}}</span>
    </td>
    <td data-label="照合・確認">
     <a v-for="item in day.checks" :key="item.key" :href="reading?undefined:item.href"
        :data-testid="item.key.startsWith('guardian:')?'guardian-day':undefined"
        :aria-label="item.title+'　'+item.link" :style="{textDecoration:reading?'none':'underline'}" class="inline-flex min-h-[44px] items-center mr-3"
        :class="item.blocking?'font-bold text-red-900':'text-blue-900'" @click.prevent="!reading&&$emit('check',item)"><BillingSign v-if="item.blocking" kind="fix"/>{{correction(item)}}</a>
     <span v-if="row.confirmed_days.includes(day.date)" class="text-emerald-900"><BillingSign kind="checked"/> 保護者<span class="sr-only">確認済み</span></span>
     <span v-else-if="!day.checks.length" class="text-slate-600">—</span>
    </td>
    <td data-label="登録内容">
     <p v-if="conflicts(day.record).length" class="text-red-900"><BillingSign kind="fix"/> {{labels[day.record.status]}}に{{conflicts(day.record).join('・')}}あり。出欠と送迎簿を照合</p>
     <button v-if="day.record&&!row.finalized&&!reading" type="button" :title="day.date+'の登録内容を修正'" class="min-h-[44px] text-xs text-slate-700 underline" @click="$emit('edit',day.record)">修正</button>
     <span v-else class="text-xs text-slate-600">{{row.finalized?'確定済み':'—'}}</span>
    </td>
   </tr>
   <tr v-if="reading===day.date&&(recordId?recordId===day.record?.id:!!day.missing)" class="day-editor">
    <td colspan="6"><slot /></td>
   </tr>
   </template>
  </tbody>
 </table>
</template>
<style scoped>
.days .day-editor>td {grid-column:1/-1;background:var(--bill-soft);padding:.75rem;border-inline-start:3px solid var(--bill-action)}
.days .day-editor>td::before {display:none}
.days tr:has(+.day-editor){box-shadow:inset 3px 0 var(--bill-action)}
.days .day-editor :deep(input),.days .day-editor :deep(select){max-width:100%}

.days time,.days td[data-label="来所"] span,.days td[data-label="退所"] span {white-space:nowrap;font-variant-numeric:tabular-nums}
@media (min-width:768px){.days td[data-label="来所"],.days td[data-label="退所"]{padding-inline:.15rem}}
.days th,.days td {padding:.35rem .5rem;overflow-wrap:anywhere}
.fix {background:#fff0ef;color:var(--bill-error);padding:.25rem .45rem;min-height:44px;font-weight:600}
@media (max-width:767px) {
 .days,.days tbody {display:block}
 .days thead {position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
 .days tr {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));padding:.35rem 0}
 .days th {grid-column:1/-1;background:#f1f5f9}
 .days td::before {content:attr(data-label);display:block;font-size:.75rem;color:#475569}
}
</style>
