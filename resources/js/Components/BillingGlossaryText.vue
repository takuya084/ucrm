<script setup>
// Underlines glossary terms in a sentence and opens the definition in place. Copy is owned by PHP BillingGuide.glossary.
import {computed,ref} from 'vue'
import {billingText} from '@/billing/text'
const props=defineProps({text:{type:String,default:''},guide:Object})
const open=ref(null)
const t=key=>billingText(props.guide,key)
const terms=computed(()=>Object.keys(props.guide?.glossary||{}).sort((a,b)=>b.length-a.length))
const parts=computed(()=>{
 if(!props.text||!terms.value.length)return [{text:props.text||''}]
 const escaped=terms.value.map(term=>term.replace(/[.*+?^${}()|[\]\\]/g,'\\$&'))
 return props.text.split(new RegExp('('+escaped.join('|')+')')).filter(part=>part!=='').map(part=>props.guide.glossary[part]?{term:part}:{text:part})
})
</script>
<template>
 <span>
  <template v-for="(part,index) in parts" :key="index">
   <template v-if="part.term"><button type="button" class="underline decoration-dotted underline-offset-2 hover:text-blue-800" :aria-expanded="open===index" data-testid="glossary-term" @click="open=open===index?null:index">{{part.term}}</button><span v-if="open===index" role="note" class="mx-1 my-1 block rounded border border-blue-200 bg-blue-50 p-2 text-xs text-slate-800">{{guide.glossary[part.term]}} <button type="button" class="ml-1 text-blue-800 underline" @click="open=null">{{t('glossary_close')}}</button></span></template>
   <template v-else>{{part.text}}</template>
  </template>
 </span>
</template>
