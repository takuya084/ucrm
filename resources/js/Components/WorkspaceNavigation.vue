<script setup>
import { computed } from 'vue'
import { Link, usePage } from '@inertiajs/vue3'
import { workspaceNavigationState } from './workspace-navigation-state.mjs'
import TaskArt from './TaskArt.vue'
const icons = { 'ホーム':'home', '日々の業務':'visit', '児発管・管理者業務':'team', '請求・会計':'bill', '事業所運営':'office', '設定':'settings' }
const emit = defineEmits(['navigate'])
const page = usePage()
const role = computed(() => page.props.auth.staff_role)
const day = computed(() => page.props.date ?? page.props.recordDate ?? page.props.todayStats?.date)
const calendarMonth = computed(() => page.props.board?.month ?? day.value?.slice(0, 7)
  ?? (page.component === 'SchoolCalendar/Index' ? page.props.month : undefined))
const item = (label, name, patterns, roles, params = {}) => ({ label, name, patterns, roles, params })
const groups = computed(() => [
  { label: 'ホーム', items: [item('今日の業務', 'dashboard', ['dashboard'])] },
  { label: '日々の業務', items: [
    item('日別の出欠・利用実績', 'usage-records.index', ['usage-records.*']),
    item('欠席連絡・相談記録', 'absences.index', ['absences.*']),
    item('送迎一覧', 'transport.index', ['transport.*']),
    item('療育予定・年間行事', 'daily-activities.index', ['daily-activities.*'], ['admin','leader']),
    item('記録・連絡帳', 'contact-notes.index', ['contact-notes.*', 'support-records.*']),
    item('療育の実施状況', 'program-progress.index', ['program-progress.*']),
    item('空き枠調整', 'vacancy-adjustment.index', ['vacancy-adjustment.*']),
  ] },
  { label: '児発管・管理者業務', items: [
    item('学校日・休業日設定', 'school-calendar.index', ['school-calendar.*'], ['admin','leader']),
    item('児童情報', 'children.index', ['children.*', 'assessments.*', 'support-plans.*', 'monitoring-records.*']),
  ] },
  { label: '請求・会計', items: [
    // 月次の請求作業は「請求ボード」を入口に一本化。明細・実績記録票・上限管理・利用者請求は各ステップから開く
    item('請求ボード', 'billing.workflow.index', ['billing.workflow.*', 'billing.index', 'billing.show', 'billing.details.*', 'billing.daily-records.*', 'billing.cap-management.*', 'billing.invoices.*', 'billing.guardian-print.*', 'billing.board.*', 'billing.experience*', 'billing.professional-support.*', 'billing.extension-support.*', 'billing.reductions.*', 'billing.interoffice-review.*', 'billing.reservation-review.*'], ['admin','leader']),
    item('返戻管理', 'billing.returns.index', ['billing.returns.*'], ['admin','leader']),
    item('過誤申立', 'billing.error-claims.index', ['billing.error-claims.*'], ['admin','leader']),
    item('経費管理', 'billing.expenses.index', ['billing.expenses.*'], ['admin','leader']),
  ] },
  { label: '事業所運営', items: [
    item('シフト', 'shifts.index', ['shifts.*', 'shift-labels.*']),
    item('職員管理', 'staff.index', ['staff.*'], ['admin']),
    item('運営記録', 'operation-records.index', ['operation-records.*'], ['admin','leader']),
    item('問い合わせ', 'inquiries.index', ['inquiries.*']),
  ] },
  { label: '設定', items: [
    item('事業所設定', 'facility.edit', ['facility.*'], ['admin']),
    item('学校', 'schools.index', ['schools.*'], ['admin','leader']),
    item('他社事業所', 'external-facilities.index', ['external-facilities.*'], ['admin','leader']),
    item('療育プログラム', 'programs.index', ['programs.*']),
    item('加算・減算設定', 'billing.settings.service-codes', ['billing.settings.*'], ['admin','leader']),
    item('マニュアル', 'manual', ['manual']),
  ] },
].map(g => ({ ...g, items: g.items.filter(i => !i.roles || i.roles.includes(role.value)) })).filter(g => g.items.length))
const params = i => ({ ...(i.name.startsWith('billing.') && page.props.billingMonth ? {month:page.props.billingMonth}:{}), ...(i.name === 'school-calendar.index' && calendarMonth.value ? { month: calendarMonth.value } : {}), ...(['dashboard','usage-records.index','absences.index','contact-notes.index','program-progress.index','transport.index','daily-activities.index'].includes(i.name) && day.value ? { date: day.value } : {}), ...i.params })
const active = i => {
  return i.patterns.some(p => route().current(p))
}
const navigation = computed(() => workspaceNavigationState(
  [page.props.auth.facility?.id ?? null, page.props.auth.user.id, role.value],
  Object.fromEntries(groups.value.map(group => [group.label,
    ['ホーム','日々の業務'].includes(group.label) || group.items.some(active)])),
))
</script>

<template>
  <nav aria-label="業務メニュー" class="hug-nav space-y-5 px-3 py-5">
    <details v-for="group in groups" :key="group.label" :open="navigation.open[group.label]" :aria-label="group.label"
      @toggle="navigation.setOpen(group.label, $event.target.open)">
      <summary class="workspace-nav-heading cursor-pointer"><TaskArt :kind="icons[group.label]" />{{ group.label }}</summary>
      <Link v-for="entry in group.items" :key="entry.label" :href="route(entry.name, params(entry))"
        :aria-current="active(entry) ? 'page' : undefined" @click="emit('navigate')"
        :class="['block rounded-lg px-3 py-2.5 text-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary-600', active(entry) ? 'bg-primary-50 text-primary-800 font-bold border-l-4 border-primary-500' : 'text-gray-700 hover:bg-gray-100']">
        {{ entry.label }}
      </Link>
    </details>
  </nav>
</template>
