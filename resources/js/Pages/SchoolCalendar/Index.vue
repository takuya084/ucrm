<script setup>
import { computed, ref, watch, onMounted, onUnmounted } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import axios from 'axios'
import Layout from '@/Layouts/Authenticated.vue'
import DisclosurePanel from '@/Components/DisclosurePanel.vue'
import MenuDestination from '@/Components/MenuDestination.vue'
import { pasteSchoolDays } from '@/lib/schoolCalendar.mjs'

const props=defineProps({month:String,days:Array,rows:Array,revision:Number,locked:Boolean,hasEditableChildren:Boolean})
const values=ref({}), baseline=ref({}), revision=ref(props.revision), targetMonth=ref(props.month)
const selected=ref([]), school=ref(''), busy=ref(false), message=ref(''), error=ref('')
const start=ref(props.days[0].date), end=ref(props.days.at(-1).date), weekdays=ref([1,2,3,4,5]), bulkValue=ref('school')
let discarding=false, removeNavigation
// Preserve untouched dates separately so saving one edit never confirms other days for billing.
const dayLabel=value=>value==='school'?'学校日':value==='holiday'?'休業日':'未登録'
const reset=()=>{
  values.value=Object.fromEntries(props.rows.map(row=>[row.id,Object.fromEntries(props.days.map(day=>[day.date,row.values[day.date]===null?'':row.values[day.date]?'school':'holiday']))]))
  baseline.value=JSON.parse(JSON.stringify(values.value));revision.value=props.revision;targetMonth.value=props.month
  selected.value=[];start.value=props.days[0].date;end.value=props.days.at(-1).date
}
watch(()=>[props.rows,props.month],reset,{immediate:true})
const changes=computed(()=>props.rows.flatMap(row=>props.days.filter(day=>values.value[row.id][day.date]!==baseline.value[row.id][day.date]).map(day=>({child_id:row.id,date:day.date,value:values.value[row.id][day.date]==='school'}))))
const dirty=computed(()=>changes.value.length>0)
const schools=computed(()=>[...new Set(props.rows.map(row=>row.school||'学校未登録'))])
const visible=computed(()=>props.rows.filter(row=>!school.value||(row.school||'学校未登録')===school.value))
const pending = computed(() => visible.value.flatMap(row => (row.visits || [])
  .filter(date => row.services[date].type === 'houday' && !values.value[row.id][date])
  .map(date => ({ row, date }))))
function setVisit(row, date, value) {
  values.value[row.id][date] = value
  message.value = error.value = ''
}
const unknown=row=>props.days.some(day=>!row.services[day.date].type)
const unknownChildren=computed(()=>props.rows.filter(unknown).length)
watch(school,()=>{selected.value=[]})
const toggleAll=event=>{selected.value=event.target.checked?visible.value.map(row=>row.id):[]}
const applyBulk=()=>{
  error.value='';message.value=''
  if (!selected.value.length) {error.value='設定する児童を選択してください。';return}
  if (start.value>end.value || start.value.slice(0,7)!==props.month || end.value.slice(0,7)!==props.month) {error.value='対象月内の期間を選択してください。';return}
  let count=0, eligible=0
  props.rows.filter(row=>selected.value.includes(row.id)).forEach(row=>props.days.filter(day=>day.date>=start.value&&day.date<=end.value&&weekdays.value.includes(day.weekday)&&row.services[day.date].type==='houday').forEach(day=>{
    eligible++
    if (values.value[row.id][day.date] !== bulkValue.value) {
      values.value[row.id][day.date] = bulkValue.value
      count++
    }
  }))
  message.value=count?`${count}枠を変更しました。`:eligible?'変更はありません。':'対象の曜日・放デイの登録がある日がありません。'
}
const copyCell = (event, id, date) => {
  event.preventDefault()
  const value = values.value[id][date]
  event.clipboardData.setData('text/plain', value ? dayLabel(value) : '')
  message.value = value ? '' : '未登録の日はコピーできません。'
}
const paste=(event,rowIndex,columnIndex)=>{
  event.preventDefault();if(props.locked||busy.value)return
  message.value = error.value = ''
  try {
    const before = JSON.stringify(values.value)
    const next = pasteSchoolDays(visible.value, JSON.parse(before), props.days, rowIndex, columnIndex, event.clipboardData.getData('text/plain'))
    message.value = JSON.stringify(next) === before ? '変更はありません。' : '貼り付けました。'
    values.value = next
  }
  catch(e){error.value=e.message}
}
const save=async()=>{
  if(busy.value||!dirty.value||props.locked)return
  busy.value=true;error.value='';message.value=''
  try {
    const response=await axios.put(route('school-calendar.update'),{month:props.month,revision:revision.value,cells:changes.value})
    revision.value=response.data.revision;baseline.value=JSON.parse(JSON.stringify(values.value));message.value=response.data.message
  } catch(e) {
    error.value=e.response?.status===409?'他の職員が更新しました。入力内容は残しています。内容を控えてから最新の状態を確認してください。':e.response?.status===423?'請求確定済みのため変更できません。':Object.values(e.response?.data?.errors||{}).flat()[0]||'保存できませんでした。入力内容を残しています。最新の状態を確認してください。'
  } finally {busy.value=false}
}
const navigate=(refresh=false)=>{
  if(!refresh&&!targetMonth.value){targetMonth.value=props.month;return}
  if(busy.value)return
  if(dirty.value&&!confirm('未保存の変更があります。変更を破棄して最新の状態を表示しますか？')){targetMonth.value=props.month;return}
  discarding=true
  const options={onFinish:()=>{discarding=false},onSuccess:()=>{reset();error.value='';message.value=''}}
  if(refresh)router.reload(options)
  else router.get(route('school-calendar.index'),{month:targetMonth.value},options)
}
const beforeUnload=event=>{if(dirty.value||busy.value){event.preventDefault();event.returnValue=''}}
onMounted(()=>{window.addEventListener('beforeunload',beforeUnload);removeNavigation=router.on('before',event=>{if(busy.value){event.preventDefault();return}if(!discarding&&dirty.value&&!confirm('未保存の変更を破棄して移動しますか？'))event.preventDefault()})})
onUnmounted(()=>{window.removeEventListener('beforeunload',beforeUnload);removeNavigation?.()})
</script>

<template>
  <Head title="学校日・休業日設定" />
  <Layout>
    <template #header><h2 class="text-xl font-semibold text-gray-800">学校日・休業日設定</h2></template>
    <div class="mx-auto max-w-7xl space-y-5 px-4 py-6 sm:px-6">
      <div class="flex flex-wrap items-end gap-3 text-sm text-gray-700">
        <label class="font-medium">対象月<input type="month" v-model="targetMonth" :disabled="busy" @change="navigate()" class="mt-1 block rounded-md border-gray-300" /></label>
        <label class="min-w-[8.5rem] flex-1 font-medium sm:flex-none">学校で絞り込み<select aria-label="学校で絞り込み" v-model="school" :disabled="busy" class="mt-1 block w-full rounded-md border-gray-300 sm:w-56"><option value="">すべて</option><option v-for="name in schools" :key="name">{{ name }}</option></select></label>
        <button type="button" class="ml-auto py-2 text-primary-700 underline disabled:opacity-50" :disabled="busy" @click="navigate(true)">最新の状態に更新</button>
      </div>
      <p v-if="unknownChildren" class="text-sm text-amber-800">受給者証の確認 {{ unknownChildren }}人</p>
      <p v-if="locked" role="alert" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">請求確定済みの月は一括変更できません。
        <Link v-if="hasEditableChildren" :href="route('billing.workflow.index',{month, resume_stage:'actual'})" class="font-semibold underline">未確定分は請求ボードの「詳細」から修正</Link>
      </p>
      <details v-if="!locked && pending.length" class="rounded-lg border border-primary-200 bg-primary-50 px-4 text-sm">
        <summary class="cursor-pointer py-3 font-semibold text-primary-800">請求対象日の未登録 {{ pending.length }}件</summary>
        <div v-for="{row,date} in pending" :key="row.id+date" class="flex flex-wrap items-center gap-2 border-t border-primary-200 py-2">
          <span class="mr-auto">{{ row.name }}　{{ date.slice(5).replace('-', '/') }}</span>
          <button v-for="value in ['school','holiday']" :key="value" type="button" :disabled="busy"
            class="rounded-md border border-primary-300 bg-white px-3 py-2 text-primary-800"
            @click="setVisit(row,date,value)">{{ dayLabel(value) }}</button>
        </div>
      </details>
      <p v-if="error" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800">{{ error }}</p>
      <p v-if="message" role="status" class="text-sm text-primary-800">{{ message }}</p>
      <DisclosurePanel id="school-calendar-bulk" title="一括設定・コピペの使い方">
        <p class="mb-3 text-sm">児童を選び、期間と曜日を指定します。学校で絞り込むと選択が解除されます。</p>
        <fieldset :disabled="locked || busy" class="space-y-4 text-sm">
          <div class="flex flex-wrap gap-3"><label>開始日<input type="date" v-model="start" :min="days[0].date" :max="days.at(-1).date" class="ml-2 rounded-md border-gray-300" /></label><label>終了日<input type="date" v-model="end" :min="days[0].date" :max="days.at(-1).date" class="ml-2 rounded-md border-gray-300" /></label></div>
          <div class="flex flex-wrap gap-3"><button type="button" @click="weekdays=[1,2,3,4,5]" class="text-primary-700 underline">平日を選択</button><button type="button" @click="weekdays=[0,6]" class="text-primary-700 underline">土日を選択</button><button type="button" @click="weekdays=[0,1,2,3,4,5,6]" class="text-primary-700 underline">すべての曜日</button><span class="text-gray-600">児童 {{ selected.length }}人を選択中</span></div>
          <div class="flex flex-wrap gap-4"><label v-for="(label,index) in ['日','月','火','水','木','金','土']" :key="label"><input type="checkbox" :value="index" v-model="weekdays" /> {{ label }}</label></div>
          <div class="flex flex-wrap items-center gap-3"><label>設定値<select aria-label="設定値" v-model="bulkValue" class="ml-2 rounded-md border-gray-300"><option value="school">学校日</option><option value="holiday">休業日</option></select></label><button type="button" @click="applyBulk" class="rounded-md border border-primary-300 px-4 py-2 font-semibold text-primary-700">選択した児童に適用</button></div>
          <p class="text-gray-600">チェックのない日をまとめて登録するには「休業日」を選びます。Excelから「学校日」「休業日」も貼り付けできます。</p>
        </fieldset>
        <p class="mt-3 text-sm text-gray-600">サービス種別は日ごとに受給者証から判別します。児童発達支援は対象外です。「未確認」の日は受給者証の種別・有効期間をご確認ください。</p>
      </DisclosurePanel>
      <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
        <p class="font-semibold text-primary-800">✓ 学校日　□ 休業日</p>
        <span v-if="visible.some(row=>days.some(d=>row.services[d.date].type==='houday'&&!values[row.id][d.date]))" class="text-xs text-gray-600">点線は未登録</span>
        <MenuDestination prefix="受給者証の設定先：メニュー" label="児童情報" :href="route('children.index')" />
      </div>
      <div class="overflow-x-auto scroll-pl-[152px] sm:scroll-pl-[244px] rounded-xl border bg-white" tabindex="0" aria-label="児童別の月次学校日設定表">
        <table class="min-w-max text-sm"><thead class="bg-gray-50"><tr><th class="sticky left-0 z-20 w-10 min-w-[40px] max-w-[40px] bg-gray-50 px-2 py-3"><input type="checkbox" aria-label="表示中の児童を全選択" :checked="visible.length > 0 && visible.every(row=>selected.includes(row.id))" :indeterminate="selected.length > 0 && !visible.every(row=>selected.includes(row.id))" :disabled="locked||busy" @change="toggleAll" /></th><th class="sticky left-10 z-20 bg-gray-50 px-2 text-left sm:px-3"><div class="w-[96px] whitespace-normal break-words sm:w-[180px]">児童・学校・サービス種別</div></th><th v-for="day in days" :key="day.date" class="min-w-[44px] px-1 py-3 text-center" :class="day.weekday===0?'text-red-600':day.weekday===6?'text-blue-600':''"><span class="block">{{ day.day }}</span><span class="block text-xs">{{ ['日','月','火','水','木','金','土'][day.weekday] }}</span></th></tr></thead>
          <tbody><tr v-for="(row,rowIndex) in visible" :key="row.id" class="border-t">
            <td class="sticky left-0 z-10 w-10 min-w-[40px] max-w-[40px] bg-white px-2"><input type="checkbox" :value="row.id" v-model="selected" :aria-label="row.name+'を選択'" :disabled="locked||busy" /></td>
            <th class="sticky left-10 z-10 bg-white px-2 py-3 text-left sm:px-3"><div class="w-[96px] whitespace-normal break-words sm:w-[180px]"><p class="font-semibold">{{ row.name }}</p><p class="text-xs font-normal text-gray-600">{{ row.school || '学校未登録' }}</p><p class="mt-1 text-xs font-normal">{{ [...new Set(days.map(day=>row.services[day.date].label))].join('／') }}</p><p v-if="unknown(row)" class="text-xs font-normal text-red-700">受給者証を確認</p></div></th>
            <td v-for="(day,columnIndex) in days" :key="day.date" class="px-1 py-2 text-center" :class="values[row.id][day.date]!==baseline[row.id][day.date]?'bg-primary-50':''">
              <span v-if="row.services[day.date].type==='jidou'" class="block text-xs text-gray-400" aria-label="児童発達支援は対象外" title="児童発達支援は対象外">対象外</span>
              <span v-else-if="!row.services[day.date].type" class="block text-xs text-red-700" :title="row.services[day.date].reason">未確認</span>
              <label v-else class="flex min-h-[44px] min-w-[36px] cursor-pointer items-center justify-center" :title="dayLabel(values[row.id][day.date])">
                <input type="checkbox" :aria-description="dayLabel(values[row.id][day.date])" :class="!values[row.id][day.date] ? 'border-dashed border-2' : ''" :checked="values[row.id][day.date]==='school'" :aria-label="row.name+' '+day.date" :disabled="locked||busy" @change="setVisit(row,day.date,$event.target.checked?'school':'holiday')" @paste="paste($event,rowIndex,columnIndex)" @copy="copyCell($event,row.id,day.date)" class="h-5 w-5 rounded border-gray-400 text-primary-600 focus:ring-primary-500" />
              </label>
            </td>
          </tr></tbody>
        </table>
        <p v-if="!visible.length" class="p-5 text-sm text-gray-600">対象の児童はいません。</p>
      </div>
      <div class="sticky bottom-0 z-30 flex flex-wrap items-center justify-between gap-2 rounded-xl border bg-white p-3 shadow-sm"><p class="flex-1 text-sm text-gray-600">{{ dirty ? `未保存 ${changes.length}枠` : '変更した日だけ保存します' }}</p><button type="button" @click="save" :disabled="!dirty||locked||busy" class="rounded-lg bg-primary-600 px-3 py-3 text-sm font-semibold text-white disabled:opacity-50">{{ busy?'保存中…':'変更をまとめて保存' }}</button></div>
    </div>
  </Layout>
</template>
