<script setup>
import Layout from '@/Layouts/Authenticated.vue'
import Errors from '@/Components/ValidationErrors.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import {Head,Link,useForm} from '@inertiajs/vue3'
const props=defineProps({current:Object,versions:Array,labels:Object,canEdit:Boolean,today:String})
const form=useForm({effective_from:props.today,rules:{...props.current.rules}})
</script>
<template>
 <Head title="算定ルール"/><Layout><template #header><h2 class="text-xl font-semibold">算定ルール</h2></template>
 <div class="mx-auto max-w-4xl space-y-5 px-4 py-6"><FlashMessage/><Errors/>
  <Link :href="route('billing.settings.service-codes')" class="text-sm text-primary-600">加算・減算設定へ</Link>
  <p class="text-sm text-gray-600">利用日のルールで計算します。制度変更は適用開始日を付けて追加し、過去のルールを残します。単位数・サービスコードは加算・減算設定で別に管理します。</p>
  <table class="w-full rounded border bg-white text-sm"><thead><tr><th class="p-3 text-left">適用開始日</th><th class="p-3 text-left">対象</th><th class="p-3 text-left">学校日／休業日の基準</th></tr></thead><tbody><tr v-for="v in versions" :key="v.id" class="border-t"><td class="p-3">{{v.effective_from}}</td><td class="p-3">{{v.facility_id?'この事業所':'標準ルール'}}</td><td class="p-3">{{v.rules.school_max_minutes}}分／{{v.rules.holiday_max_minutes}}分</td></tr></tbody></table>
  <form v-if="canEdit" class="space-y-4 rounded border bg-white p-5" @submit.prevent="form.post(route('billing.settings.rules.store'))">
   <h3 class="font-semibold">新しいルールを追加</h3><label class="block text-sm">適用開始日<input v-model="form.effective_from" type="date" :min="today" class="mt-1 block rounded border-gray-300" required/></label>
   <div class="grid gap-4 sm:grid-cols-2"><label v-for="(label,key) in labels" :key="key" class="text-sm">{{label}}<input v-model.number="form.rules[key]" type="number" min="1" max="1440" class="mt-1 block w-full rounded border-gray-300" required/></label></div>
   <button type="submit" :disabled="form.processing" class="rounded bg-primary-600 px-4 py-2 text-white">適用開始日を確認して追加</button>
  </form>
 </div></Layout>
</template>
