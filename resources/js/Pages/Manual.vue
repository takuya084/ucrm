<script setup>
import { computed, reactive, ref } from 'vue'
import { Head, Link, usePage, useRemember } from '@inertiajs/vue3'
import Authenticated from '@/Layouts/Authenticated.vue'
import { manualGroups } from '@/manual/topics.mjs'

const props = defineProps({ stages: Object })
const page = usePage()
const query = new URL(page.url, 'https://local.invalid').searchParams
const month = /^\d{4}-(0[1-9]|1[0-2])$/.test(query.get('month')) ? query.get('month') : undefined
const fromPractice = query.get('from') === 'practice'
const groups = manualGroups(props.stages, page.props.auth.staff_role)
const topics = groups.flatMap(group => group.items)
const initial = topics.find(item => item.number && item.key === query.get('stage'))
  ?? topics.find(item => fromPractice && item.key === 'practice')
  ?? topics[0]
const state = useRemember(reactive({ key: initial.key, search: '' }), 'Manual')
const selected = computed(() => topics.find(item => item.key === state.key) ?? initial)
const group = computed(() => groups.find(g => g.items.includes(selected.value)))
const normalize = s => s.normalize('NFKC').toLowerCase()
const terms = computed(() => normalize(state.search).split(/\s+/).filter(Boolean))
const items = computed(() => {
  if (!terms.value.length) return group.value.items
  return topics.filter(item => {
    const text = normalize([item.title, item.menu, ...item.steps, item.result, item.note].join(' '))
    return terms.value.every(term => text.includes(term))
  })
})
const topic = computed(() => items.value.includes(selected.value) ? selected.value : items.value[0])
const search = ref(null)

function clearSearch() {
  if (topic.value) state.key = topic.value.key
  state.search = ''
  search.value.focus()
}

function destination(item) {
  if (item.route === 'billing.workflow.index') {
    const stage = item.number ? item.key : item.key === 'refund' ? 'guardian_payment' : 'actual'
    return route(item.route, { month, resume_stage: stage })
  }
  if (item.key === 'practice') return route(item.route, { month, resume_stage: initial.number ? initial.key : 'actual' })
  return route(item.route, item.key === 'calendar' || item.route.startsWith('billing.') ? { month } : {})
}
</script>

<template>
  <Head title="操作マニュアル" />
  <Authenticated>
    <article class="manual">
      <header>
        <h1>操作マニュアル</h1>
        <div class="search" role="search">
          <input ref="search" v-model="state.search" type="search" aria-label="手順を検索"
            placeholder="手順を検索（例：欠席、入金）" />
          <button v-if="state.search" @click="clearSearch">解除</button>
        </div>
      </header>

      <nav aria-label="マニュアルの目次">
        <button v-for="g in groups" :key="g.title" :aria-pressed="!terms.length && g === group"
          @click="state.search = ''; state.key = g.items[0].key">{{ g.title }}</button>
      </nav>
      <p v-if="terms.length" role="status" class="results">
        {{ items.length ? items.length + '件の手順' : '該当する手順がありません。別の言葉で検索してください。' }}
      </p>

      <div v-if="topic" class="reader">
        <nav aria-label="操作を選ぶ" class="topics">
          <button v-for="item in items" :key="item.key" :aria-current="item === topic ? 'true' : undefined"
            @click="state.key = item.key">
            <span v-if="item.number">{{ item.number }}</span>{{ item.title }}
          </button>
        </nav>
        <select class="picker" aria-label="操作を選ぶ" :value="topic.key" @change="state.key = $event.target.value">
          <option v-for="item in items" :key="item.key" :value="item.key">
            {{ item.number ? item.number + '. ' : '' }}{{ item.title }}
          </option>
        </select>
        <section class="active" aria-labelledby="manual-topic">
          <h2 id="manual-topic" aria-live="polite">{{ topic.number ? topic.number + '. ' : '' }}{{ topic.title }}</h2>
          <p class="path">{{ topic.menu }}</p>
          <ol>
            <li v-for="step in topic.steps" :key="step">{{ step }}</li>
          </ol>
          <div class="check">
            <h3>完了の確認</h3>
            <p>{{ topic.result }}</p>
          </div>
          <p v-if="topic.note" class="note">{{ topic.note }}</p>
          <Link :href="destination(topic)">
            {{ topic.number ? '請求ボードでこの工程を開く' : topic.key === 'practice' ? '練習モードを開く' : '操作画面を開く' }}
            <span aria-hidden="true"> →</span>
          </Link>
        </section>
      </div>
      <Link v-if="topic?.number" :href="route('billing.experience', { month, resume_stage: topic.key })">
        {{ fromPractice ? '練習一覧へ戻る' : '練習モードを開く' }}
      </Link>
    </article>
  </Authenticated>
</template>

<style scoped>
.manual {max-width:68rem;margin:auto;padding:clamp(.9rem,3vw,2rem);line-height:1.75;color:#203d36;overflow-wrap:anywhere}
header,.search,nav {display:flex;align-items:center;gap:.5rem}
header {justify-content:space-between;flex-wrap:wrap;margin-bottom:1rem}
h1,h2,h3 {font-weight:700;line-height:1.45}
h1 {font-size:1.5rem}
h2 {font-size:1.25rem}
.search {max-width:100%;width:21rem}
input,select {min-width:0;width:100%;min-height:44px;border:1px solid #97b2a5;border-radius:.65rem;font-size:1rem}
input {flex:1}
button,a {min-height:44px;text-align:left;color:#085d42}
a {display:inline-flex;align-items:center;gap:.35rem;text-decoration:underline;text-underline-offset:4px;margin-top:.6rem}
article>nav {border-bottom:1px solid #c7dace;flex-wrap:wrap;gap:0}
article>nav button {padding:.4rem .65rem;border-bottom:3px solid transparent}
button[aria-pressed=true] {font-weight:700;border-color:currentColor}
.results,.path,.note {font-size:.94rem;color:#425e54;margin-top:.7rem}
.reader {display:grid;grid-template-columns:minmax(12rem,28%) minmax(0,1fr);align-items:start;gap:1.5rem;margin-top:1rem}
.topics {flex-direction:column;align-items:stretch;gap:.2rem}
.topics button {display:flex;align-items:center;gap:.55rem;padding:.55rem .75rem;border-radius:.6rem;line-height:1.5}
.topics span {font-variant-numeric:tabular-nums}
button:hover {background:#f0f7f3}
button[aria-current=true] {font-weight:700;background:#dff2e7;color:#104d39}
.picker {display:none;text-overflow:ellipsis}
section {background:white;border:1px solid #dbe7e0;border-radius:1rem;padding:clamp(1rem,3vw,2rem)}
.path {margin-top:.35rem}
ol {list-style:decimal;padding-left:1.6rem;margin:1.2rem 0}
li {padding-left:.35rem}
li+li {margin-top:.85rem}
li::marker,h3 {color:#106042;font-weight:700}
.check {padding:.9rem 1rem;border-left:3px solid #19734f;background:#eff8f3;border-radius:0 .65rem .65rem 0}
h3 {margin-bottom:.25rem}
@media(max-width:760px) {
  .reader {grid-template-columns:minmax(0,1fr);gap:.75rem}
  .picker {display:block}
  .topics {display:none}
  .search {width:100%}
  article>nav button {font-size:.94rem;padding:.35rem .5rem}
}
@media print {
  .manual header .search,.manual nav,.picker,a {display:none}
  .reader {display:block}
  section {padding:0;border:0}
  li,.check {break-inside:avoid}
}
</style>
