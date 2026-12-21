<script setup>
import {computed,watch} from 'vue'
import {useForm} from '@inertiajs/vue3'
import {billingText} from '@/billing/text'
const t=key=>billingText(props.board.guide,key)
const props=defineProps({board:Object})
const rows=computed(()=>props.board.households??[])
const pending=computed(()=>rows.value.filter(r=>['unknown','managed'].includes(r.status)))
const form=useForm({month:props.board.month,children:[],tokens:{},status:'',main:null,external:false,certificate_checked:'',guardian_checked:'',municipality_checked:'',reason:''})
const selected=computed(()=>rows.value.filter(r=>form.children.includes(r.child_id)))
const previous=computed(()=>[...new Set(selected.value.map(r=>r.previous_main).filter(Boolean))])
watch(()=>form.status,()=>{form.main=null;form.external=false})
watch(()=>props.board.month,m=>{form.reset();form.month=m;form.clearErrors()})
function save(){
 form.tokens=Object.fromEntries(selected.value.map(r=>[r.child_id,r.token]))
 form.post(route('billing.household'),{preserveScroll:true,onSuccess:()=>{form.reset();form.month=props.board.month;form.clearErrors()}})
}
</script>
<template>
<section id="households" v-if="rows.length" class="text-sm space-y-2">
 <div v-if="pending.length" role="alert" class="border-l-4 border-amber-600 bg-amber-50 px-3 py-2">
  <strong>{{t('hh_5')}}</strong>
  <p v-for="r in pending" :key="r.child_id">{{r.name}}　{{r.status==='unknown'?t('hh_unknown'):t('hh_managed')}}</p>
  <p v-if="!board.reviewHousehold">{{t('hh_6')}}</p>
 </div>
 <details v-if="board.reviewHousehold">
  <summary class="cursor-pointer text-blue-800 py-1">{{board.month}} {{t('hh_7')}}</summary>
  <form class="grid gap-3 max-w-2xl py-3" @submit.prevent="save">
   <fieldset><legend>{{t('hh_8')}}</legend>
    <label v-for="r in rows" :key="r.child_id" class="inline-flex items-center gap-2 py-2 mr-4"><input type="checkbox" v-model="form.children" :value="r.child_id">{{r.name}} {{r.status==='excluded'?t('hh_excluded'):''}}</label>
   </fieldset>
   <label>{{t('hh_9')}}<select v-model="form.status" required><option value="">{{t('hh_10')}}</option><option value="managed">{{t('hh_11')}}</option><option value="excluded">{{t('hh_12')}}</option></select></label>
   <template v-if="form.status==='managed'">
    <label>{{t('hh_13')}}<select v-model="form.main" required><option :value="null">{{t('hh_14')}}</option><option v-for="r in selected" :key="r.child_id" :value="r.child_id">{{r.name}}{{previous.includes(r.child_id)?t('hh_previous'):''}}</option></select></label>
    <label><input type="checkbox" v-model="form.external"> {{t('hh_15')}}</label>
   </template>
   <label>{{t('hh_16')}}<input type="date" required v-model="form.certificate_checked"></label>
   <label>{{t('hh_17')}}<input type="date" required v-model="form.guardian_checked"></label>
   <label>{{t('hh_18')}}<input type="date" required v-model="form.municipality_checked"></label>
   <label>{{t('hh_19')}}<select v-model="form.reason"><option value="">{{t('hh_20')}}</option><option value="correction">{{t('hh_21')}}</option><option value="designation">{{t('hh_22')}}</option><option value="change">{{t('hh_23')}}</option><option value="renewal">{{t('hh_24')}}</option></select></label>
   <p v-for="(e,key) in form.errors" :key="key" role="alert" class="text-red-800">{{e}}</p>
   <button class="justify-self-start bg-blue-800 px-4 py-2 text-white rounded" :disabled="form.processing||!selected.length">{{t('hh_25')}}</button>
  </form>
 </details>
</section>
</template>
