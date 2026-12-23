<script setup>
import {billingText} from '@/billing/text'
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link } from '@inertiajs/vue3'
import BreezeValidationErrors from '@/Components/ValidationErrors.vue'
import { reactive, ref, computed } from 'vue'
import { router } from '@inertiajs/vue3'

const inspection = new URLSearchParams(window.location.search).get('inspection')==='1'
const props = defineProps({
  billingReturnMonth:String,billingGuide:Object,
  child:              Object,
  certificate:        Object,
  externalFacilities: { type: Array, default: () => [] },
  decisionCodes:      { type: Array, default: () => [] },
  contracts:          { type: Array, default: () => [] },
  linkedExternalIds:  { type: Array, default: () => [] },
})

// Only a direct billing inspection starts with the decision field.
const focusDecision=inspection&&!!props.billingReturnMonth&&window.location.hash==='#certificate-decision_service_code'
const full=ref(!focusDecision)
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
  decision_service_code:       props.certificate.decision_service_code ?? '',
  municipality_code:           props.certificate.municipality_code ?? '',
  external_facility_ids:       [...props.linkedExternalIds],
})

const update = () => {
  router.patch(
    route('children.certificates.update', { child: props.child.id, certificate: props.certificate.id,...(props.billingReturnMonth?{billing_month:props.billingReturnMonth,inspection:inspection?1:undefined}:{}) }),
    form,
    { onError:()=>{full.value=true} }
  )
}

const blankContract = () => ({ id: null, contracted_amount: props.certificate.monthly_limit ?? '', contract_start_date: '', contract_end_date: '', record_number: '', first_service_date: '' })
const contractForm = reactive(blankContract())
const editingContract = ref(false)
const openContract = (c = null) => { Object.assign(contractForm, c ? { ...c, contract_end_date: c.contract_end_date ?? '', first_service_date: c.first_service_date ?? '' } : blankContract()); editingContract.value = true }
const saveContract = () => {
  const params = { child: props.child.id, certificate: props.certificate.id }
  const done = { preserveScroll: true, onSuccess: () => { editingContract.value = false } }
  const { id, ...data } = contractForm
  if (id) router.patch(route('children.certificates.contracts.update', { ...params, contract: id }), data, done)
  else router.post(route('children.certificates.contracts.store', params), data, done)
}

const destroy = () => {
  if (confirm('この受給者証を削除しますか？')) {
    router.delete(
      route('children.certificates.destroy', { child: props.child.id, certificate: props.certificate.id })
    )
  }
}

const returnUrl = computed(() => props.billingReturnMonth
  ? route('billing.workflow.index', {
      month: props.billingReturnMonth,
      ...(inspection ? {child_id: props.child.id, resume_stage: 'submission'} : {}),
    })
  : route('children.show', props.child.id))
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
      <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
        <Link v-if="billingReturnMonth" :href="returnUrl" class="text-sm text-primary-700 underline">{{t('billing_return')}}</Link>
        <Link v-else :href="route('children.show', child.id)" class="text-gray-400 hover:text-gray-600 text-sm">
          ← {{ child.name }} へ戻る
        </Link>
        <h2 class="font-semibold text-xl text-gray-800">受給者証 編集</h2>
        <span v-if="billingReturnMonth" class="break-all text-sm text-gray-800" data-testid="certificate-claim-context">{{ child.name }} ／ {{ billingReturnMonth }}</span>
        <span :class="['px-2 py-1 rounded-full text-xs font-medium', statusColor[certificate.status]]">
          {{ STATUS_LABELS[certificate.status] }}
        </span>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-2xl mx-auto sm:px-6 lg:px-8">
        <div class="bg-white border border-gray-200 sm:rounded-lg p-6">
          <BreezeValidationErrors class="mb-4" />

          <form @submit.prevent="update" @invalid.capture="full=true" class="space-y-5">
            <div v-if="!full" class="flex flex-wrap items-center justify-between gap-2 text-sm">
              <p class="w-full font-medium">保存先　{{child.name}}の受給者証 ／ {{form.municipality||'市町村未登録'}}</p>
              <span>有効期間　{{form.valid_from||'—'}} 〜 {{form.valid_to||'—'}}</span>
              <span>支給量 {{certificate.monthly_limit??'未登録'}}日　上限月額 {{certificate.copayment_cap_monthly==null?'未登録':certificate.copayment_cap_monthly+'円'}}</span>
              <ul class="w-full"><li v-for="c in contracts" :key="c.id">契約　{{c.contract_start_date}} 〜 {{c.contract_end_date||'終了日なし'}}　{{c.contracted_amount??'—'}}日</li></ul>
              <button type="button" class="min-h-[44px] text-blue-900 underline" @click="full=true">受給者証の全項目と契約を表示</button>
            </div>
            <div v-show="full" class="grid grid-cols-1 md:grid-cols-2 gap-4">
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
                <label for="certificate-service-type" :class="labelClass">サービス種別</label>
                <select id="certificate-service-type" v-model="form.service_type" :class="inputClass" @change="form.decision_service_code=''">
                  <option value="">未設定</option>
                  <option value="houday">放課後等デイサービス</option>
                  <option value="jidou">児童発達支援</option>
                </select>
              </div>
              <div>
                <label for="certificate-decision_service_code" :class="labelClass">{{ t('decision_code_label') }}</label>
                <select id="certificate-decision_service_code" class="scroll-mt-48" v-model="form.decision_service_code" :disabled="!form.service_type" :class="inputClass">
                  <option value="">{{ t('decision_code_unset') }}</option>
                  <option v-for="d in decisionCodes.filter(d=>d.service_type===form.service_type)" :key="d.code" :value="d.code">{{ d.name }}（{{ d.code }}）</option>
                </select>
                <p class="text-xs text-gray-500 mt-1">{{ t('decision_code_help') }}</p>
              </div>
            </div>
            <div v-show="full" class="space-y-4">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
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

            </div>
            <div class="flex flex-wrap items-center gap-2 pt-4 border-t">
              <button
                type="button"
                v-if="full" @click="destroy"
                class="px-4 py-2 text-sm border border-red-300 text-red-500 rounded-md hover:bg-red-50"
              >削除</button>
              <div class="ml-auto flex flex-wrap gap-3">
                <Link :href="returnUrl" class="px-4 py-2 text-sm text-gray-600 border border-gray-300 rounded-md hover:bg-gray-50">
                  キャンセル
                </Link>
                <button type="submit" class="px-6 py-2 text-sm text-white bg-primary-500 rounded-md hover:bg-primary-600">
                  更新する
                </button>
              </div>
            </div>
          </form>
        </div>

        <section v-show="full" id="certificate-contracts" class="bg-white border border-gray-200 sm:rounded-lg p-6 mt-6" aria-labelledby="certificate-contracts-title">
          <div class="flex items-center justify-between border-b pb-2">
            <h3 id="certificate-contracts-title" class="text-base font-semibold text-gray-800">{{ t('contract_title') }}</h3>
            <button v-if="!editingContract" type="button" @click="openContract()" class="px-3 py-1.5 text-sm border border-primary-300 text-primary-700 rounded-md hover:bg-primary-50">{{ t('contract_add') }}</button>
          </div>
          <p class="text-xs text-gray-500 mt-2">{{ t('contract_help') }}</p>
          <p v-if="!contracts.length && !editingContract" class="text-sm text-gray-500 mt-3">{{ t('contract_none') }}</p>
          <table v-if="contracts.length" class="w-full text-sm mt-3">
            <thead><tr class="text-left text-xs text-gray-500"><th class="py-1">{{ t('contract_start') }}</th><th>{{ t('contract_end') }}</th><th>{{ t('contract_amount') }}</th><th>{{ t('contract_record_number') }}</th><th>{{ t('contract_first_service') }}</th><th></th></tr></thead>
            <tbody>
              <tr v-for="c in contracts" :key="c.id" class="border-t">
                <td class="py-2">{{ c.contract_start_date }}</td><td>{{ c.contract_end_date ?? '' }}</td><td>{{ c.contracted_amount }}</td><td>{{ c.record_number }}</td><td>{{ c.first_service_date ?? '' }}</td>
                <td class="text-right"><button type="button" @click="openContract(c)" class="text-primary-700 underline text-xs">{{ t('contract_edit') }}</button></td>
              </tr>
            </tbody>
          </table>
          <form v-if="editingContract" @submit.prevent="saveContract" class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-4">
            <div><label for="contract-start" :class="labelClass">{{ t('contract_start') }}</label><input id="contract-start" v-model="contractForm.contract_start_date" type="date" required :class="inputClass" /></div>
            <div><label for="contract-end" :class="labelClass">{{ t('contract_end') }}</label><input id="contract-end" v-model="contractForm.contract_end_date" type="date" :class="inputClass" /></div>
            <div><label for="contract-amount" :class="labelClass">{{ t('contract_amount') }}</label><input id="contract-amount" v-model.number="contractForm.contracted_amount" type="number" min="1" :max="certificate.monthly_limit || 31" required :class="inputClass" /></div>
            <div><label for="contract-record" :class="labelClass">{{ t('contract_record_number') }}</label><input id="contract-record" v-model.number="contractForm.record_number" type="number" min="1" max="99" required :class="inputClass" /></div>
            <div class="md:col-span-2"><label for="contract-first" :class="labelClass">{{ t('contract_first_service') }}</label><input id="contract-first" v-model="contractForm.first_service_date" type="date" :class="inputClass" /><p class="text-xs text-gray-500 mt-1">{{ t('contract_first_service_help') }}</p></div>
            <div class="md:col-span-2 flex justify-end gap-3">
              <button type="button" @click="editingContract=false" class="px-4 py-2 text-sm text-gray-600 border border-gray-300 rounded-md hover:bg-gray-50">キャンセル</button>
              <button type="submit" class="px-6 py-2 text-sm text-white bg-primary-500 rounded-md hover:bg-primary-600">{{ t('contract_save') }}</button>
            </div>
          </form>
        </section>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
