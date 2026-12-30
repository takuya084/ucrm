<script setup>
import DateTimeInput from '@/Components/DateTimeInput.vue'
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link } from '@inertiajs/vue3'
import BreezeValidationErrors from '@/Components/ValidationErrors.vue'
import { reactive } from 'vue'
import { router } from '@inertiajs/vue3'

const props = defineProps({
  children:            Array,
  staffList:           Array,
  defaultStaffId:      Number,
  categoryLabels:      Object,
  contactMethodLabels: Object,
  prefillChildId:      Number,
})

const now = new Date()
const localDatetime = `${now.getFullYear()}-${String(now.getMonth()+1).padStart(2,'0')}-${String(now.getDate()).padStart(2,'0')}T${String(now.getHours()).padStart(2,'0')}:${String(now.getMinutes()).padStart(2,'0')}`

const form = reactive({
  child_id:       props.prefillChildId ?? '',
  guardian_id:    null,
  staff_id:       props.defaultStaffId ?? '',
  contact_method: 'tel',
  contacted_at:   localDatetime,
  category:       'other',
  subject:        '',
  content:        '',
  response:       '',
  status:         'open',
  is_escalated:   false,
})

const store = () => {
  router.post(route('inquiries.store'), form)
}

const inputClass = 'w-full border border-gray-300 rounded-md px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-300'
const labelClass = 'block text-sm font-medium text-gray-700 mb-1'
</script>

<template>
  <Head title="問い合わせ登録" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <div class="flex items-center gap-4">
        <Link :href="route('inquiries.index')" class="text-gray-400 hover:text-gray-600 text-sm">← 一覧へ</Link>
        <h2 class="font-semibold text-xl text-gray-800">問い合わせ登録</h2>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-2xl mx-auto sm:px-6 lg:px-8">
        <div class="bg-white border border-gray-200 rounded-lg p-6">
          <BreezeValidationErrors class="mb-4" />

          <form @submit.prevent="store" class="space-y-5">

            <div>
              <label for="inquiry-child_id" :class="labelClass">対象児童 <span class="text-red-500">*</span></label>
              <select id="inquiry-child_id" v-model="form.child_id" :class="inputClass" required>
                <option value="">選択してください</option>
                <option v-for="c in children" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>

            <div class="grid grid-cols-2 gap-4">
              <div>
                <label for="inquiry-contact_method" :class="labelClass">連絡手段</label>
                <select id="inquiry-contact_method" v-model="form.contact_method" :class="inputClass">
                  <option v-for="(label, val) in contactMethodLabels" :key="val" :value="val">{{ label }}</option>
                </select>
              </div>
              <div>
                <label for="inquiry-category" :class="labelClass">カテゴリ</label>
                <select id="inquiry-category" v-model="form.category" :class="inputClass">
                  <option v-for="(label, val) in categoryLabels" :key="val" :value="val">{{ label }}</option>
                </select>
              </div>
            </div>

            <div>
              <label for="inquiry-staff_id" :class="labelClass">対応者</label>
              <select id="inquiry-staff_id" v-model="form.staff_id" :class="inputClass">
                <option value="">選択してください</option>
                <option v-for="s in staffList" :key="s.id" :value="s.id">{{ s.name }}</option>
              </select>
            </div>

            <div>
              <label :class="labelClass">問い合わせ日時 <span class="text-red-500">*</span></label>
              <DateTimeInput v-model="form.contacted_at" :class="inputClass" required aria-label="問い合わせ日時" />
            </div>

            <div>
              <label for="inquiry-subject" :class="labelClass">件名</label>
              <input id="inquiry-subject" v-model="form.subject" type="text" :class="inputClass" placeholder="件名（省略可）" />
            </div>

            <div>
              <label for="inquiry-content" :class="labelClass">問い合わせ内容 <span class="text-red-500">*</span></label>
              <textarea id="inquiry-content" v-model="form.content" :class="inputClass" rows="4" required placeholder="問い合わせの詳細を記入してください" />
            </div>

            <div>
              <label for="inquiry-response" :class="labelClass">回答・対応内容</label>
              <textarea id="inquiry-response" v-model="form.response" :class="inputClass" rows="3" placeholder="対応した内容、回答した内容など" />
            </div>

            <div class="grid grid-cols-2 gap-4">
              <div>
                <label for="inquiry-status" :class="labelClass">ステータス</label>
                <select id="inquiry-status" v-model="form.status" :class="inputClass">
                  <option value="open">未対応</option>
                  <option value="in_progress">対応中</option>
                  <option value="closed">完了</option>
                </select>
              </div>
              <div class="flex items-end pb-2">
                <label class="flex items-center gap-2 cursor-pointer text-sm">
                  <input v-model="form.is_escalated" type="checkbox" class="w-4 h-4" />
                  管理者にエスカレーション
                </label>
              </div>
            </div>

            <div class="flex justify-end gap-3 pt-4 border-t">
              <Link :href="route('inquiries.index')" class="px-4 py-2 text-sm text-gray-600 border border-gray-300 rounded-md hover:bg-gray-50">
                キャンセル
              </Link>
              <button type="submit" class="px-6 py-2 text-sm text-white bg-primary-500 rounded-md hover:bg-primary-600">
                登録する
              </button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
