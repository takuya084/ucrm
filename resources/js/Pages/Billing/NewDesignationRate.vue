<script setup>
import { useForm } from '@inertiajs/vue3'

const props = defineProps({
  office: Object, childRate: Object, options: Object, month: String, serviceType: String, child: Number,
  editable: Boolean, childEditable: Boolean, history: Object,
})
const officeForm = useForm({
  revision: props.office.revision, designated_on: props.office.fact?.designated_on ?? props.office.configured_date ?? '',
  opened_on: props.office.fact?.opened_on ?? '', exception: props.office.fact?.exception ?? '',
  reference: props.office.fact?.reference ?? '', reason: props.office.fact?.reason ?? '',
})
const childForm = useForm({
  basis: props.childRate?.basis, revision: props.childRate?.revision,
  exception: props.childRate?.fact?.exception ?? '', claim_code: props.childRate?.fact?.claim_code ?? '',
  reference: props.childRate?.fact?.reference ?? '',
  reason: props.childRate?.fact?.reason ?? '',
})
const common = () => ({month: props.month, service_type: props.serviceType, child_id: props.child})
const saveOffice = () => officeForm.transform(values => ({...values, ...common()}))
  .post(route('billing.reductions.new-designation-office'), {preserveScroll: true})
const saveChild = () => childForm.transform(values => ({...values, ...common(), claim_code: values.exception === 'none' ? null : values.claim_code}))
  .post(route('billing.reductions.new-designation-rate'), {preserveScroll: true})
const input = 'mt-1 block w-full rounded border-slate-300 text-sm'
const button = 'rounded bg-blue-800 px-4 py-2 text-sm font-medium text-white disabled:opacity-50'
</script>

<template>
  <section id="new-designation-rate" class="scroll-mt-24 space-y-3 rounded-lg border bg-white p-4 text-sm" aria-labelledby="new-designation-title">
    <h2 id="new-designation-title" class="font-semibold">新規指定事業所の応急的な報酬単価</h2>
    <p v-if="office.state === 'unverified'">判定不能。指定通知と国保連の事業所台帳から、このサービスの指定日と事業開始日を確認してください。</p>
    <p v-else-if="office.state === 'excluded'">事業所の指定・開始日または配慮措置により、特例の対象外です。</p>
    <p v-else>新規指定の要件に該当します。児童ごとに対象月の配慮措置を確認してください。</p>
    <p v-if="office.configured_date && office.state === 'excluded'">事業所設定の指定年月日 {{ office.configured_date }}</p>
    <p v-if="office.fact">指定日 {{ office.fact.designated_on }} ／ 事業開始日 {{ office.fact.opened_on }} ／ {{ options.office[office.fact.exception] }}</p>
    <p v-if="office.fact">参照資料 {{ office.fact.reference }} ／ {{ office.fact.reviewer }} {{ office.fact.recorded_at }}</p>
    <details v-if="editable" :open="office.state === 'unverified'" class="rounded border p-3">
      <summary class="cursor-pointer font-medium">事業所台帳と配慮措置を記録</summary>
      <form class="mt-2 grid gap-3 sm:grid-cols-2" @submit.prevent="saveOffice">
        <label>指定年月日<input v-model="officeForm.designated_on" type="date" required :class="input" /></label>
        <label>事業開始年月日<input v-model="officeForm.opened_on" type="date" required :class="input" /></label>
        <div>
          <label for="designation-office-exception">事業所単位の配慮措置</label>
          <select id="designation-office-exception" v-model="officeForm.exception" required :class="input">
            <option value="" disabled>選択してください</option><option v-for="(label, key) in options.office" :key="key" :value="key">{{ label }}</option>
          </select>
        </div>
        <label>参照資料（指定通知・台帳・指定権者の確認等）<input v-model="officeForm.reference" required minlength="5" maxlength="500" :class="input" /></label>
        <label class="sm:col-span-2">適用の根拠<textarea v-model="officeForm.reason" required minlength="12" maxlength="1000" rows="2" :class="input" /></label>
        <ul v-if="officeForm.hasErrors" role="alert" class="text-red-800 sm:col-span-2"><li v-for="error in officeForm.errors" :key="error">{{ error }}</li></ul>
        <button :class="[button, 'justify-self-start']" :disabled="officeForm.processing">事業所の確認を記録</button>
      </form>
    </details>
    <template v-if="office.state === 'candidate'">
      <p v-if="!childRate?.basis">児童の配慮措置を確認するには、請求を下書き計算してから対象児童を選んでください。</p>
      <template v-else>
        <p v-if="childRate.state === 'child_unverified'">判定不能。当月に算定した医療的ケアの基本報酬や対象の加算を確認してください。</p>
        <p v-else-if="childRate.state === 'applies'">この児童に特例を適用します。下の「月単位減算」で明細に記載する単位数を確認してください。</p>
        <p v-else>この児童は当月の配慮措置により対象外です。</p>
        <p v-if="childRate.fact">{{ options.child[childRate.fact.exception] }} ／ {{ childRate.fact.reference }} ／ {{ childRate.fact.reviewer }} {{ childRate.fact.recorded_at }}</p>
        <details v-if="childEditable" :open="childRate.state === 'child_unverified'" class="rounded border p-3">
          <summary class="cursor-pointer font-medium">児童単位の配慮措置を記録</summary>
          <form class="mt-2 space-y-2" @submit.prevent="saveChild">
            <div>
              <label for="designation-child-exception">当月に算定した配慮対象の報酬・加算</label>
              <select id="designation-child-exception" v-model="childForm.exception" required :class="input">
                <option value="" disabled>選択してください</option><option v-for="(label, key) in options.child" :key="key" :value="key">{{ label }}</option>
              </select>
            </div>
            <template v-if="childForm.exception && childForm.exception !== 'none'">
              <label class="block">当月の明細にある対象サービスコード
                <input v-model="childForm.claim_code" list="designation-eligible-codes" required pattern="[A-Z0-9]{6}" maxlength="6" :class="input" />
              </label>
              <datalist id="designation-eligible-codes">
                <option v-for="code in childRate.eligible_codes?.[childForm.exception] ?? []" :key="code" :value="code" />
              </datalist>
              <p v-if="!childRate.eligible_codes?.[childForm.exception]?.length">当月の明細に該当するサービスコードがありません。報酬・加算の算定内容を確認してください。</p>
            </template>
            <label class="block">参照資料（当月の算定記録等）<input v-model="childForm.reference" required minlength="5" maxlength="500" :class="input" /></label>
            <label class="block">適用の根拠<textarea v-model="childForm.reason" required minlength="12" maxlength="1000" rows="2" :class="input" /></label>
            <ul v-if="childForm.hasErrors" role="alert" class="text-red-800"><li v-for="error in childForm.errors" :key="error">{{ error }}</li></ul>
            <button :class="button" :disabled="childForm.processing">児童の確認を記録</button>
          </form>
        </details>
      </template>
    </template>
    <template v-for="kind in ['office', 'child']" :key="kind">
      <details v-if="history?.[kind]?.length" class="rounded border p-3">
        <summary class="cursor-pointer font-medium">{{ kind === 'office' ? '事業所' : '児童' }}の確認履歴（直近20件）</summary>
        <ol class="mt-2 divide-y">
          <li v-for="entry in history[kind]" :key="entry.id" class="space-y-1 py-2">
            <p>{{ entry.month }} ／ {{ options[kind][entry.fact.exception] }} ／ {{ entry.fact.recorded_at ?? '記録日時なし' }} ／ {{ entry.fact.reviewer ?? '確認者情報なし' }}</p>
            <p v-if="kind === 'office'">指定年月日 {{ entry.fact.designated_on }} ／ 事業開始年月日 {{ entry.fact.opened_on }}</p>
            <p v-if="entry.fact.claim_code">請求コード {{ entry.fact.claim_code }}</p>
            <p class="whitespace-pre-wrap">参照資料 {{ entry.fact.reference }}</p>
            <p class="whitespace-pre-wrap">判断根拠 {{ entry.fact.reason }}</p>
          </li>
        </ol>
      </details>
    </template>
  </section>
</template>
