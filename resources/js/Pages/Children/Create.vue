<script setup>
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link } from '@inertiajs/vue3'
import BreezeValidationErrors from '@/Components/ValidationErrors.vue'
import { useBillingDraft } from '@/billing/useBillingDraft'
import { reactive } from 'vue'
import { router } from '@inertiajs/vue3'

const props = defineProps({
  schools: Array,
})

const form = reactive({
  name: '',
  name_kana: '',
  gender: '',
  birthdate: '',
  grade: '',
  school_id: '',
  disability_type: '',
  disability_note: '',
  allergy_note: '',
  care_note: '',
  pickup_address: '',
  contract_start_date: '',
  contract_status: 'active',
  memo: '',
  ai_draft_consent: false,
  schedule_days: [],
})

const initial = JSON.stringify(form)
useBillingDraft(() => JSON.stringify(form) !== initial)

const DAY_OPTIONS = [
  { value: 'mon', label: '月' },
  { value: 'tue', label: '火' },
  { value: 'wed', label: '水' },
  { value: 'thu', label: '木' },
  { value: 'fri', label: '金' },
  { value: 'sat', label: '土' },
]

const store = () => {
  router.post(route('children.store'), form)
}

// 入力フィールドの共通クラス
const inputClass = 'w-full border border-gray-300 rounded-md px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-primary-300'
const labelClass = 'block text-sm font-medium text-gray-700 mb-1'
</script>

<template>
  <Head title="児童登録" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <div class="flex items-center gap-4">
        <Link :href="route('children.index')" class="text-gray-400 hover:text-gray-600 text-sm">← 一覧へ</Link>
        <h2 class="font-semibold text-xl text-gray-800">児童登録</h2>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
        <div class="bg-white border border-gray-200 sm:rounded-lg p-6">
          <BreezeValidationErrors class="mb-4" />

          <form @submit.prevent="store" class="space-y-6">

            <!-- 基本情報 -->
            <section>
              <h3 class="text-base font-semibold text-gray-800 border-b pb-2 mb-4">基本情報</h3>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                  <label for="child-name" :class="labelClass">児童名 <span class="text-red-500">*</span></label>
                  <input id="child-name" v-model="form.name" type="text" :class="inputClass" placeholder="例：山田 太郎" />
                </div>
                <div>
                  <label for="child-name_kana" :class="labelClass">児童名カナ</label>
                  <input id="child-name_kana" v-model="form.name_kana" type="text" :class="inputClass" placeholder="例：ヤマダ タロウ" />
                </div>
                <div>
                  <label :class="labelClass">性別</label>
                  <div class="flex gap-4 mt-2">
                    <label class="flex items-center gap-1 text-sm">
                      <input type="radio" v-model="form.gender" value="male" /> 男
                    </label>
                    <label class="flex items-center gap-1 text-sm">
                      <input type="radio" v-model="form.gender" value="female" /> 女
                    </label>
                    <label class="flex items-center gap-1 text-sm">
                      <input type="radio" v-model="form.gender" value="other" /> その他
                    </label>
                  </div>
                </div>
                <div>
                  <label for="child-birthdate" :class="labelClass">生年月日</label>
                  <input id="child-birthdate" v-model="form.birthdate" type="date" :class="inputClass" />
                </div>
                <div>
                  <label for="child-grade" :class="labelClass">学年</label>
                  <select id="child-grade" v-model="form.grade" :class="inputClass">
                    <option value="">選択してください</option>
                    <option v-for="g in ['小1','小2','小3','小4','小5','小6','中1','中2','中3','高1','高2','高3','特支']" :key="g" :value="g">{{ g }}</option>
                  </select>
                </div>
                <div>
                  <label for="child-school_id" :class="labelClass">学校</label>
                  <select id="child-school_id" v-model="form.school_id" :class="inputClass">
                    <option value="">選択してください</option>
                    <option v-for="school in schools" :key="school.id" :value="school.id">{{ school.name }}</option>
                  </select>
                </div>
                <div class="md:col-span-2">
                  <label for="child-pickup_address" :class="labelClass">送迎先住所</label>
                  <input id="child-pickup_address" v-model="form.pickup_address" type="text" :class="inputClass" placeholder="例：〇〇市△△町1-2-3" />
                </div>
              </div>
            </section>

            <!-- 支援情報 -->
            <section>
              <h3 class="text-base font-semibold text-gray-800 border-b pb-2 mb-4">支援・配慮情報</h3>
              <div class="space-y-4">
                <div>
                  <label for="child-disability_type" :class="labelClass">障がい種別</label>
                  <input id="child-disability_type" v-model="form.disability_type" type="text" :class="inputClass" placeholder="例：自閉スペクトラム症、ADHD" />
                </div>
                <div>
                  <label for="child-disability_note" :class="labelClass">障がい備考</label>
                  <textarea id="child-disability_note" v-model="form.disability_note" :class="inputClass" rows="2" placeholder="特性や注意事項など" />
                </div>
                <div>
                  <label for="child-allergy_note" :class="labelClass">アレルギー</label>
                  <textarea id="child-allergy_note" v-model="form.allergy_note" :class="inputClass" rows="2" placeholder="食物アレルギー・薬物アレルギーなど" />
                </div>
                <div>
                  <label for="child-care_note" :class="labelClass">配慮事項</label>
                  <textarea id="child-care_note" v-model="form.care_note" :class="inputClass" rows="2" placeholder="環境調整・感覚過敏・コミュニケーションなど" />
                </div>
              </div>
            </section>

            <!-- 契約情報 -->
            <section>
              <h3 class="text-base font-semibold text-gray-800 border-b pb-2 mb-4">契約情報</h3>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                  <label for="child-contract_start_date" :class="labelClass">契約開始日</label>
                  <input id="child-contract_start_date" v-model="form.contract_start_date" type="date" :class="inputClass" />
                </div>
                <div>
                  <label for="child-contract_status" :class="labelClass">契約状況 <span class="text-red-500">*</span></label>
                  <select id="child-contract_status" v-model="form.contract_status" :class="inputClass">
                    <option value="active">契約中</option>
                    <option value="suspended">一時停止</option>
                    <option value="ended">契約終了</option>
                  </select>
                </div>
              </div>
            </section>

            <!-- 利用曜日 -->
            <section>
              <h3 class="text-base font-semibold text-gray-800 border-b pb-2 mb-4">利用曜日</h3>
              <p class="text-xs text-gray-400 mb-3">登録後に個別の編集・削除もできます</p>
              <div class="flex gap-3 flex-wrap">
                <label
                  v-for="opt in DAY_OPTIONS"
                  :key="opt.value"
                  :class="[
                    'flex items-center justify-center w-14 h-14 border rounded-lg cursor-pointer text-sm font-medium transition-colors',
                    form.schedule_days.includes(opt.value)
                      ? 'border-primary-500 bg-primary-50 text-primary-700'
                      : 'border-gray-300 hover:bg-gray-50'
                  ]"
                >
                  <input
                    type="checkbox"
                    :value="opt.value"
                    v-model="form.schedule_days"
                    class="sr-only"
                  />
                  {{ opt.label }}
                </label>
              </div>
            </section>

            <!-- メモ -->
            <section>
              <label for="child-memo" :class="labelClass">メモ</label>
              <textarea id="child-memo" v-model="form.memo" :class="inputClass" rows="3" placeholder="その他の連絡事項など" />
            </section>

            <!-- AI利用同意 -->
            <section>
              <h3 class="text-base font-semibold text-gray-800 border-b pb-2 mb-4">AI下書き生成の利用同意</h3>
              <label class="flex items-start gap-2 text-sm text-gray-700 cursor-pointer">
                <input type="checkbox" v-model="form.ai_draft_consent" class="mt-0.5 rounded-md border-gray-300" />
                <span>
                  個別支援計画・モニタリング記録のAI下書き生成（外部AIサービスへの支援記録送信）について、保護者の同意を取得済み
                  <span class="block text-xs text-gray-400 mt-1">※同意書等で保護者の同意を得てからチェックしてください。未チェックの場合、この児童のAI下書き機能は利用できません。</span>
                </span>
              </label>
            </section>

            <!-- ボタン -->
            <div class="flex justify-end gap-3 pt-4 border-t">
              <Link :href="route('children.index')" class="px-4 py-2 text-sm text-gray-600 border border-gray-300 rounded-md hover:bg-gray-50">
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
