<script setup>
import { computed, ref } from 'vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import Authenticated from '@/Layouts/Authenticated.vue'
const props=defineProps({stages:Object})
const query=new URL(usePage().url,'https://local.invalid').searchParams
const month=/^\d{4}-(0[1-9]|1[0-2])$/.test(query.get('month')) ? query.get('month') : undefined
const fromPractice=query.get('from')==='practice'
const current=ref(Object.keys(props.stages).includes(query.get('stage')) ? query.get('stage') : 'actual')
const billing=computed(()=>Object.keys(props.stages).length>0)
const section=ref(billing.value&&(fromPractice||query.has('stage'))?'billing':'daily')
const daily=[
 ['今日の業務','dashboard','日付を選び、当日の予定と未記録の児童を確認します。'],
 ['日別の出欠・利用実績','usage-records.index','児童ごとに出欠、実際の来所・退所時刻、送迎の完了を入力し、「保存完了」を確認します。'],
 ['欠席連絡・相談記録','absences.index','欠席の連絡を受けたら、対象日と児童を選び、連絡内容や対応を記録します。'],
 ['送迎一覧','transport.index','日付と迎え・送りを確認し、予定と実際の送迎を照合します。'],
 ['記録・連絡帳','contact-notes.index','家庭からの連絡を読み、支援記録と保護者向けの本文を記入します。宛先と本文を確認し、「保護者に公開」を押します。'],
 ...(billing.value ? [['学校日・休業日設定','school-calendar.index','「今日の業務」→「管理者・児発管の確認事項」から開きます。点線は未登録です。「請求対象日の未登録」を開き、学校日か休業日を選んで「変更をまとめて保存」を押します。']] : []),
 ['シフト','shifts.index','対象の月を選び、勤務日と時間を確認します。'],
]
const tips={
 actual:['利用月を選び、来所・退所、保護者確認の未入力を確認します。「詳細」で日別の原簿と照合し、「実績を締める」を押します。','来所・退所の○は全出席日で記録済み、×は未入力・要修正、—は対象なし・出欠登録前。未登録の日は実績登録日数欄で別に確認します。月遅れにする場合は、児童の「詳細」→「例外」で保留理由を記録します。'],
 calculation:['「請求を計算する」を押し、明細の利用日数・加算・減算を確認します。','実績を修正した場合は再計算し、修正した日と金額を見直します。'],
 cap:['対象世帯があるときは「世帯を確認する」で、きょうだい、管理先、負担額を照合します。','回答待ちの児童を今回の提出から外すときは、工程4で対象外の氏名と保留理由を確認します。'],
 submission:['総合チェックと対象者を確認し、「確定して提出データを作る」から「確定してZIPを作る」を押します。','確定すると金額と実績が固定されます。ZIPをダウンロードし、外部の受付システムで送信します。送信控えを確認してから「送信したことを記録する」を押します。'],
 acceptance:['児童の「結果を照合」を開き、受付通知の日付と判定を1名ずつ記録します。','2名をまとめて送信しても受付結果は児童別です。1/2なら残る1名の行を開きます。'],
 guardian_invoice:['「請求書を作る」を押し、児童別にPDFと負担額を確認します。','保護者へ実際に渡した分だけを選び、「請求書の配布を記録する」で配布日を記録します。'],
 guardian_payment:['「保護者の入金を照合」を開き、累計入金額と入金日を入力して「入金を記録」を押します。','分割入金なら、前回400円と今回600円で累計1,000円です。'],
 grant:['「国保連の入金を照合」から「児童分の入金を確認して記録」を開き、支払通知と入金日・児童別の金額を照合します。','請求額と異なるときは、差額の理由も入力します。保護者の入金とは別に記録します。'],
 proxy:['「通知書を確認・配布」でPDFの代理受領額を確認し、保護者へ渡します。','「代理受領通知の配布を記録する」で交付日を記録します。交付済の人数と保留中の児童を確認します。'],
}
</script>
<template>
 <Head title="操作マニュアル"/>
 <Authenticated>
  <article class="manual">
   <h1>操作マニュアル</h1>
   <nav v-if="billing" aria-label="マニュアルの目次">
    <button v-for="(name,key) in {daily:'日々の業務',billing:'月ごとの請求'}" :key="key" :aria-pressed="section===key" @click="section=key">{{name}}</button>
   </nav>
   <template v-if="section==='daily'">
    <section v-for="[name,path,text] in daily" :key="path">
     <h2><Link :href="route(path, path==='school-calendar.index' ? {month} : {})">{{name}} ›</Link></h2><p>{{text}}</p>
    </section>
   </template>
   <template v-else>
    <div class="intro">
     <p>利用月を選んでから作業を始めます。</p>
     <Link :href="route('billing.experience',{month,resume_stage:current})">{{fromPractice?'練習一覧へ戻る':'練習モードを開く'}} ›</Link>
    </div>
    <section v-for="(name,key,i) in stages" :key="key" :class="{active:current===key}">
     <h2><button :aria-expanded="current===key" :aria-controls="'tip-'+key" @click="current=current===key?'':key">
      <span>{{i+1}}</span>{{name}}<b aria-hidden="true">{{current===key?'−':'＋'}}</b>
     </button></h2>
     <div v-show="current===key" :id="'tip-'+key" class="tip">
      <p v-for="line in tips[key]" :key="line">{{line}}</p>
      <Link :href="route('billing.workflow.index',{month,resume_stage:key})">請求ボードでこの工程を開く ›</Link>
     </div>
    </section>
    <p class="foot">練習は架空データです。「請求ボードで1か月を練習」から始められます。実際の送信や配布は行いません。</p>
   </template>
  </article>
 </Authenticated>
</template>
<style scoped>
.manual{max-width:49rem;margin:auto;padding:clamp(.9rem,3vw,2rem);line-height:1.7;color:#203d36}
h1{font-size:1.45rem;font-weight:700;margin-bottom:1rem}
nav,.intro{display:flex;flex-wrap:wrap;gap:.5rem 1rem;align-items:center}
nav{border-bottom:1px solid #c7dace}
button,a{min-height:44px;display:inline-flex;align-items:center;color:#086344}
nav button{padding:.4rem .6rem;border-bottom:3px solid transparent}
nav button[aria-pressed=true]{font-weight:700;border-color:currentColor}
.intro{justify-content:space-between;padding:.6rem 0;font-size:.9rem}
a{text-decoration:underline;text-underline-offset:4px}
section{background:white;border-bottom:1px solid #dbe7e0;padding:.4rem 1rem}
h2{font-weight:600}
h2 button{width:100%;gap:.8rem;text-align:left}
h2 button span{display:grid;place-items:center;background:#eaf4ed;border-radius:50%;width:1.7rem;height:1.7rem}
b{margin-left:auto}
.active{box-shadow:inset 3px 0 #126149;background:#f6fcf8}
.active span{background:#126149;color:white}
p{font-size:.94rem;color:#3d514d}
section p{margin-bottom:.6rem}
.tip{padding:.4rem 0 .5rem;max-width:42rem}
.foot{margin-top:1rem}
</style>
