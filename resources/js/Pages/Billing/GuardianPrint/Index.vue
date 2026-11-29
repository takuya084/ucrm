<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import axios from 'axios'

const props = defineProps({yearMonth:String, children:Array, types:Object})
const month = ref(props.yearMonth)
const selected = ref(props.children.map(child=>child.id))
const documents = ref(['performance','invoice'])
const grouping = ref('child')
const result = ref(null)
const busy = ref(false)
const error = ref('')
const pdfUrl = ref('')
const filename = ref('')
const pageCount = ref(0)
const allSelected = computed(()=>props.children.length>0 && selected.value.length===props.children.length)
const canCheck = computed(()=>selected.value.length>0 && documents.value.length>0 && !busy.value)
const clearPdf = ()=>{if(pdfUrl.value)URL.revokeObjectURL(pdfUrl.value);pdfUrl.value='';pageCount.value=0}
watch([selected,documents,grouping],()=>{result.value=null;error.value='';clearPdf()},{deep:true,flush:'sync'})
onBeforeUnmount(clearPdf)
const payload = ()=>({year_month:props.yearMonth,child_ids:selected.value,types:documents.value,grouping:grouping.value})
const changeMonth = ()=>router.get(route('billing.guardian-print.index'),{month:month.value},{preserveState:false})
const selectAll = ()=>{selected.value=allSelected.value?[]:props.children.map(child=>child.id)}
const preset = (performance)=>{grouping.value=performance?'document':'child';documents.value=performance?['performance']:Object.keys(props.types)}
const message = async exception=>{
 let data=exception.response?.data
 if(data instanceof Blob){try{data=JSON.parse(await data.text())}catch{data=null}}
 return Object.values(data?.errors||{}).flat().join(' ') || (exception.response?.status===403?'この資料を出力する権限がありません。':'処理を完了できませんでした。内容を確認してもう一度お試しください。')
}
const check = async()=>{
 busy.value=true;error.value='';clearPdf();result.value=null
 try{result.value=(await axios.post(route('billing.guardian-print.preview'),payload())).data}
 catch(exception){error.value=await message(exception)}finally{busy.value=false}
}
const createPdf = async()=>{
 busy.value=true;error.value='';clearPdf()
 try{
  const response=await axios.post(route('billing.guardian-print.pdf'),{...payload(),token:result.value.token},{responseType:'blob'})
  if(!response.headers['content-type']?.includes('application/pdf'))throw new Error('Unexpected response')
  pdfUrl.value=URL.createObjectURL(response.data);filename.value=`保護者配布資料_${props.yearMonth}.pdf`;pageCount.value=Number(response.headers['x-print-pages']||0)
 }catch(exception){error.value=await message(exception);result.value=null}finally{busy.value=false}
}
const statusLabel={ready:'出力する',skipped:'対象外',blocked:'要確認'}
</script>

<template>
 <Head title="保護者資料の印刷" />
 <BreezeAuthenticatedLayout>
  <template #header><div class="flex flex-wrap items-center justify-between gap-3"><h2 class="text-xl font-semibold text-gray-800">保護者資料の印刷</h2><Link :href="route('billing.invoices.index',{month:yearMonth})" class="text-sm text-primary-700 underline">利用者請求へ</Link></div></template>
  <div class="py-8"><div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6">
   <div class="flex flex-wrap items-end gap-4 rounded-lg border bg-white p-4">
    <label class="text-sm">対象月<input v-model="month" type="month" :disabled="busy" class="mt-1 block rounded border-gray-300" @change="changeMonth" /></label>
    <button type="button" :disabled="busy" class="rounded border px-3 py-2 text-sm disabled:opacity-50" @click="preset(true)">実績記録票のみ</button>
    <button type="button" :disabled="busy" class="rounded border px-3 py-2 text-sm disabled:opacity-50" @click="preset(false)">月次配布セット</button>
   </div>
   <fieldset :disabled="busy" class="rounded-lg border bg-white p-4"><legend class="px-1 font-semibold">印刷する資料</legend>
    <div class="flex flex-wrap gap-x-5 gap-y-3"><label v-for="(label,key) in types" :key="key" class="flex items-center gap-2 text-sm"><input v-model="documents" type="checkbox" :value="key" />{{label}}</label></div>
    <p class="mt-3 text-xs text-gray-600">領収書は入金記録があるものだけ含めます。選んだ資料を一つのPDFにまとめます。</p>
   </fieldset>
   <fieldset :disabled="busy" class="rounded-lg border bg-white p-4"><legend class="px-1 font-semibold">並べ方</legend>
    <div class="grid gap-3 sm:grid-cols-2">
     <label class="flex items-start gap-2 rounded border p-3"><input v-model="grouping" class="mt-1" type="radio" value="child" name="grouping" /><span><strong class="text-sm">児童ごとにまとめる</strong><span class="mt-1 block text-xs text-gray-600">児童Aの資料一式 → 児童Bの資料一式</span></span></label>
     <label class="flex items-start gap-2 rounded border p-3"><input v-model="grouping" class="mt-1" type="radio" value="document" name="grouping" /><span><strong class="text-sm">資料の種類ごとにまとめる</strong><span class="mt-1 block text-xs text-gray-600">全員の実績記録票 → 全員の請求書</span></span></label>
    </div>
   </fieldset>
   <fieldset :disabled="busy" class="rounded-lg border bg-white p-4"><legend class="px-1 font-semibold">対象児童</legend>
    <div class="mb-3 flex items-center justify-between"><label class="flex items-center gap-2 text-sm"><input type="checkbox" :checked="allSelected" :disabled="!children.length" @change="selectAll" />全員を選択</label><span class="text-sm text-gray-600">{{selected.length}}人選択</span></div>
    <p v-if="!children.length" class="text-sm text-gray-600">この月の請求データがありません。月次請求で計算してください。</p>
    <div class="grid gap-3 sm:grid-cols-3"><label v-for="child in children" :key="child.id" class="flex min-w-0 items-start gap-2 text-sm"><input v-model="selected" class="mt-1 shrink-0" type="checkbox" :value="child.id" /><span class="break-all">{{child.name}}<span class="ml-1 text-xs text-gray-500">（ID {{child.id}}）</span></span></label></div>
   </fieldset>
   <div class="flex flex-wrap items-center gap-3"><button type="button" :disabled="!canCheck" class="rounded bg-primary-600 px-4 py-2 text-sm text-white disabled:opacity-50" @click="check">{{busy?'処理中…':'印刷内容を確認'}}</button><p v-if="error" role="alert" class="text-sm text-red-700">{{error}}</p></div>
   <section v-if="result" aria-label="印刷内容の確認" class="rounded-lg border bg-white p-4">
    <h3 class="font-semibold">印刷内容の確認</h3><p class="mt-2 text-sm">出力 {{result.ready}}件 ／ 対象外 {{result.skipped}}件 ／ 要確認 {{result.blocked}}件</p>
    <p v-if="result.blocked" role="alert" class="mt-2 text-sm text-red-700">要確認の資料があります。理由を解消するか、対象を変更してください。</p>
    <div class="mt-3 overflow-x-auto"><table class="w-full text-left text-sm"><thead><tr class="border-b"><th class="p-2">児童</th><th class="p-2">資料</th><th class="p-2">状態・理由</th></tr></thead><tbody><tr v-for="row in result.rows" :key="row.child_id+'-'+row.type" class="border-b"><td class="p-2">{{row.name}}<span class="block text-xs text-gray-500">ID {{row.child_id}}</span></td><td class="p-2">{{row.label}}</td><td class="p-2" :class="row.status==='blocked'?'text-red-700':'text-gray-700'">{{statusLabel[row.status]}}<span v-if="row.reason" class="mt-1 block text-xs">{{row.reason}}</span></td></tr></tbody></table></div>
    <button type="button" :disabled="busy||result.blocked>0||result.ready===0" class="mt-4 rounded bg-primary-600 px-4 py-2 text-sm text-white disabled:opacity-50" @click="createPdf">{{busy?'PDF作成中…':'印刷用PDFを作成'}}</button>
   </section>
   <section v-if="pdfUrl" aria-label="印刷用PDF" class="rounded-lg border border-green-300 bg-green-50 p-4"><p class="text-sm">{{pageCount}}ページのPDFを作成しました。開いて印刷してください。</p><div class="mt-3 flex flex-wrap gap-4"><a :href="pdfUrl" target="_blank" rel="noopener noreferrer" class="font-semibold text-primary-700 underline">PDFを開いて印刷</a><a :href="pdfUrl" :download="filename" class="text-sm text-primary-700 underline">PDFを保存</a></div></section>
  </div></div>
 </BreezeAuthenticatedLayout>
</template>
