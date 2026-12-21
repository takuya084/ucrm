<script setup>
import {computed,watch} from 'vue'
import {useForm} from '@inertiajs/vue3'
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
 form.post(route('billing.household'),{preserveScroll:true,onSuccess:()=>{form.reset();form.month=props.board.month}})
}
</script>
<template>
<section id="households" v-if="rows.length" class="text-sm space-y-2">
 <div v-if="pending.length" role="alert" class="border-l-4 border-amber-600 bg-amber-50 px-3 py-2">
  <strong>複数児童の上限管理 · 確定保留</strong>
  <p v-for="r in pending" :key="r.child_id">{{r.name}}　{{r.status==='unknown'?'対象か確認が必要です':'管理対象です。世帯の調整と提出方法を確認するまで個別請求はできません。'}}</p>
  <p v-if="!board.reviewHousehold">管理者に受給者証・届出の確認を依頼してください。</p>
 </div>
 <details v-if="board.reviewHousehold">
  <summary class="cursor-pointer text-blue-800 py-1">{{board.month}} の世帯を確認・訂正</summary>
  <form class="grid gap-3 max-w-2xl py-3" @submit.prevent="save">
   <fieldset><legend>照合する児童</legend>
    <label v-for="r in rows" :key="r.child_id" class="inline-flex items-center gap-2 py-2 mr-4"><input type="checkbox" v-model="form.children" :value="r.child_id">{{r.name}} {{r.status==='excluded'?'（対象外確認済み）':''}}</label>
   </fieldset>
   <label>原本で確認した結果 <select v-model="form.status" required><option value="">選択してください</option><option value="managed">世帯で上限管理</option><option value="excluded">対象外（1人ずつ）</option></select></label>
   <template v-if="form.status==='managed'">
    <label>主となる児童 <select v-model="form.main" required><option :value="null">選択してください</option><option v-for="r in selected" :key="r.child_id" :value="r.child_id">{{r.name}}{{previous.includes(r.child_id)?'（前回）':''}}</option></select></label>
    <label><input type="checkbox" v-model="form.external"> 他事業所だけを利用する児童もいる（個人情報は登録しません）</label>
   </template>
   <label>受給者証の確認日 <input type="date" required v-model="form.certificate_checked"></label>
   <label>保護者への確認日 <input type="date" required v-model="form.guardian_checked"></label>
   <label>市町村への届出・対象判定の確認日 <input type="date" required v-model="form.municipality_checked"></label>
   <label>変更理由 <select v-model="form.reason"><option value="">初回・継続</option><option value="correction">誤記訂正</option><option value="designation">支給決定の変更</option><option value="change">世帯構成・主児童の変更</option><option value="renewal">更新確認</option></select></label>
   <p v-for="(e,key) in form.errors" :key="key" role="alert" class="text-red-800">{{e}}</p>
   <button class="justify-self-start bg-blue-800 px-4 py-2 text-white rounded" :disabled="form.processing||!selected.length">確認結果を記録</button>
  </form>
 </details>
</section>
</template>
