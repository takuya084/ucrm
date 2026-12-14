<script setup>
import {computed,inject} from 'vue'
import {Link,usePage} from '@inertiajs/vue3'
const props=defineProps({context:Object})
const page=usePage()
const sheet=inject('billingSheet',null)
const key=computed(()=>page.component.replace(/^Billing\//,''))
const titles={
 'Board/Index':'請求ボード','Board/InvoiceCorrection':'入金後訂正','Board/Preflight':'請求前の総合チェック',
 'Board/PaymentReview':'入金履歴','CapManagement/Index':'上限管理','CapManagement/Show':'上限管理の明細',
 'DailyRecords/Index':'月別の利用実績・請求確認','Detail/Show':'明細','Detail/Edit':'明細の編集',
 'ErrorClaims/Index':'過誤申立','ErrorClaims/Create':'過誤申立の作成','Expenses/Index':'経費管理',
 'Experience/Index':'請求業務のチュートリアル',ExtensionSupport:'延長支援','GuardianPrint/Index':'保護者向け帳票',
 Index:'月次請求',InterofficeReview:'他事業所との照合','Invoices/Index':'利用者請求','Invoices/Show':'保護者の請求書',
 ProfessionalSupport:'専門的支援実施加算',ReductionReview:'減算の確認',ReservationAttendanceReview:'予約と実績の照合',
 'Returns/Index':'返戻管理','Settings/Rules':'請求ルール','Settings/ServiceCodes':'加算・減算設定',Show:'月次請求の詳細',
 'Workflow/Index':'請求の流れ','Children/Edit':'児童情報の編集','Children/Show':'児童情報',
 'Children/Certificate/Edit':'受給者証の編集','Children/Certificate/Create':'受給者証の登録',
 'UsageRecords/Index':'日別の出欠・利用実績','Facility/Edit':'事業所設定','Shifts/Index':'シフト'
}
const root=computed(()=>key.value.startsWith('Settings/')?'設定':key.value.startsWith('Children/')?'児発管・管理者業務':key.value.startsWith('UsageRecords/')?'日々の業務':key.value.startsWith('Facility/')?'設定':key.value.startsWith('Shifts/')?'事業所運営':'請求・会計')
const month=computed(()=>props.context?.month||page.props.board?.month||page.props.billingMonth)
</script>
<template>
 <nav v-if="page.component.startsWith('Billing/')||context" aria-label="パンくず" class="flex flex-wrap items-center gap-x-2 border-b bg-white px-4 py-2 text-xs text-slate-600 sm:px-6">
  <Link :href="route('dashboard')" class="underline">ホーム</Link>
  <span>／ {{root}}</span>
  <span v-if="key!=='Board/Index' && !key.startsWith('Expenses/') && !key.startsWith('Settings/') && ['admin','leader'].includes(page.props.auth.staff_role)">
   ／ <Link class="text-blue-900 underline" :href="route('billing.workflow.index',{month,child_id:context?.focus||undefined})">請求ボード {{month}}<template v-if="context?.stageTitle"> ／ {{context.stageTitle}}</template></Link>
  </span>
  <span>／</span><template v-if="sheet">
    <button v-if="sheet.child" type="button" class="min-h-[44px] text-blue-900 underline" @click="sheet.back">請求ボード {{month}} ／ {{sheet.stage}}</button>
    <span v-else aria-current="page">請求ボード {{month}} ／ {{sheet.stage}}</span>
    <span v-if="sheet.child" aria-current="page"> ／ {{sheet.child}} {{sheet.date}}</span>
  </template><span v-else aria-current="page"  class="font-semibold text-slate-900">{{titles[key]||'確認画面'}}</span>
 </nav>
</template>
