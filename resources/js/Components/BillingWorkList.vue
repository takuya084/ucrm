<script setup>
import {Link} from '@inertiajs/vue3'
import {computed} from 'vue'
import {billingText} from '@/billing/text'
const props=defineProps({row:Object,guide:Object})
const emit=defineEmits(['open'])
const t=key=>billingText(props.guide,key)
const guardian=work=>work.key.startsWith('guardian:')
const items=computed(()=>props.row.work.filter((w,i)=>!(i===0 && props.row.state==='actual_error') && !(w.key==='opening' && props.row.state==='actual')))
const urgent=computed(()=>items.value.filter(w=>!guardian(w) || w.blocking))
const pending=computed(()=>items.value.filter(w=>guardian(w) && !w.blocking))
const anchor=work=>'work-'+props.row.child_id+'-'+work.key
</script>
<template>
 <div class="space-y-2 text-sm">
  <div v-for="item in urgent" :key="item.key" :id="anchor(item)" :data-work="anchor(item)" tabindex="-1"
       class="rounded-md border bg-white p-3 focus:ring-2" :class="item.blocking||item.kind==='fix'?'border-red-400':'border-slate-300'">
   <span class="mr-2 font-semibold" :class="item.blocking||item.kind==='fix'?'text-red-900':'text-slate-700'">{{t('work_'+item.kind)}}</span>
   <span>{{item.title}}</span>
   <p v-if="item.detail" class="mt-1 break-words">{{item.detail}}</p>
   <Link v-if="item.href" :data-testid="guardian(item)?'guardian-day':undefined" :href="item.href" class="mt-2 block text-blue-800 underline">{{item.link}}</Link>
   <button v-else-if="item.link && !((item.record||item.missing) && row.finalized)" type="button" class="mt-2 block text-left text-blue-800 underline" @click="emit('open',item)">{{item.link}}</button>
   <p v-else-if="item.record||item.missing">{{t('work_hold')}}</p>
  </div>
  <details v-if="pending.length" class="rounded border bg-white p-3">
   <summary class="cursor-pointer font-medium">{{billingText(guide,'guardian_unconfirmed_link',{count:pending.length})}}</summary>
   <ul class="divide-y">
    <li v-for="item in pending" :key="item.key" :id="anchor(item)" :data-work="anchor(item)" tabindex="-1">
     <Link data-testid="guardian-day" :href="item.href" class="block py-3 text-blue-800 underline">{{item.title}}</Link>
    </li>
   </ul>
  </details>
 </div>
</template>
