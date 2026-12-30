<script setup>
import { japanDate } from '@/lib/japanDate.mjs'
import {useBillingDraft} from '@/billing/useBillingDraft'
import DisclosurePanel from '@/Components/DisclosurePanel.vue'
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link, useForm } from '@inertiajs/vue3'
import FlashMessage from '@/Components/FlashMessage.vue'
import { ref, reactive, nextTick } from 'vue'
import { router } from '@inertiajs/vue3'

const props = defineProps({targetCase:Number,
  returns:      Object,
  children:     Array,
  stats:        Object,
  filters:      Object,
  statusLabels: Object,
  codePresets:  Object,
})

const fmt = (n) => Number(n ?? 0).toLocaleString()

const STATUS_COLOR = {
  returned:     'bg-red-100 text-red-700',
  resubmitting: 'bg-amber-100 text-amber-700',
  resubmitted:  'bg-blue-100 text-blue-700',
  resolved:     'bg-green-100 text-green-700',
}

// --- フィルタ ---
const filters = reactive({
  month:       props.filters.month       ?? '',
  status:      props.filters.status      ?? '',
  child_id:    props.filters.child_id    ?? '',
  return_code: props.filters.return_code ?? '',
})
const applyFilter = () => {
  router.get(route('billing.returns.index'), filters, { preserveState: true, replace: true })
}
const resetFilter = () => {
  filters.month = ''; filters.status = ''; filters.child_id = ''; filters.return_code = ''
  applyFilter()
}

// --- 新規登録 ---
const showForm = ref(false)
const form = reactive({
  year_month: '', child_id: '', return_code: '', return_reason: '',
  original_amount: 0, received_at: japanDate(),
  remarks: '',
})
const blankReturn={...form}
const mayDropNew=useBillingDraft(()=>showForm.value&&JSON.stringify(form)!==JSON.stringify(blankReturn))
function toggleNew(){
  if(!mayDropNew())return
  blankReturn.received_at = japanDate()
  Object.assign(form,blankReturn)
  showForm.value=!showForm.value
}
const applyPreset = (code) => {
  form.return_code = code
  if (code !== 'OTHER') form.return_reason = props.codePresets[code]
}
const submitReturn = () => {
  router.post(route('billing.returns.store'), form, {
    onSuccess: () => { showForm.value = false }
  })
}

// --- 編集 ---
const editing = ref(null)
const editForm = reactive({ return_code: '', return_reason: '', remarks: '', received_at: '' })
let originalReturn
const mayDropEdit=useBillingDraft(()=>editing.value&&JSON.stringify(editForm)!==originalReturn)
const startEdit = (ret) => {
  if(!mayDropEdit())return
  editing.value = ret.id
  editForm.return_code   = ret.return_code ?? ''
  editForm.return_reason = ret.return_reason ?? ''
  editForm.remarks       = ret.remarks ?? ''
  editForm.received_at   = ret.received_at ?? ''
  originalReturn=JSON.stringify(editForm)
}
const cancelEdit = () => { if(mayDropEdit())editing.value = null }
const saveEdit = (id) => {
  router.patch(route('billing.returns.update', id), editForm, {
    onSuccess: () => { editing.value = null }
  })
}

// --- CSVインポート ---
const showImport = ref(false)
const importFile = ref(null)
const importing = ref(false)
const importErrors = ref([])
const onFileChange = (e) => { importFile.value = e.target.files[0] || null }
const submitImport = () => {
  if (!importFile.value) { alert('CSVファイルを選択してください'); return }
  const fd = new FormData()
  fd.append('file', importFile.value)
  importing.value = true
  importErrors.value = []
  router.post(route('billing.returns.import'), fd, {
    forceFormData: true,
    onSuccess: (page) => {
      importErrors.value = page.props.flash?.import_errors ?? []
      importFile.value = null
    },
    onFinish: () => { importing.value = false },
  })
}

// Record the actual date from the external receipt.
const transitionDialog = ref(null)
const transitionTarget = ref(null)
const transitionForm = useForm({ action: '', date: '', expected_status: '' })

const mayClose=useBillingDraft(()=>transitionDialog.value?.open && transitionForm.isDirty,()=>transitionForm.processing)
function closeRecord(){
  if(mayClose())transitionDialog.value.close()
}
const transition = async (record, action, label) => {
  if (action === 'mark_resubmitted' || action === 'mark_resolved') {
    transitionTarget.value = record
    transitionForm.reset()
    transitionForm.clearErrors()
    transitionForm.action = action
    await nextTick()
    transitionDialog.value.showModal()
    return
  }
  if (!confirm(`「${label}」に遷移しますか？`)) return
  router.post(route('billing.returns.transition', record.id), { action, expected_status: action === 'revert' ? record.status : undefined })
}

const recordTransition = () => {
  transitionForm.transform(({ action, date }) => ({ action, date })).post(route('billing.returns.transition', transitionTarget.value.id), {
    preserveScroll: true,
    onSuccess: () => transitionDialog.value.close(),
  })
}
</script>

<template>
  <Head title="返戻管理" />
  <BreezeAuthenticatedLayout has-board-link>
    <template #header="{boardReturn}">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="font-semibold text-xl text-gray-800">返戻管理</h2>
        <div class="flex flex-wrap gap-2">
          <Link v-if="!boardReturn" :href="route('billing.workflow.index', props.filters.month ? { month: props.filters.month } : {})" class="rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-blue-800 hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-blue-700">請求ボードへ戻る</Link>
          <button @click="toggleNew" class="min-h-[44px] rounded-md bg-blue-800 px-4 py-2 text-sm text-white">
            {{ showForm ? '閉じる' : '＋ 返戻登録' }}
          </button>
        </div>
      </div>
    </template>

    <div class="py-8">
      <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
        <FlashMessage />

        <dl class="flex flex-wrap items-center gap-x-5 gap-y-2 text-sm tabular-nums text-slate-700 [&>div]:flex [&>div]:gap-2">
          <div><dt>未対応（返戻）</dt>
            <dd class="text-base font-semibold" :class="stats.returned ? 'text-red-800' : ''">{{ stats.returned }}</dd>
          </div>
          <div><dt>再請求準備中</dt>
            <dd class="text-base" :class="stats.resubmitting ? 'text-amber-900' : ''">{{ stats.resubmitting }}</dd>
          </div>
          <div><dt>再請求済</dt><dd class="text-base">{{ stats.resubmitted }}</dd></div>
          <div><dt>解決済</dt><dd class="text-base">{{ stats.resolved }}</dd></div>
          <div><dt>累計返戻額</dt><dd class="text-base">{{ fmt(stats.total_amount) }}<span class="text-sm">円</span></dd></div>
        </dl>

        <!-- フィルタ -->
        <div class="bg-white border border-gray-200 rounded-lg p-4 flex flex-wrap gap-3 items-end">
          <div>
            <label for="return-filters-month" class="block text-xs text-gray-500 mb-1">年月</label>
            <input id="return-filters-month" v-model="filters.month" type="month" class="border border-gray-300 rounded-md px-3 py-1.5 text-sm" />
          </div>
          <div>
            <label for="return-filters-status" class="block text-xs text-gray-500 mb-1">ステータス</label>
            <select id="return-filters-status" v-model="filters.status" class="border border-gray-300 rounded-md px-3 py-1.5 text-sm">
              <option value="">すべて</option>
              <option v-for="(l, k) in statusLabels" :key="k" :value="k">{{ l }}</option>
            </select>
          </div>
          <div>
            <label for="return-filters-child_id" class="block text-xs text-gray-500 mb-1">児童</label>
            <select id="return-filters-child_id" v-model="filters.child_id" class="border border-gray-300 rounded-md px-3 py-1.5 text-sm">
              <option value="">すべて</option>
              <option v-for="c in children" :key="c.id" :value="c.id">{{ c.name }}</option>
            </select>
          </div>
          <div>
            <label for="return-filters-return_code" class="block text-xs text-gray-500 mb-1">返戻コード</label>
            <select id="return-filters-return_code" v-model="filters.return_code" class="border border-gray-300 rounded-md px-3 py-1.5 text-sm">
              <option value="">すべて</option>
              <option v-for="(l, k) in codePresets" :key="k" :value="k">{{ k }} - {{ l }}</option>
            </select>
          </div>
          <button @click="applyFilter" class="px-4 py-1.5 text-sm bg-primary-500 text-white rounded-md hover:bg-primary-600">適用</button>
          <button @click="resetFilter" class="px-3 py-1.5 text-sm border border-gray-300 rounded-md hover:bg-gray-50">リセット</button>
        </div>

        <!-- CSVインポート -->
        <DisclosurePanel id="claim-return-import" v-model="showImport" title="国保連返戻CSV取込">
          <p class="text-xs text-gray-500 mb-3 leading-relaxed">
            1行目はヘッダ行。2行目以降に以下の6列（カンマ区切り）：<br>
            <code class="bg-gray-100 px-1">受給者証番号, サービス提供年月(YYYYMM or YYYY-MM), 返戻コード, 返戻理由, 費用額, 受領日(YYYY-MM-DD or YYYYMMDD)</code><br>
            ※ Shift_JIS / UTF-8 いずれも自動判定。同一児童・同月・同コードの重複はスキップ。
          </p>
          <div class="flex items-center gap-3">
            <input type="file" accept=".csv,.txt" @change="onFileChange" class="text-sm" />
            <button @click="submitImport" :disabled="importing || !importFile"
              class="px-4 py-1.5 text-sm bg-green-600 text-white rounded-md hover:bg-green-700 disabled:opacity-50">
              {{ importing ? '取込中...' : '取込実行' }}
            </button>
          </div>
          <div v-if="importErrors.length" class="mt-3 bg-red-50 border border-red-200 rounded-md p-3 max-h-48 overflow-y-auto">
            <div class="text-xs font-semibold text-red-700 mb-1">取込エラー ({{ importErrors.length }}件)</div>
            <ul class="text-xs text-red-700 space-y-0.5">
              <li v-for="(e, i) in importErrors" :key="i">• {{ e }}</li>
            </ul>
          </div>
        </DisclosurePanel>

        <!-- 返戻登録フォーム -->
        <div v-if="showForm" class="bg-white border border-gray-200 rounded-lg p-5">
          <h3 class="text-sm font-semibold text-gray-700 mb-3">返戻登録</h3>
          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label for="return-form-year_month" class="block text-xs text-gray-500 mb-1">対象年月</label>
              <input id="return-form-year_month" v-model="form.year_month" type="month" class="w-full border border-gray-300 rounded-md px-3 py-1.5 text-sm" />
            </div>
            <div>
              <label for="return-form-child_id" class="block text-xs text-gray-500 mb-1">児童</label>
              <select id="return-form-child_id" v-model="form.child_id" class="w-full border border-gray-300 rounded-md px-2 py-1.5 text-sm">
                <option value="">選択してください</option>
                <option v-for="c in children" :key="c.id" :value="c.id">{{ c.name }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs text-gray-500 mb-1">返戻コード</label>
              <select :value="form.return_code" @change="applyPreset($event.target.value)"
                class="w-full border border-gray-300 rounded-md px-2 py-1.5 text-sm">
                <option value="">選択してください</option>
                <option v-for="(l, k) in codePresets" :key="k" :value="k">{{ k }} - {{ l }}</option>
              </select>
            </div>
            <div>
              <label class="block text-xs text-gray-500 mb-1">元請求額</label>
              <input v-model.number="form.original_amount" type="number" class="w-full border border-gray-300 rounded-md px-3 py-1.5 text-sm" />
            </div>
            <div>
              <label for="return-form-received_at" class="block text-xs text-gray-500 mb-1">受領日</label>
              <input id="return-form-received_at" v-model="form.received_at" type="date" class="w-full border border-gray-300 rounded-md px-3 py-1.5 text-sm" />
            </div>
            <div class="sm:col-span-2">
              <label for="return-form-return_reason" class="block text-xs text-gray-500 mb-1">返戻理由</label>
              <textarea id="return-form-return_reason" v-model="form.return_reason" rows="2" class="w-full border border-gray-300 rounded-md px-3 py-1.5 text-sm"></textarea>
            </div>
            <div class="sm:col-span-2">
              <label for="return-form-remarks" class="block text-xs text-gray-500 mb-1">備考</label>
              <textarea id="return-form-remarks" v-model="form.remarks" rows="2" class="w-full border border-gray-300 rounded-md px-3 py-1.5 text-sm"></textarea>
            </div>
          </div>
          <div class="mt-4 flex justify-end">
            <button @click="submitReturn" class="px-6 py-2 text-sm bg-primary-500 text-white rounded-md hover:bg-primary-600">登録</button>
          </div>
        </div>

        <!-- 返戻一覧 -->
        <div class="bg-white border border-gray-200 rounded-lg overflow-hidden">
          <p v-if="targetCase" role="status" class="px-4 py-2 text-sm">同月の返戻 {{ returns.total }}件</p>
          <div v-if="returns.data.length === 0" class="py-12 text-center text-gray-400 text-sm">
            返戻データがありません
          </div>
          <div v-else class="workspace-table-scroll overflow-x-auto" tabindex="0" role="region" aria-label="横スクロールできる一覧"><table class="w-full text-sm">
            <thead class="bg-gray-50 text-gray-500 text-xs">
              <tr>
                <th class="px-3 py-2 text-left">児童</th>
                <th class="px-3 py-2 text-left">年月</th>
                <th class="px-3 py-2 text-left">コード</th>
                <th class="px-3 py-2 text-right">元請求額</th>
                <th class="px-3 py-2 text-left">ステータス</th>
                <th class="px-3 py-2 text-left">受領</th>
                <th class="px-3 py-2 text-left">再請求</th>
                <th class="px-3 py-2 text-left">解決</th>
                <th class="px-3 py-2 text-left">理由/備考</th>
                <th class="px-3 py-2 text-right">操作</th>
              </tr>
            </thead>
            <tbody class="divide-y">
              <template v-for="ret in returns.data" :key="ret.id">
                <tr tabindex="-1" :data-case="ret.id" :aria-current="targetCase===ret.id?'true':undefined" :id="!targetCase||targetCase===ret.id?'return-'+ret.id:undefined" class="hover:bg-gray-50">
                  <td class="px-3 py-2">
                    <div class="font-medium">{{ ret.child?.name }}</div>
                    <div v-if="ret.child?.name_kana" class="text-xs text-gray-400">{{ ret.child.name_kana }}</div>
                  </td>
                  <td class="px-3 py-2 text-xs">{{ ret.year_month }}</td>
                  <td class="px-3 py-2 text-xs font-mono">{{ ret.return_code ?? '—' }}</td>
                  <td class="px-3 py-2 text-right">{{ fmt(ret.original_amount) }}円</td>
                  <td class="px-3 py-2">
                    <span :class="['text-xs font-medium px-2 py-0.5 rounded-full', STATUS_COLOR[ret.status]]">
                      {{ statusLabels[ret.status] }}
                    </span>
                    <div v-if="ret.resubmission_date" class="mt-1 text-xs">再請求日 {{ret.resubmission_date}}</div>
                    <div v-if="ret.resolution_date" class="mt-1 text-xs">結果確認日 {{ret.resolution_date}}</div>
                  </td>
                  <td class="px-3 py-2 text-xs text-gray-500">{{ ret.received_at ?? '—' }}</td>
                  <td class="px-3 py-2 text-xs text-gray-500">{{ ret.resubmitted_at ?? '—' }}</td>
                  <td class="px-3 py-2 text-xs text-gray-500">{{ ret.resolved_at ?? '—' }}</td>
                  <td class="px-3 py-2 w-56 min-w-[12rem] whitespace-normal break-words text-sm text-gray-700">
                    <div>{{ ret.return_reason ?? '—' }}</div>
                    <Link v-if="ret.billing_detail?.id" :href="route('billing.details.show', ret.billing_detail.id)" class="text-blue-800 underline">元の請求明細を確認</Link>
                    <div v-if="ret.remarks" class="mt-1 text-gray-600">備考: {{ ret.remarks }}</div>
                  </td>
                  <td class="px-3 py-2 text-right whitespace-nowrap">
                    <button @click="startEdit(ret)" class="text-xs px-2 py-0.5 border border-gray-300 rounded-md hover:bg-gray-50 text-gray-600 mr-1">編集</button>
                    <button v-if="ret.status === 'returned'" @click="transition(ret, 'start_resubmit', '再請求準備中')"
                      class="rounded-md bg-blue-700 px-3 py-2 text-sm font-medium text-white hover:bg-blue-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">準備</button>
                    <button v-else-if="ret.status === 'resubmitting'" @click="transition(ret, 'mark_resubmitted', '再請求済')"
                      class="rounded-md bg-blue-700 px-3 py-2 text-sm font-medium text-white hover:bg-blue-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">再請求した日を記録</button>
                    <button v-else-if="ret.status === 'resubmitted'" @click="transition(ret, 'mark_resolved', '解決済')"
                      class="rounded-md bg-blue-700 px-3 py-2 text-sm font-medium text-white hover:bg-blue-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">結果を確認した日を記録</button>
                    <button v-if="['resubmitting','resubmitted','resolved'].includes(ret.status)"
                      @click="transition(ret, 'revert', '前の状態')"
                      class="text-xs px-2 py-0.5 border border-gray-300 rounded-md hover:bg-gray-50 text-gray-500 ml-1">↶</button>
                  </td>
                </tr>
                <tr v-if="editing === ret.id" class="bg-primary-50">
                  <td colspan="10" class="px-4 py-3">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                      <div>
                        <label class="block text-xs text-gray-500 mb-1">返戻コード</label>
                        <select v-model="editForm.return_code" class="w-full border border-gray-300 rounded-md px-2 py-1.5 text-sm">
                          <option value="">—</option>
                          <option v-for="(l, k) in codePresets" :key="k" :value="k">{{ k }} - {{ l }}</option>
                        </select>
                      </div>
                      <div>
                        <label class="block text-xs text-gray-500 mb-1">受領日</label>
                        <input v-model="editForm.received_at" type="date" class="w-full border border-gray-300 rounded-md px-2 py-1.5 text-sm" />
                      </div>
                      <div class="sm:col-span-2">
                        <label class="block text-xs text-gray-500 mb-1">返戻理由</label>
                        <textarea v-model="editForm.return_reason" rows="2" class="w-full border border-gray-300 rounded-md px-2 py-1.5 text-sm"></textarea>
                      </div>
                      <div class="sm:col-span-2">
                        <label class="block text-xs text-gray-500 mb-1">備考</label>
                        <textarea v-model="editForm.remarks" rows="2" class="w-full border border-gray-300 rounded-md px-2 py-1.5 text-sm"></textarea>
                      </div>
                    </div>
                    <div class="mt-3 flex justify-end gap-2">
                      <button @click="cancelEdit" class="px-4 py-1 text-xs border border-gray-300 rounded-md hover:bg-gray-50">取消</button>
                      <button @click="saveEdit(ret.id)" class="px-4 py-1 text-xs bg-primary-500 text-white rounded-md hover:bg-primary-600">保存</button>
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table></div>

          <div v-if="returns.last_page > 1" class="px-5 py-3 border-t flex gap-2 text-sm">
            <Link v-for="link in returns.links" :key="link.label" :href="link.url ?? '#'" v-html="link.label"
              :class="['px-3 py-1 border rounded-md', link.active ? 'bg-primary-500 text-white border-primary-500' : 'border-gray-300 text-gray-600 hover:bg-gray-50', !link.url ? 'opacity-40 pointer-events-none' : '']" />
          </div>
        </div>
      </div>
    </div>
    <dialog ref="transitionDialog" aria-labelledby="return-record-title" class="m-auto w-full max-w-md rounded-lg p-5 backdrop:bg-black/40" @cancel.prevent="closeRecord">
      <form v-if="transitionTarget" class="space-y-4" @submit.prevent="recordTransition">
        <h2 id="return-record-title" class="font-semibold">{{ transitionForm.action === 'mark_resubmitted' ? '再請求を記録' : '解決を記録' }}</h2>
        <p>{{transitionTarget.child?.name}} ／ {{transitionTarget.year_month}}</p>
        <p class="text-sm">{{transitionForm.action === 'mark_resubmitted' ? '再請求日は送信控えと照合します。' : '審査結果で対応完了日を確認します。'}}</p>
        <label class="block">{{transitionForm.action === 'mark_resubmitted' ? '実際の再請求日' : '結果を確認した日'}}
          <input v-model="transitionForm.date" type="date" required class="mt-1 block w-full rounded border-gray-300" />
        </label>
        <p v-if="transitionForm.errors.date || transitionForm.errors.action" role="alert" class="text-sm text-red-700">{{transitionForm.errors.date || transitionForm.errors.action}}</p>
        <div class="flex justify-end gap-4">
          <button type="button" :disabled="transitionForm.processing" @click="closeRecord">戻る</button>
          <button type="submit" :disabled="transitionForm.processing" class="rounded bg-blue-700 px-4 py-2 text-white">この1件を記録</button>
        </div>
      </form>
    </dialog>
  </BreezeAuthenticatedLayout>
</template>

<style scoped>
tr[data-case]{scroll-margin-block:10rem 5rem}
tr[aria-current=true]{background:var(--bill-soft);box-shadow:inset 4px 0 var(--bill-action)}
tr[aria-current=true] td:first-child::before{content:'選択中';display:block;font-weight:600;color:var(--bill-action)}
</style>
