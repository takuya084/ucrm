<script setup>
import {computed,watch,ref,nextTick} from 'vue'
import {useForm} from '@inertiajs/vue3'
import {billingText} from '@/billing/text'
const t=key=>billingText(props.board.guide,key)
const props=defineProps({board:Object,stage:String,disabled:Boolean})
const emit=defineEmits(['cap','saving','saved'])
const receipt=ref(null)
let opener
const dateFields=['certificate_checked','guardian_checked','municipality_checked']
const today=()=>new Date().toLocaleDateString('sv-SE',{timeZone:'Asia/Tokyo'})
const pending=computed(()=>rows.value.filter(r=>r.status==='unknown'&&r.group!==null).length)
function restore(){
 nextTick(()=>{
  const el=opener?.isConnected?opener:panel.value?.querySelector('summary')
  el?.focus({preventScroll:true})
  el?.scrollIntoView({block:'nearest',behavior:'instant'})
 })
}
const active=ref(null)
const opened=ref(false)
const panel=ref(null)
const groups=computed(()=>Array.from(new Set(rows.value.filter(r=>r.group).map(r=>r.group))).map(id=>rows.value.filter(r=>r.group===id)))
const candidates=computed(()=>active.value?rows.value.filter(r=>r.group===active.value):rows.value)
const dirty=computed(()=>form.isDirty)
defineExpose({dirty,discard,open})
function discard(){
 if(form.processing)return
 opened.value=false
 if(panel.value)panel.value.open=false
 active.value=null
 form.reset()
 form.clearErrors()
}
function close(){
 if(form.processing||dirty.value&&!window.confirm(t('focus_discard')))return
 discard()
 restore()
}
function open(id){
 if(props.disabled||form.processing||dirty.value&&!window.confirm(t('focus_discard')))return
 form.reset();form.month=props.board.month;form.clearErrors()
 opener=document.activeElement
 receipt.value=null
 active.value=id
 // A relationship suggests candidates. Only a recorded management decision is preselected.
 const registered=candidates.value.filter(r=>id&&r.status==='managed')
 if(registered.length && registered.length===candidates.value.length){
  form.children=registered.map(r=>r.child_id)
 }
 opened.value=true
 panel.value.open=true
 nextTick(()=>panel.value.querySelector('legend')?.focus())
}
const rows=computed(()=>props.board.households??[])
const form=useForm({month:props.board.month,children:[],tokens:{},status:'',main:null,external:false,certificate_checked:'',guardian_checked:'',municipality_checked:'',reason:''})
const selected=computed(()=>rows.value.filter(r=>form.children.includes(r.child_id)))
const previous=computed(()=>[...new Set(selected.value.map(r=>r.previous_main).filter(Boolean))])
watch(()=>form.status,()=>{form.main=null;form.external=false})
watch(()=>props.board.month,m=>{receipt.value=null;discard();form.defaults({month:m});form.month=m})
function save(){
 form.tokens=Object.fromEntries(selected.value.map(r=>[r.child_id,r.token]))
 const ids=[...form.children],status=form.status
 const revisions=new Map(selected.value.map(r=>[r.child_id,r.revision]))
 emit('saving',true)
 form.post(route('billing.household'),{
  preserveScroll:true,preserveState:true,
  onSuccess:async page=>{
   const fresh=page.props.board?.households??[]
   const updated=ids.map(id=>fresh.find(r=>r.child_id===id))
   if(page.props.billingIssue||!updated.every(r=>r?.status===status&&r.revision>revisions.get(r.child_id))){
    form.setError('status',page.props.billingIssue?.what||t('hh_retry'))
    return
   }
   receipt.value={status,names:updated.map(r=>r.name).join(' / ')}
   active.value=null
   opened.value=false
   panel.value.open=false
   form.reset()
   form.month=props.board.month
   form.clearErrors()
   await nextTick()
   emit('saved',ids)
  },
  onFinish:()=>emit('saving',false)
 })

}
</script>
<template>
<section id="households" tabindex="-1" v-if="rows.length&&(groups.length||stage==='cap')" class="text-sm space-y-1 scroll-mt-28">
 <div v-for="group in (board.reviewHousehold&&board.worklist?[]:groups)" :key="group[0].group" class="flex flex-wrap items-center gap-x-4 gap-y-1 border-l-4 border-amber-600 bg-amber-50 px-3 py-1.5">
  <span class="font-medium text-amber-950" role="alert">{{group.some(r=>r.status==='managed')?t('hh_managed'):t('focus_household')}}</span>
  <span>{{group.map(r=>r.name).join(' / ')}}</span>
  <button v-if="stage==='submission'" :disabled="disabled" type="button" class="ml-auto py-2 font-semibold text-blue-900 underline" @click="$emit('cap')">{{t('focus_cap')}}</button>
  <button v-else-if="board.reviewHousehold" :disabled="disabled || form.processing" type="button" class="ml-auto rounded bg-blue-800 py-2 px-3 text-white" @click="open(group[0].group)">{{t('focus_open')}}</button>
  <span v-else>{{t('hh_6')}}</span>
 </div>
 <p v-if="receipt" role="status" class="py-2" data-testid="household-receipt">
  <strong>{{t('hh_saved')}}</strong>　{{receipt.names}} · {{t(receipt.status==='managed'?'hh_registered':'hh_none')}}
  <span v-if="pending"> · {{billingText(board.guide,'hh_pending',{count:pending})}}</span>
 </p>
 <details v-if="board.reviewHousehold&&stage==='cap'" ref="panel">
  <summary class="cursor-pointer text-blue-800 py-1" @click.prevent="panel.open?close():open(null)">{{opened?t('focus_close'):t('focus_other')}}</summary>
  <form class="grid gap-3 max-w-2xl py-3" :inert="form.processing" @submit.prevent="save">
   <fieldset><legend tabindex="-1" class="font-semibold">{{t('hh_8')}}</legend>
    <p class="mt-1">{{t('hh_why')}}</p><p>{{t('hh_check')}}</p>
    <label v-for="r in candidates" :key="r.child_id" class="inline-flex items-center gap-2 py-2 mr-4"><input type="checkbox" v-model="form.children" :value="r.child_id">{{r.name}} · {{t(r.status==='excluded'?'hh_excluded':r.status==='managed'?'hh_registered':'hh_candidate')}}<span v-if="r.status==='managed'&&r.previous_main===r.child_id">{{t('hh_main_label')}}</span></label>
   </fieldset>
   <label>{{t('hh_9')}}<select v-model="form.status" required><option value="">{{t('hh_10')}}</option><option value="managed">{{t('hh_11')}}</option><option value="excluded">{{t('hh_12')}}</option></select></label>
   <template v-if="form.status==='managed'">
    <p>{{t('hh_main')}}</p>
    <label>{{t('hh_13')}}<select v-model="form.main" required><option :value="null">{{t('hh_14')}}</option><option v-for="r in selected" :key="r.child_id" :value="r.child_id">{{r.name}}{{previous.includes(r.child_id)?t('hh_previous'):''}}</option></select></label>
    <p>{{t('hh_external')}}</p>
    <label><input type="checkbox" v-model="form.external"> {{t('hh_15')}}</label>
   </template>
   <p>{{t('hh_dates')}}</p>
   <div v-for="(field,i) in dateFields" :key="field" class="flex flex-wrap items-center gap-2">
    <label>{{t('hh_'+(16+i))}}<input type="date" required :max="today()" v-model="form[field]"></label>
    <button type="button" class="min-h-[44px] px-2 underline" :aria-label="t('hh_'+(16+i))+' '+t('hh_today')" @click="form[field]=today()">{{t('hh_today')}}</button>
   </div>
   <label>{{t('hh_19')}}<select v-model="form.reason"><option value="">{{t('hh_20')}}</option><option value="correction">{{t('hh_21')}}</option><option value="designation">{{t('hh_22')}}</option><option value="change">{{t('hh_23')}}</option><option value="renewal">{{t('hh_24')}}</option></select></label>
   <p v-for="(e,key) in form.errors" :key="key" role="alert" class="text-red-800">{{e}}</p>
   <button class="justify-self-start bg-blue-800 px-4 py-2 text-white rounded" :disabled="form.processing||!selected.length">{{t('hh_25')}}</button>
  </form>
 </details>
</section>
</template>
