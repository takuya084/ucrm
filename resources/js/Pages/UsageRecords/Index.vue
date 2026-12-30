<script setup>
import TaskArt from '@/Components/TaskArt.vue'
import BillingUsageConditions from '@/Components/BillingUsageConditions.vue'
import AttendanceTimeInput from '@/Components/AttendanceTimeInput.vue'
import {useAttendanceTimeClipboard} from '@/lib/useAttendanceTimeClipboard.mjs'
import MenuDestination from '@/Components/MenuDestination.vue'
import DisclosurePanel from '@/Components/DisclosurePanel.vue'
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import FlashMessage from '@/Components/FlashMessage.vue'
import ContactNoteStatus from '@/Components/ContactNoteStatus.vue'
import { ref, computed, watch } from 'vue'
import { router } from '@inertiajs/vue3'
import axios from 'axios'
import { useBillingDraft } from '@/billing/useBillingDraft'

const props = defineProps({
  billingReturnMonth: String,
  date:              String,
  dayName:           String,
  rows:              Array,
  dataSource:        String, // 'yoyaku' | 'schedule' | 'records'
  hasRecords:        Boolean,
  availableChildren: Array,
  revision: String,
  serverTs:          Number, // サーバーが毎回発行するタイムスタンプ（prop変更検知用）
})

const page=usePage()
const canReviewMonthly=computed(()=>['admin','leader'].includes(page.props.auth.staff_role))

const LOCATION_LABELS = { school: '学校', home: '自宅', parents: '親送迎', others: 'その他' }
const locationLabel = (loc) => LOCATION_LABELS[loc] ?? loc

// 日付ナビゲーション
const selectedDate = ref(props.date)
const goToDate = () => {
  const date = selectedDate.value
  selectedDate.value = props.date
  if (date) router.get(route('usage-records.index'), { date }, { preserveState: false })
}

// 各行の記録を ref で管理
const rosterRows = () => props.rows.map(row => ({ ...row, transport_review: { ...row.transport_review } }))
const records = ref(rosterRows())

// serverTs が変わる＝サーバーから新しいデータが届いた → records を最新propsで上書き
watch(() => props.serverTs, () => {
  records.value = rosterRows()
  selectedDate.value = props.date
  revision = props.revision
  hasSaved.value = props.hasRecords
  savedValues.value = inputValues()
  persisted = persistedRows()
  statusSelections.clear()
  saveStatus.value = ''
  conflict.value = false
  failedRemoval.value = null
  timeClipboard.reset()
})

// 追加パネルの表示制御
const showAddPanel = ref(false)
const selectedChildId = ref('')

// 現在リストにいる child_id の集合（追加候補のフィルタリング用）
const currentChildIds = computed(() => new Set(records.value.map(r => r.child_id)))

// サーバーから来た availableChildren のうち、まだリストにいないもの
const availableToAdd = computed(() =>
  props.availableChildren.filter(c => !currentChildIds.value.has(c.id))
)

// ── 自動保存 ─────────────────────────────────────────────
const saveError = ref('')
const saveStatus = ref('')   // '' | 'saving' | 'saved' | 'error'
let revision = props.revision
const hasSaved = ref(props.hasRecords)
const conflict = ref(false)
const failedRemoval = ref(null)
const removing = ref(null)
const inputValues = (exclude = null) => JSON.stringify(records.value.filter(r => r.child_id !== exclude).map(row => [
  row.child_id, row.status, row.absent_reason, row.check_in_time, row.check_out_time,
  row.memo, row.billing_target, row.billing_context, row.transport_review,
]))
// Snapshot before sending. An edit made while the request is in flight
// must still be compared with the last acknowledged values.
const attendanceFields = r => ({
  status:r.status, absent_reason:r.absent_reason, billing_target:r.billing_target,
  memo:r.memo, billing_context:r.billing_context || {},
  check_in_time:r.check_in_time || null, check_out_time:r.check_out_time || null,
})
const persistedRows = () => new Map(records.value.filter(r=>r.usage_record_id)
  .map(r=>[r.child_id, JSON.parse(JSON.stringify(attendanceFields(r)))]))
let persisted = persistedRows()
const savedValues = ref(inputValues())
const dirty = computed(() => inputValues() !== savedValues.value)
useBillingDraft(() => dirty.value || ['saving', 'error'].includes(saveStatus.value), () => saveInFlight)

let saveTimer = null
let saveInFlight = false
let saveRequested = false
// A → B → A during a write still needs to confirm the last selection
// against the new revision, without sending any other child's data.
const statusSelections = new Set()

const setTransport = (row, direction) => {
  row.transport_edits = { ...row.transport_edits, [direction]: row.transport_review[direction] }
  autoSave()
}

// Keep a single request in flight. Rapid edits are coalesced into the latest
// changes after the preceding write, so an older save cannot finish last.
const autoSave = async (removedId = null) => {
  if (conflict.value) return
  if (failedRemoval.value && !removedId) return
  let removal = Number.isInteger(removedId) ? removedId : null
  if (removal) removing.value = removal
  failedRemoval.value = null
  saveRequested = true
  saveError.value = ''
  saveStatus.value = 'saving'
  clearTimeout(saveTimer)
  if (saveInFlight) return
  saveInFlight = true
  try {
    while (saveRequested) {
      saveRequested = false
      const selected = new Set(statusSelections)
      statusSelections.clear()
      const transportEdits = new Map(records.value.map(r => [r.child_id, { ...r.transport_edits }]))
      const snapshot = inputValues(removal)
      const next = new Map()
      const updates = []
      for (const row of records.value) {
        const id = row.child_id
        if (id === removal) continue
        const before = persisted.get(id)
        const fields = JSON.parse(JSON.stringify(attendanceFields(row)))
        next.set(id, fields)
        const changed = Object.fromEntries(Object.entries(fields).filter(([key,value]) =>
          !before || JSON.stringify(value) !== JSON.stringify(before[key])))
        const transport = transportEdits.get(id)
        if (Object.keys(transport).length) changed.transport_review = transport
        if (selected.has(id) || Object.keys(changed).length) updates.push({child_id:id, status:row.status, ...changed})
      }
      if (!updates.length && !removal) continue
      const res = await axios.post(route('usage-records.bulk-store'), {
        date: props.date, revision, removed_ids: removal ? [removal] : [], records: updates,
      })
      if (!res.data.revision) throw new Error('Missing save confirmation')
      revision = res.data.revision
      persisted = next
      hasSaved.value = true
      if (removal) {
        records.value = records.value.filter(r => r.child_id !== removal)
        removal = null
      }
      savedValues.value = snapshot
      const ids = res.data.ids ?? {}
      records.value.forEach(r => {
        if (ids[r.child_id]) r.usage_record_id = ids[r.child_id]
        for (const [direction, choice] of Object.entries(transportEdits.get(r.child_id) || {})) {
          if (r.transport_edits?.[direction] === choice) delete r.transport_edits[direction]
        }
      })
    }
    saveStatus.value = 'saved'
    saveTimer = setTimeout(() => { saveStatus.value = '' }, 1500)
  } catch (error) {
    conflict.value = error.response?.status === 409
    const detail = error.response?.data
    saveError.value = Object.values(detail?.errors || {}).flat()[0] || detail?.error ||
      ([409, 422, 423].includes(error.response?.status) ? detail?.message : '')
    if (removal && !conflict.value) {
      failedRemoval.value = removal
      const name = records.value.find(r => r.child_id === removal)?.child_name
      saveError.value = name + 'の削除は一覧に反映されていません。' + (saveError.value || '')
    }
    // Keep the edited values on screen and require an explicit retry.
    saveRequested = false
    saveStatus.value = 'error'
  } finally {
    removing.value = null
    saveInFlight = false
  }
}

// Clipboard row order follows only the visible attendance time inputs.
const timeRows = computed(() => records.value.filter(row => row.status === 'attended'))
const timeClipboard = useAttendanceTimeClipboard({
  rows: () => timeRows.value.length,
  read: (row, col) => timeRows.value[row][col ? 'check_out_time' : 'check_in_time'],
  write: (row, col, value) => { timeRows.value[row][col ? 'check_out_time' : 'check_in_time'] = value },
  save: autoSave,
})
watch(() => timeRows.value.map(row => row.child_id).join(','), () => timeClipboard.reset(), {flush: 'sync'})

// 行を削除
const removeRow = (row) => {
  if (saveInFlight || conflict.value) return
  if (row.usage_record_id) {
    if (!confirm(`${row.child_name} をこの日のリストから削除しますか？\n（この日の利用実績から外れます）`)) {
      return
    }
    autoSave(row.child_id)
    return
  }
  const idx = records.value.findIndex(r => r.child_id === row.child_id)
  if (idx !== -1) {
    records.value.splice(idx, 1)
    if (records.value.length) autoSave()
    else if (!hasSaved.value) savedValues.value = inputValues()
  }
}

// 児童を追加
const addChild = () => {
  const id    = Number(selectedChildId.value)
  const child = props.availableChildren.find(c => c.id === id)
  if (!child) return

  records.value.push({
    child_id:                child.id,
    child_name:              child.name,
    child_name_kana:         child.name_kana,
    school_name:             child.school?.name ?? null,
    pickup_required:         child.pickup_required ?? false,
    yoyaku_pickup_time:      null,
    yoyaku_dropoff_time:     null,
    yoyaku_pickup_location:  null,
    yoyaku_dropoff_location: null,
    usage_record_id:         null,
    status:                  'attended',
    absent_reason:           '',
    transport_review:       { pickup: 'auto', dropoff: 'auto' },
    billing_target:          true,
    memo:                    '',
    billing_context:         {},
    check_in_time:           '',
    check_out_time:          '',
    service_label:          child.service_label,
    school_day_confirmed:    child.school_day_confirmed,
    school_day_label:        child.school_day_label,
    has_support_record:      false,
    support_record_id:       null,
  })

  selectedChildId.value = ''
  showAddPanel.value = false
  autoSave()
}

// 集計
const summary = computed(() => ({
  attended:    records.value.filter(r => r.status === 'attended').length,
  absent:      records.value.filter(r => r.status !== 'attended').length,
  total:       records.value.length,
  withSupport: records.value.filter(r => r.has_support_record).length,
}))

const STATUS_OPTIONS = [
  { value: 'attended',      label: '出席',           color: 'text-green-700 bg-green-50 border-green-200' },
  { value: 'absent_notice', label: '欠席（連絡あり）', color: 'text-amber-700 bg-amber-50 border-amber-200' },
  { value: 'absent',        label: '無断欠席',         color: 'text-red-700 bg-red-50 border-red-200' },
  { value: 'cancel',        label: 'キャンセル',        color: 'text-gray-600 bg-gray-50 border-gray-200' },
]

// Keep the server's child order during editing. Moving a row after a status
// change puts another child's button under the pointer on the next click.

// ステータス変更（支援記録がある児童を出席以外にする場合は確認）→ 自動保存
const changeStatus = (row, newStatus) => {
  if (newStatus === row.status) return
  if (row.has_support_record && row.status === 'attended' && newStatus !== 'attended') {
    if (!confirm('この児童には支援記録があります。\nステータスを変更してもよいですか？\n（支援記録は保持されます。出席に戻せば元通りになります）')) {
      return
    }
  }
  statusSelections.add(row.child_id)
  row.status = newStatus
  autoSave()
}

</script>

<template>
  <Head title="日別の出欠・利用実績" />
  <BreezeAuthenticatedLayout>
    <template #header><Link v-if="billingReturnMonth" :href="route('billing.workflow.index',{month:billingReturnMonth})" class="mb-2 inline-block text-sm text-primary-700 underline">請求ボードへ戻る</Link>
      <div class="flex items-center gap-3 flex-wrap">
        <h2 class="hug-illustrated font-semibold text-xl text-gray-800"><TaskArt kind="visit" class="hug-heading-art"/>日別の出欠・利用実績</h2>
        <Link v-if="canReviewMonthly" :href="route('billing.daily-records.index',{month:date.slice(0,7)})" class="text-sm text-primary-700 underline">月別の利用実績・請求確認</Link>
        <MenuDestination label="欠席連絡・相談記録" :href="route('absences.index', {date})" />

        <!-- データソースバッジ -->
        <a v-if="saveStatus === 'error'" href="#attendance-error" class="text-sm text-red-700 underline">{{ conflict ? '更新の競合・未保存' : '未保存' }}</a>
        <span v-else-if="saveStatus === 'saving'" class="text-sm text-gray-600">保存中…</span>
        <span v-else-if="dirty" class="text-sm text-amber-800">未保存</span>
        <span v-else-if="!hasSaved && dataSource === 'yoyaku'"
          class="text-xs px-2 py-1 bg-blue-100 text-blue-700 rounded-full font-medium">
          送迎予約システム連携中
        </span>
        <span v-else-if="hasSaved"
          class="text-xs px-2 py-1 bg-green-100 text-green-700 rounded-full font-medium">
          保存済み
        </span>
        <span v-else
          class="text-xs px-2 py-1 bg-amber-100 text-amber-700 rounded-full">
          固定スケジュール
        </span>

        <!-- 日付ナビゲーション -->
        <div class="flex items-center gap-2">
          <button
            @click="selectedDate = new Date(new Date(selectedDate).getTime() - 86400000).toISOString().slice(0,10); goToDate()"
            class="px-2 py-1 border rounded-md text-sm hover:bg-gray-100"
          >◀</button>
          <input
            v-model="selectedDate"
            type="date" aria-label="利用日"
            class="border border-gray-300 rounded-md px-2 py-1 text-sm"
            @change="goToDate"
          />
          <span class="text-sm font-medium text-primary-600">（{{ dayName }}曜日）</span>
          <button
            @click="selectedDate = new Date(new Date(selectedDate).getTime() + 86400000).toISOString().slice(0,10); goToDate()"
            class="px-2 py-1 border rounded-md text-sm hover:bg-gray-100"
          >▶</button>
        </div>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <p class="text-sm text-gray-600">当日の実際の出欠・利用時間・送迎完了を記録します。変更は自動保存されます。</p>
        <DisclosurePanel id="attendance-billing-help" title="利用時間・送迎・請求対象の見方">
          <dl class="space-y-2 p-3 text-sm">
            <div><dt class="font-medium">来所・退所</dt><dd>実際に利用した時刻です。送迎の予定時刻とは別に入力します。</dd></div>
            <div><dt class="font-medium">迎え予定・送り予定</dt><dd>送迎予約システムの予定です。実際に事業所が送迎したかを片道ごとに記録します。</dd></div>
            <div><dt class="font-medium">給付費の請求対象</dt><dd>この日の利用を請求計算に含める項目です。外すと利用・送迎が計算対象から外れます。送迎対象外でも、利用の請求には必要です。</dd></div>
          </dl>
        </DisclosurePanel>
        <FlashMessage />

        <!-- 集計バー -->
        <div class="hug-totals grid grid-cols-4 gap-3">
          <div class="bg-white rounded-lg border border-gray-200 p-4 text-center">
            <div class="text-2xl font-bold text-gray-800">{{ summary.total }}</div>
            <div class="text-xs text-gray-500 mt-1">本日予定</div>
          </div>
          <div class="bg-green-50 rounded-lg shadow-sm p-4 text-center">
            <div class="text-2xl font-bold text-green-700">{{ summary.attended }}</div>
            <div class="text-xs text-gray-500 mt-1">出席</div>
          </div>
          <div class="bg-amber-50 rounded-lg shadow-sm p-4 text-center">
            <div class="text-2xl font-bold text-amber-700">{{ summary.absent }}</div>
            <div class="text-xs text-gray-500 mt-1">欠席</div>
          </div>
          <div class="bg-primary-50 rounded-lg shadow-sm p-4 text-center">
            <div class="text-2xl font-bold text-primary-700">{{ summary.withSupport }}</div>
            <div class="text-xs text-gray-500 mt-1">支援記録済</div>
          </div>
        </div>

        <!-- 出席一覧 -->
        <div class="bg-white border border-gray-200 rounded-lg overflow-hidden">
          <div class="p-4 border-b flex justify-between items-center">
            <h3 class="font-medium text-gray-700">{{ date.slice(0, 10) }} の出席記録</h3>
            <span role="status" v-if="saveStatus === 'saving'" class="text-xs text-gray-400">保存中...</span>
            <span role="status" v-else-if="saveStatus === 'saved' && !dirty" class="text-xs text-green-600 font-medium">✓ 保存完了</span>
            <span v-else-if="saveStatus === 'error'" class="text-xs text-red-600 font-medium">保存失敗</span>
            <span v-else class="text-xs text-gray-300">自動保存</span>
          </div>

          <!-- テンプレートモードの注記 + 初回保存ボタン -->
          <div v-if="!hasSaved && records.length > 0"
            class="px-4 py-2 bg-blue-50 border-b text-xs text-blue-600 flex items-center justify-between gap-2">
            <span>{{dataSource==='yoyaku'?'送迎予約':'固定スケジュール'}}から読み込みました。まず利用予定を保存してください。以後の変更は自動保存されます。</span>
            <button @click="autoSave()" class="px-4 py-1.5 bg-primary-500 text-white text-xs rounded-md hover:bg-primary-600 whitespace-nowrap">
              この日の利用予定を保存
            </button>
          </div>

          <div v-if="records.length === 0" class="py-12 text-center text-slate-600">
            <p>この日の利用予定児童が登録されていません</p>
            <p class="text-xs mt-1">「＋ 児童を追加」から手動で追加できます</p>
          </div>

          <div v-else class="attendance-entries" @focusin="timeClipboard.focus" @pointerdown="timeClipboard.pointer"
            @copy="timeClipboard.copy" @paste="timeClipboard.paste" @keydown="timeClipboard.keydown">
            <article v-for="row in records" :inert="removing === row.child_id || !!failedRemoval" tabindex="-1" :id="'usage-'+row.child_id" :key="row.child_id" class="attendance-entry" :data-attendance-status="row.status" :aria-label="row.child_name + 'の出席記録'">
              <header class="attendance-entry-header">
                <div class="attendance-person">
                  <span class="workspace-avatar" aria-hidden="true">{{ row.child_name.replace('【架空】', '').trim().slice(0, 1) }}</span>
                  <div class="min-w-0">
                    <Link :href="route('children.show', row.child_id)" class="font-semibold text-gray-900 hover:text-primary-600">{{ row.child_name }}</Link>
                    <p class="text-xs text-gray-500">{{ row.school_name ?? '学校未登録' }}</p>
                  </div>
                </div>
                <div class="attendance-status-choices" role="group" :aria-label="row.child_name + 'の出欠'">
                  <button v-for="opt in STATUS_OPTIONS" :key="opt.value" type="button" @click="changeStatus(row, opt.value)"
                    :aria-pressed="row.status === opt.value" :class="['rounded-full border px-3 py-2 text-sm font-semibold transition-colors', row.status === opt.value ? opt.color : 'border-gray-200 bg-white text-gray-500 hover:bg-gray-50']">{{ opt.label }}</button>
                </div>
                <button v-if="!row.has_support_record" type="button" :disabled="saveStatus === 'saving' || conflict || !!failedRemoval" @click="removeRow(row)" class="attendance-remove" title="この日のリストから削除" :aria-label="row.child_name + 'をこの日のリストから削除'">×</button>
                <span v-else class="attendance-remove opacity-30" title="支援記録があるため削除できません（キャンセルに変更してください）" aria-hidden="true">×</span>
              </header>

              <div v-if="row.status !== 'attended'" class="p-4">
                <label class="block text-sm text-gray-700">欠席理由
                  <input v-model="row.absent_reason" type="text" :aria-label="row.child_name + 'の欠席理由'" placeholder="欠席理由（例：体調不良）" class="mt-1 w-full rounded-md border-gray-300 px-3 py-2 text-sm" @change="autoSave()" />
                </label>
              </div>
              <div v-else class="attendance-entry-fields">
                <div class="attendance-field-group" role="group" :aria-label="row.child_name + 'の利用時間'">
                  <h4 class="attendance-field-title">利用時間（実績）</h4>
                  <div class="grid grid-cols-2 gap-3">
                    <label class="text-sm text-gray-600">来所
                      <AttendanceTimeInput v-model="row.check_in_time" :aria-label="`${row.child_name}の来所時刻`"
                        data-attendance-time :data-clip-row="timeRows.indexOf(row)" :data-clip-col="0"
                        :class="{'shift-clipboard-selected': timeClipboard.selected(timeRows.indexOf(row), 0)}"
                        class="mt-1 block w-full rounded-md border-gray-300 text-base tabular-nums" @change="autoSave()" />
                    </label>
                    <label class="text-sm text-gray-600">退所
                      <AttendanceTimeInput v-model="row.check_out_time" :aria-label="`${row.child_name}の退所時刻`"
                        data-attendance-time :data-clip-row="timeRows.indexOf(row)" :data-clip-col="1"
                        :class="{'shift-clipboard-selected': timeClipboard.selected(timeRows.indexOf(row), 1)}"
                        class="mt-1 block w-full rounded-md border-gray-300 text-base tabular-nums" @change="autoSave()" />
                    </label>
                  </div>
                  <div class="mt-3 flex flex-wrap items-center gap-3 text-sm">
                    <span class="rounded-md bg-gray-100 px-2 py-1">{{ row.service_label || '受給者証未設定' }}</span>
                    <span class="rounded-md px-2 py-1" :class="row.school_day_confirmed || row.school_day_label === '対象外' ? 'bg-blue-50 text-blue-800' : 'bg-amber-50 text-amber-900'">{{ row.school_day_label || '未設定' }}</span>
                  </div>
                </div>
                <div class="attendance-field-group" role="group" :aria-label="row.child_name + 'の送迎・請求'">
                  <h4 class="attendance-field-title">送迎の予定・実施</h4>
                  <div v-if="row.pickup_required" class="space-y-3">
                    <p v-if="row.yoyaku_pickup_time || row.yoyaku_dropoff_time" class="rounded-md bg-blue-50 px-3 py-2 text-sm text-blue-800">
                      <span v-if="row.yoyaku_pickup_time" class="mr-3">迎え予定 {{ row.yoyaku_pickup_time }} {{ locationLabel(row.yoyaku_pickup_location) }}</span>
                      <span v-if="row.yoyaku_dropoff_time">送り予定 {{ row.yoyaku_dropoff_time }} {{ locationLabel(row.yoyaku_dropoff_location) }}</span>
                    </p>
                    <div class="flex flex-wrap gap-3">
                      <label v-for="(label, direction) in { pickup: '迎え実績', dropoff: '送り実績' }" :key="direction" class="attendance-check">
                        <span>{{ label }}</span>
                        <select v-model="row.transport_review[direction]" class="rounded border-gray-300 py-1 pr-7 text-xs" @change="setTransport(row, direction)">
                          <option value="auto">{{ row.transport_imported?.[direction] ? '事業所送迎（取込済み）' : '未入力' }}</option>
                          <option value="performed">事業所送迎（確認済み）</option>
                          <option value="none">送迎なし（確認済み）</option>
                        </select>
                      </label>
                    </div>
                  </div>
                  <p v-else class="text-sm text-gray-500">送迎対象外</p>
                  <label class="attendance-check mt-3"><input v-model="row.billing_target" type="checkbox" @change="autoSave()" />給付費の請求対象</label>
                </div>
                <div class="attendance-field-group">
                  <h4 class="attendance-field-title">メモ</h4>
                  <input v-model="row.memo" type="text" :aria-label="row.child_name + 'のメモ'" placeholder="メモ" class="w-full rounded-md border-gray-300 px-3 py-2 text-sm" @change="autoSave()" />
                </div>
              </div>
              <BillingUsageConditions v-if="row.status === 'attended'" v-model="row.billing_context" :plan="row.billing_plan" @change="autoSave()" />
              <footer class="attendance-record-state">
                <div class="flex flex-wrap items-center gap-2 text-xs text-gray-600">
                  <span class="font-semibold">記録・連絡帳</span><ContactNoteStatus :state="row.contact_note_state" />
                  <span v-if="row.contact_note_home_entry">{{ row.contact_note_state?.home }}</span>
                  <span v-if="row.status === 'attended'">支援記録 {{ row.has_support_record ? '入力済み' : '未入力' }}</span>
                </div>
                <MenuDestination label="記録・連絡帳" :href="route('contact-notes.index', { date })" />
              </footer>
            </article>
          </div>

          <p v-if="timeClipboard.status.value" role="status" aria-live="polite" class="px-4 py-2 text-sm text-gray-600">{{ timeClipboard.status.value }}</p>
          <div class="p-4 border-t bg-gray-50">
            <DisclosurePanel id="attendance-time-copy-help" title="利用時間のコピー・貼り付け" class="mb-3">
              <p class="p-3 text-sm">⌘／Ctrl＋C・Vで操作できます。来所・退所の2列と、出席児童の表示順で複数行を貼り付けられます。Shift＋クリック・矢印キーで範囲選択。時刻は5分刻みで、不正な値がある場合は全体を変更しません。</p>
            </DisclosurePanel>
            <p v-if="saveStatus === 'saving'" class="mb-2 text-xs text-gray-600">保存中...</p>
            <p v-else-if="saveStatus === 'saved' && !dirty" class="mb-2 text-xs text-green-700">✓ 保存完了</p>
            <div v-else-if="saveStatus === 'error'" role="alert" id="attendance-error" tabindex="-1" class="mb-2 flex flex-wrap items-center gap-3 text-sm text-red-700">
              保存できませんでした。入力内容は画面に残っています。{{ saveError }}
              <button v-if="conflict" type="button" class="underline" @click="goToDate">最新の一覧を開く</button>
              <template v-else-if="failedRemoval">
                <button type="button" class="underline" @click="autoSave(failedRemoval)">削除を再試行</button>
                <button type="button" class="underline" @click="failedRemoval = null; saveStatus = ''; saveError = ''; if (dirty) autoSave()">削除をやめる</button>
              </template>
              <button v-else type="button" class="rounded-md border border-red-300 px-3 py-2 font-semibold" @click="autoSave()">再保存</button>
            </div>
            <DisclosurePanel id="attendance-add-child" v-model="showAddPanel" title="児童を追加">
              <p v-if="!availableToAdd.length" class="text-sm text-gray-600">追加できる児童はいません。</p>
              <div v-else class="flex flex-wrap items-center gap-3">
                <select aria-label="追加する児童" v-model="selectedChildId" class="max-w-full rounded-md border-gray-300 text-sm">
                  <option value="">追加する児童を選択...</option>
                  <option v-for="c in availableToAdd" :key="c.id" :value="c.id">{{ c.name }}（{{ c.grade ?? '学年未登録' }}）</option>
                </select>
                <button type="button" @click="addChild" :disabled="!selectedChildId || !!failedRemoval || conflict" class="rounded-md bg-primary-500 px-4 py-2 text-sm text-white disabled:opacity-40">追加</button>
              </div>
            </DisclosurePanel>
          </div>
        </div>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
