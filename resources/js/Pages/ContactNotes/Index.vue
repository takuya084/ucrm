<script setup>
import TaskArt from '@/Components/TaskArt.vue'
import DisclosurePanel from '@/Components/DisclosurePanel.vue'
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link } from '@inertiajs/vue3'
import { router } from '@inertiajs/vue3'
import ContactNoteStatus from '@/Components/ContactNoteStatus.vue'
import FlashMessage from '@/Components/FlashMessage.vue'
import { computed, ref } from 'vue'

const props = defineProps({
  date:         String,
  selectedTask: String,
  taskLabels: Object,
  rows:         Array,
  statusLabels: Object,
  exportYears:  Array,
  children:     Array,
})

// 年間PDF出力（年末の保存運用）
const exportYear    = ref(props.exportYears?.[0] ?? String(new Date().getFullYear()))
const exportChildId = ref(null)

const exportChildUrl = computed(() =>
  exportChildId.value
    ? route('contact-notes.export-yearly', { year: exportYear.value, child_id: exportChildId.value })
    : null
)
const exportZipUrl = computed(() =>
  route('contact-notes.export-yearly-zip', { year: exportYear.value })
)

const selectedDate = ref(props.date)
const changeDate = () => {
  router.visit(route('contact-notes.index', { date: selectedDate.value, ...(props.selectedTask ? { task: props.selectedTask } : {}) }))
}
const moveDay = (diff) => {
  const d = new Date(selectedDate.value)
  d.setDate(d.getDate() + diff)
  selectedDate.value = d.toISOString().slice(0, 10)
  changeDate()
}

const summary = computed(() => ({
  total:     props.rows.length,
  published: props.rows.filter(r => r.note?.status === 'published').length,
  draft:     props.rows.filter(r => r.note?.status === 'draft').length,
  none:      props.rows.filter(r => !r.note).length,
  read:      props.rows.filter(r => r.note?.read_at).length,
  homeEntry: props.rows.filter(r => r.note?.guardian_submitted_at).length,
}))

const publish = (row) => {
  if (!confirm(`${row.child_name} さんの連絡帳を保護者に公開します。よろしいですか？`)) return
  router.post(route('contact-notes.publish', row.note.id), {}, { preserveScroll: true })
}
const unpublish = (row) => {
  if (!confirm(`${row.child_name} さんの連絡帳の公開を取り下げます。本文と家庭からの連絡は記録に残ります。よろしいですか？`)) return
  router.post(route('contact-notes.unpublish', row.note.id), {}, { preserveScroll: true })
}

const retryingId = ref(null)
const refreshing = ref(false)
const actionError = ref('')
const refreshDelivery = () => {
  if (refreshing.value || retryingId.value) return
  actionError.value = ''
  router.reload({ only: ['rows'], preserveScroll: true,
    onStart: () => { refreshing.value = true },
    onError: () => { actionError.value = '最新の状態を取得できませんでした。時間をおいて更新してください。' },
    onFinish: () => { refreshing.value = false },
  })
}
const retryDelivery = (row) => {
  if (retryingId.value || !row.delivery?.canRetry) return
  if (!confirm(`${row.child_name} さんの連絡帳の現在の公開状態を、現在の連携先へ再送します。公開状態と本文は変更しません。よろしいですか？`)) return
  actionError.value = ''
  retryingId.value = row.note.id
  router.post(route('contact-notes.retry-delivery', row.note.id), {}, { preserveScroll: true,
    onError: () => { actionError.value = '再試行を受け付けられませんでした。最新の状態を確認してください。' },
    onFinish: () => { retryingId.value = null },
  })
}

const fmtTime = (v) => v ? v.replace('T', ' ').slice(11, 16) : ''
</script>

<template>
  <Head title="記録・連絡帳" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="hug-illustrated font-semibold text-xl text-gray-800"><TaskArt kind="notes" class="hug-heading-art"/>記録・連絡帳</h2>
    </template>

    <div class="py-8">
      <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <FlashMessage />
        <p v-if="actionError" role="alert" class="text-sm text-red-700">{{ actionError }}</p>
        <button type="button" class="text-sm text-primary-700 underline disabled:opacity-50" :disabled="refreshing || retryingId !== null" @click="refreshDelivery">{{ refreshing ? '更新中…' : '最新の状態に更新' }}</button>
        <p class="text-sm text-gray-600">家庭の連絡を確認 → 記録を入力 → 保護者に公開。</p>

        <!-- 日付ナビ -->
        <div class="bg-white border border-gray-200 rounded-lg p-2 sm:p-4 grid grid-cols-[auto_minmax(0,1fr)_auto] sm:flex items-center gap-1 sm:gap-3">
          <button @click="moveDay(-1)" class="px-1 sm:px-3 min-h-[44px] text-sm border border-gray-300 rounded-md hover:bg-gray-50">← 前日</button>
          <input aria-label="連絡帳の日付" v-model="selectedDate" type="date" @change="changeDate"
            class="min-w-0 w-full sm:w-auto border border-gray-300 rounded-md px-1 sm:px-3 py-1.5 text-sm" />
          <button @click="moveDay(1)" class="px-1 sm:px-3 min-h-[44px] text-sm border border-gray-300 rounded-md hover:bg-gray-50">翌日 →</button>

        </div>

        <div v-if="selectedTask" role="status" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-primary-200 bg-primary-50 px-4 py-3 text-sm">
          <span><strong>{{ taskLabels[selectedTask] }}</strong> ／ {{ rows.length }}人</span>
          <Link :href="route('contact-notes.index', { date })" class="font-semibold text-primary-700 underline">全件表示</Link>
        </div>

        <!-- サマリー -->
        <div class="hug-totals grid grid-cols-2 sm:grid-cols-5 gap-3">
          <div class="bg-white rounded-lg border border-gray-200 p-3 text-center">
            <div class="text-xl font-bold text-gray-700">{{ summary.total }}</div>
            <div class="text-xs text-gray-500">対象児童</div>
          </div>
          <div class="bg-green-50 rounded-lg shadow-sm p-3 text-center">
            <div class="text-xl font-bold text-green-700">{{ summary.published }}</div>
            <div class="text-xs text-gray-500">公開済み</div>
          </div>
          <div class="bg-gray-50 rounded-lg shadow-sm p-3 text-center">
            <div class="text-xl font-bold text-gray-500">{{ summary.draft }}</div>
            <div class="text-xs text-gray-500">下書き</div>
          </div>
          <div class="bg-blue-50 rounded-lg shadow-sm p-3 text-center">
            <div class="text-xl font-bold text-blue-700">{{ summary.read }}</div>
            <div class="text-xs text-gray-500">保護者既読</div>
          </div>
          <div class="bg-amber-50 rounded-lg shadow-sm p-3 text-center">
            <div class="text-xl font-bold text-amber-700">{{ summary.homeEntry }}</div>
            <div class="text-xs text-gray-500">家庭記入あり</div>
          </div>
        </div>

        <!-- 一覧 -->
        <div class="bg-white border border-gray-200 rounded-lg overflow-hidden">
          <div v-if="rows.length === 0" class="py-12 text-center text-gray-400">
            {{ selectedTask ? '該当する未対応業務はありません' : 'この日の対象児童がいません' }}
          </div>
          <div v-else class="divide-y">
            <div v-for="row in rows" :key="row.child_id" :id="'child-' + row.child_id" class="scroll-mt-4 p-4 flex items-center gap-3 flex-wrap">
              <!-- 児童名 -->
              <div class="w-40">
                <Link :href="route('children.show', row.child_id)"
                  class="font-medium text-gray-900 hover:text-primary-600 text-sm">{{ row.child_name }}</Link>
              </div>

              <ContactNoteStatus :state="row.state" />
              <div v-if="row.delivery?.pending" class="w-full rounded-md border border-amber-200 bg-amber-50 p-3 text-sm" :aria-label="`${row.child_name}の連携状況`">
                <p class="text-amber-900">{{ row.delivery.reason }}</p>
                <p v-if="row.delivery.attemptedAt" class="mt-1 text-xs text-gray-600">最終送信試行 {{ row.delivery.attemptedAt }}（日本時間）</p>
                <button type="button" class="mt-2 rounded-md border border-primary-400 bg-white px-3 py-2 font-semibold text-primary-700 disabled:opacity-50"
                  :disabled="!row.delivery.canRetry || retryingId !== null || refreshing" @click="retryDelivery(row)">{{ retryingId === row.note.id ? '受付中…' : '連携を再試行' }}</button>
              </div>

              <div v-if="row.note?.guardian_submitted_at" class="w-full rounded-md border border-amber-200 bg-amber-50 p-3 space-y-2">
                <p class="font-semibold text-sm">家庭からの連絡</p>
                <p class="text-sm whitespace-pre-wrap">
                  <span v-if="row.note.home_temperature">体温：{{ row.note.home_temperature }}　</span>
                  <span v-if="row.note.home_sleep">睡眠：{{ row.note.home_sleep }}　</span>
                  <span v-if="row.note.home_medication">服薬：{{ row.note.home_medication }}　</span>
                  <span v-if="row.note.home_condition">体調：{{ row.note.home_condition }}</span>
                </p>
                <p class="text-sm whitespace-pre-wrap">{{ row.note.guardian_comment }}</p>
                <p v-if="!row.state.homePending" class="text-sm text-green-700">事業所確認済み {{ new Date(row.note.guardian_checked_at).toLocaleString('ja-JP') }}</p>
                <button v-else type="button" class="rounded-md bg-amber-700 px-3 py-2 text-sm text-white"
                  @click="router.post(route('contact-notes.check-guardian', row.note.id), { guardian_revision: row.note.guardian_source_revision ?? 0 }, { preserveScroll: true })">家庭からの連絡を確認した</button>
              </div>
              <!-- メッセージ冒頭プレビュー -->
              <p v-if="row.note?.guardian_message" class="hidden sm:block flex-1 text-xs text-gray-400 truncate min-w-0">
                {{ row.note.guardian_message }}
              </p>

              <!-- 操作 -->
              <div class="ml-auto flex items-center gap-2">
                <button
                  v-if="row.note?.status === 'published'"
                  @click="unpublish(row)"
                  class="text-xs px-3 py-1.5 border border-amber-500 text-amber-800 rounded-md hover:bg-amber-50"
                >公開を取り下げる</button>
                <button
                  v-if="row.note && row.note.status === 'draft' && (row.note.guardian_message || row.note.meal_note || row.note.health_note)"
                  @click="publish(row)"
                  class="text-xs px-3 py-1.5 bg-green-500 text-white rounded-md hover:bg-green-600"
                >保護者に公開</button>
                <Link
                  v-if="row.support_record_id"
                  :href="route('support-records.edit', row.support_record_id)"
                  class="text-xs px-3 py-1.5 border border-primary-300 text-primary-600 rounded-md hover:bg-primary-50"
                >記録・連絡帳を編集</Link>
                <Link
                  v-else-if="row.usage_record_id"
                  :href="route('support-records.create', { usage_record_id: row.usage_record_id })"
                  class="text-xs px-3 py-1.5 bg-green-500 text-white rounded-md hover:bg-green-600"
                >記録・連絡帳を入力</Link>
              </div>
            </div>
          </div>
        </div>

        <!-- 年間PDF出力（年末の保存運用。要配慮個人情報の一括出力のためリーダー以上のみ） -->
        <DisclosurePanel v-if="['admin', 'leader'].includes($page.props.auth.staff_role)" id="annual-contact-export" title="年間PDF出力（記録の保存用）">
          <div class="flex items-center gap-3 flex-wrap">
            <select aria-label="出力する年" v-model="exportYear" class="border border-gray-300 rounded-md px-3 py-1.5 text-sm">
              <option v-for="y in exportYears" :key="y" :value="y">{{ y }}年</option>
            </select>
            <select aria-label="出力する児童" v-model="exportChildId" class="border border-gray-300 rounded-md px-3 py-1.5 text-sm">
              <option :value="null">― 児童を選択 ―</option>
              <option v-for="c in children" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
            <a
              v-if="exportChildUrl"
              :href="exportChildUrl"
              class="px-4 py-1.5 text-sm text-white bg-primary-500 rounded-md hover:bg-primary-600"
            >この児童の1年分をPDF出力</a>
            <span v-else class="px-4 py-1.5 text-sm text-gray-300 border border-gray-200 rounded-md cursor-not-allowed">
              この児童の1年分をPDF出力
            </span>
            <a
              :href="exportZipUrl"
              class="px-4 py-1.5 text-sm text-primary-600 border border-primary-300 rounded-md hover:bg-primary-50"
            >全児童分を一括出力（ZIP）</a>
          </div>
          <p class="text-xs text-gray-400 mt-2">
            指定した年の1月〜12月の連絡帳（未公開の下書き・家庭からの連絡を含む全記録）をPDFにまとめます。出力は監査ログに記録されます。
          </p>
        </DisclosurePanel>

        <p class="text-xs text-gray-400">
          この一覧から児童を選び、支援記録・連絡帳を入力します。公開すると保護者アプリ（予約システム）に配信されます。
        </p>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
