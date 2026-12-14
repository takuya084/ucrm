<script setup>
import {billingText} from '@/billing/text'
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link } from '@inertiajs/vue3'
import BreezeValidationErrors from '@/Components/ValidationErrors.vue'
import { reactive } from 'vue'
import { router } from '@inertiajs/vue3'

const props = defineProps({
  billingReturnMonth:String,billingGuide:Object,
  child:              Object,
  certificate:        Object,
  externalFacilities: { type: Array, default: () => [] },
  linkedExternalIds:  { type: Array, default: () => [] },
})

const t=key=>billingText(props.billingGuide,key)

const form = reactive({
  certificate_number:          props.certificate.certificate_number ?? '',
  municipality:                props.certificate.municipality ?? '',
  valid_from:                  props.certificate.valid_from ?? '',
  valid_to:                    props.certificate.valid_to ?? '',
  monthly_limit:               props.certificate.monthly_limit ?? 23,
  disability_support_category: props.certificate.disability_support_category ?? '',
  issue_date:                  props.certificate.issue_date ?? '',
  status:                      props.certificate.status ?? 'active',
  copayment_rate:              props.certificate.copayment_rate ?? 10,
  copayment_cap_monthly:       props.certificate.copayment_cap_monthly ?? '',
  is_cap_management_target:    props.certificate.is_cap_management_target ?? false,
  cap_managing_facility_id:     props.certificate.cap_managing_facility_id ?? '',
  cap_managing_external_facility_id: props.certificate.cap_managing_external_facility_id ?? '',
  service_type:                props.certificate.service_type ?? '',
  municipality_code:           props.certificate.municipality_code ?? '',
  external_facility_ids:       [...props.linkedExternalIds],
})

const update = () => {
  router.patch(
    route('children.certificates.update', { child: props.child.id, certificate: props.certificate.id,...(props.billingReturnMonth?{billing_month:props.billingReturnMonth}:{}) }),
    form
  )
}

const destroy = () => {
  if (confirm('この受給者証を削除しますか？')) {
    router.delete(
      route('children.certificates.destroy', { child: props.child.id, certificate: props.certificate.id })
    )
  }
}

const inputClass = 'w-full border border-gray-300 rounded-md px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-300'
const labelClass = 'block text-sm font-medium text-gray-700 mb-1'

const STATUS_LABELS = { active: '有効', expired: '期限切れ', pending: '申請中' }
const statusColor = {
  active:  'bg-green-100 text-green-800',
  expired: 'bg-gray-100 text-gray-600',
  pending: 'bg-amber-100 text-amber-800',
}
</script>

<template>
  <Head :title="child.name + ' - 受給者証編集'" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <div class="flex items-center gap-4">
        <Link v-if="billingReturnMonth" :href="route('billing.workflow.index',{month:billingReturnMonth})" class="text-sm text-primary-700 underline">{{t('billing_return')}}</Link>
        <Link v-else :href="route('children.show', child.id)" class="text-gray-400 hover:text-gray-600 text-sm">
          ← {{ child.name }} へ戻る
        </Link>
        <h2 class="font-semibold text-xl text-gray-800">受給者証 編集</h2>
        <span :class="['px-2 py-1 rounded-full text-xs font-medium', statusColor[certificate.status]]">
          {{ STATUS_LABELS[certificate.status] }}
        </span>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-2xl mx-auto sm:px-6 lg:px-8">
        <div class="bg-white border border-gray-200 sm:rounded-lg p-6">
          <BreezeValidationErrors class="mb-4" />

          <form @submit.prevent="update" class="space-y-5">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <label :class="labelClass">受給者証番号</label>
                <input id="certificate-certificate_number" v-model="form.certificate_number" type="text" :class="inputClass" />
              </div>
              <div>
                <label :class="labelClass">市区町村（交付元）</label>
                <input v-model="form.municipality" type="text" :class="inputClass" />
              </div>
              <div>
                <label for="certificate-valid_from" :class="labelClass">有効期間（開始）</label>
                <input id="certificate-valid_from" v-model="form.valid_from" type="date" :class="inputClass" />
              </div>
              <div>
                <label for="certificate-valid_to" :class="labelClass">有効期間（終了）</label>
                <input id="certificate-valid_to" v-model="form.valid_to" type="date" :class="inputClass" />
              </div>
              <div>
                <label :class="labelClass">月あたり支給量（回） <span class="text-red-500">*</span></label>
                <input id="certificate-monthly_limit" v-model="form.monthly_limit" type="number" min="1" max="31" :class="inputClass" />
              </div>
              <div>
                <label :class="labelClass">通所支援種別</label>
                <input v-model="form.disability_support_category" type="text" :class="inputClass" />
              </div>
              <div>
                <label :class="labelClass">交付日</label>
                <input v-model="form.issue_date" type="date" :class="inputClass" />
              </div>
              <div>
                <label :class="labelClass">ステータス <span class="text-red-500">*</span></label>
                <select v-model="form.status" :class="inputClass">
                  <option value="active">有効</option>
                  <option value="pending">申請中</option>
                  <option value="expired">期限切れ</option>
                </select>
              </div>
            </div>

            <!-- 請求設定 -->
            <h3 class="text-base font-semibold text-gray-800 border-b pb-2 mt-2">請求設定</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
              <div>
                <label :class="labelClass">サービス種別</label>
                <select v-model="form.service_type" :class="inputClass">
                  <option value="">未設定</option>
                  <option value="houday">放課後等デイサービス</option>
                  <option value="jidou">児童発達支援</option>
                </select>
              </div>
              <div>
                <label :class="labelClass">市区町村コード（6桁）</label>
                <input id="certificate-municipality_code" v-model="form.municipality_code" type="text" maxlength="6" :class="inputClass" placeholder="例：131130" />
              </div>
              <div>
                <label :class="labelClass">自己負担割合（%）</label>
                <input v-model.number="form.copayment_rate" type="number" min="0" max="100" :class="inputClass" />
              </div>
              <div>
                <label :class="labelClass">上限月額（円）</label>
                <input v-model.number="form.copayment_cap_monthly" type="number" min="0" :class="inputClass" placeholder="例：4600" />
                <p class="text-xs text-gray-400 mt-1">非課税世帯=0、低所得=4,600、一般=37,200</p>
              </div>
              <div class="md:col-span-2">
                <label class="inline-flex items-center gap-2 text-sm text-gray-700">
                  <input v-model="form.is_cap_management_target" type="checkbox" class="rounded-md border-gray-300 text-primary-500 focus:ring-primary-300" />
                  上限管理対象（複数事業所利用の場合にチェック）
                </label>
              </div>
            </div>

            <!-- 併給先（他社事業所） -->
            <label v-if="form.is_cap_management_target" class="block text-sm font-medium text-gray-700">上限管理をする事業所
              <select v-model="form.cap_managing_facility_id" aria-label="上限管理をする事業所" @change="form.cap_managing_external_facility_id=''" :class="inputClass" class="mt-1">
                <option value="">未設定</option>
                <option :value="$page.props.auth.facility.id">自事業所</option>
              </select>
            </label>
            <label v-if="form.is_cap_management_target && !form.cap_managing_facility_id" class="block text-sm font-medium">他事業所が管理する場合
              <select v-model="form.cap_managing_external_facility_id" aria-label="他の上限管理事業所" :class="inputClass"><option value="">未設定</option><option v-for="ef in externalFacilities" :key="ef.id" :value="ef.id">{{ ef.name }}</option></select>
              <p class="mt-1 text-xs text-gray-500">この受給者証が有効な月に引き継がれます。</p>
            </label>
            <div v-if="form.is_cap_management_target">
              <h3 class="text-base font-semibold text-gray-800 border-b pb-2 mt-2">併給先（他社事業所）</h3>
              <p class="text-xs text-gray-500 mt-2 mb-3">
                上限管理対象時、他社事業所の利用がある場合に選択してください。上限管理票の按分対象になります。
              </p>
              <div v-if="externalFacilities.length === 0" class="text-sm text-gray-400 py-2">
                他社事業所が未登録です。
                <Link :href="route('external-facilities.create')" class="text-primary-500 hover:underline">登録する</Link>
              </div>
              <div v-else class="space-y-2">
                <label
                  v-for="ef in externalFacilities"
                  :key="ef.id"
                  class="flex items-center gap-3 p-2 border border-gray-200 rounded-md hover:bg-gray-50 cursor-pointer"
                >
                  <input
                    type="checkbox"
                    :value="ef.id"
                    v-model="form.external_facility_ids"
                    class="rounded-md border-gray-300 text-primary-500 focus:ring-primary-300"
                  />
                  <span class="text-sm">
                    <span class="font-medium text-gray-800">{{ ef.name }}</span>
                    <span class="ml-2 text-xs text-gray-400 font-mono">{{ ef.facility_number }}</span>
                  </span>
                </label>
              </div>
            </div>

            <div class="flex justify-between pt-4 border-t">
              <button
                type="button"
                @click="destroy"
                class="px-4 py-2 text-sm border border-red-300 text-red-500 rounded-md hover:bg-red-50"
              >削除</button>
              <div class="flex gap-3">
                <Link :href="route('children.show', child.id)" class="px-4 py-2 text-sm text-gray-600 border border-gray-300 rounded-md hover:bg-gray-50">
                  キャンセル
                </Link>
                <button type="submit" class="px-6 py-2 text-sm text-white bg-primary-500 rounded-md hover:bg-primary-600">
                  更新する
                </button>
              </div>
            </div>
          </form>
        </div>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
