<script setup>
import SchoolDino from '@/Components/SchoolDino.vue'
import DisclosurePanel from '@/Components/DisclosurePanel.vue'
import BreezeAuthenticatedLayout from '@/Layouts/Authenticated.vue'
import { Head, Link, usePage } from '@inertiajs/vue3'
import FlashMessage from '@/Components/FlashMessage.vue'
import Pagination from '@/Components/Pagination.vue'
import { ref, computed } from 'vue'
import { router } from '@inertiajs/vue3'

const props = defineProps({
  children: Object,
  filters: Object,
})

const page = usePage()
const section = computed(() => { const value = new URL(page.url, 'http://workspace.local').searchParams.get('section'); return ['plan', 'cert'].includes(value) ? value : null })
const search = ref(props.filters?.search ?? '')
const status = ref(props.filters?.status ?? '')

const searchChildren = () => {
  router.get(route('children.index'), {
    section: section.value,
    search: search.value,
    status: status.value,
  }, { preserveState: true, replace: true })
}

const CONTRACT_STATUS = {
  active:    { label: '契約中',   class: 'bg-green-100 text-green-800' },
  suspended: { label: '一時停止', class: 'bg-amber-100 text-amber-800' },
  ended:     { label: '契約終了', class: 'bg-gray-100 text-gray-600' },
}

const GENDER = { male: '男', female: '女', other: '他' }

// 受給者証期限の残日数（マイナス=期限切れ）
const daysUntil = (dateStr) => Math.ceil((new Date(dateStr.slice(0, 10)) - new Date()) / 86400000)

const certExpiryClass = (dateStr) => {
  const d = daysUntil(dateStr)
  if (d < 0)   return 'bg-red-100 text-red-700 font-semibold'
  if (d <= 30) return 'bg-amber-100 text-amber-700 font-medium'
  return 'text-gray-600'
}
</script>

<template>
  <Head title="児童情報" />
  <BreezeAuthenticatedLayout>
    <template #header>
      <h2 class="hug-illustrated font-semibold text-xl text-gray-800 leading-tight"><SchoolDino portrait class="hug-heading-art"/>児童情報</h2>
    </template>

    <div class="py-8">
      <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
        <div class="bg-white border border-gray-200 sm:rounded-lg">
          <div class="p-6">
            <FlashMessage />
          <p v-if="section" class="mb-4 rounded-md bg-blue-50 p-3 text-sm text-blue-900">{{ section === 'plan' ? '児童を選ぶと、アセスメント・個別支援計画・モニタリング・過去の支援記録が開きます。' : '児童を選ぶと、受給者証と利用契約の情報が開きます。' }}</p>

            <!-- 検索バー -->
            <div class="flex flex-wrap gap-2 mb-6 items-center">
              <input
                v-model="search" aria-label="名前・カナで検索"
                type="text"
                placeholder="名前・カナで検索"
                class="border border-gray-300 rounded-md px-3 py-2 text-sm w-56"
                @keyup.enter="searchChildren"
              />
              <select
                v-model="status" aria-label="契約状況"
                class="border border-gray-300 rounded-md px-3 py-2 text-sm"
                @change="searchChildren"
              >
                <option value="">すべて</option>
                <option value="active">契約中</option>
                <option value="suspended">一時停止</option>
                <option value="ended">契約終了</option>
              </select>
              <button
                @click="searchChildren"
                class="bg-primary-500 text-white px-4 py-2 rounded-md text-sm hover:bg-primary-600"
              >検索</button>
              <Link
                v-if="['admin','leader'].includes($page.props.auth.staff_role)"
                :href="route('children.create')"
                class="bg-green-500 text-white px-4 py-2 rounded-md text-sm hover:bg-green-600"
              >＋ 新規登録</Link>
            </div>
            <DisclosurePanel v-if="['admin','leader'].includes($page.props.auth.staff_role)" id="child-bulk-tools" title="CSV一括登録・連携設定" class="mt-3">
              <div class="flex flex-wrap gap-4">
                <Link
                v-if="$page.props.auth.staff_role === 'admin'"
                :href="route('children.yoyaku-link')"
                class="text-sm text-primary-600 hover:underline"
              >p-yoyaku連携</Link>
              <Link
                v-if="['admin','leader'].includes($page.props.auth.staff_role)"
                :href="route('children.bulk')"
                class="text-sm text-primary-600 hover:underline"
              >CSV一括登録</Link>
              </div>
            </DisclosurePanel>

            <!-- テーブル -->
            <div class="overflow-x-auto">
              <table class="people-list w-full text-sm text-left">
                <thead class="bg-gray-50 text-gray-600 uppercase text-xs">
                  <tr>
                    <th class="px-4 py-3">児童名</th>
                    <th class="px-4 py-3">カナ</th>
                    <th class="px-4 py-3">性別</th>
                    <th class="px-4 py-3">学年</th>
                    <th class="px-4 py-3">学校</th>
                    <th class="px-4 py-3">受給者証期限</th>
                    <th class="px-4 py-3 text-right">支給量</th>
                    <th class="px-4 py-3">契約状況</th>
                    <th class="px-4 py-3"></th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="child in children.data"
                    :key="child.id"
                    class="border-b hover:bg-gray-50"
                  >
                    <td class="px-4 py-3 font-medium text-gray-900">
                      <Link :href="route('children.show', { child: child.id, ...(section ? { tab: section } : {}) })" class="hover:underline text-primary-600">
                        {{ child.name }}
                      </Link>
                    </td>
                    <td class="px-4 py-3 text-gray-500">{{ child.name_kana ?? '―' }}</td>
                    <td data-label="性別" class="px-4 py-3">{{ GENDER[child.gender] ?? '―' }}</td>
                    <td data-label="学年" class="px-4 py-3">{{ child.grade ?? '―' }}</td>
                    <td data-label="学校" class="px-4 py-3">{{ child.school?.name ?? '―' }}</td>
                    <td data-label="受給者証期限" class="px-4 py-3">
                      <span
                        v-if="child.active_recipient_certificate?.valid_to"
                        :class="['px-2 py-0.5 rounded-md text-xs whitespace-nowrap', certExpiryClass(child.active_recipient_certificate.valid_to)]"
                        :title="daysUntil(child.active_recipient_certificate.valid_to) < 0
                          ? '期限切れ'
                          : `あと${daysUntil(child.active_recipient_certificate.valid_to)}日`"
                      >{{ child.active_recipient_certificate.valid_to.slice(0, 10) }}</span>
                      <span v-else-if="child.contract_status === 'active'" class="px-2 py-0.5 rounded-md text-xs bg-red-100 text-red-700">未登録</span>
                      <span v-else class="text-gray-300 text-xs">―</span>
                    </td>
                    <td data-label="支給量" class="px-4 py-3 text-right text-xs">
                      {{ child.active_recipient_certificate?.monthly_limit ? `${child.active_recipient_certificate.monthly_limit}日/月` : '―' }}
                    </td>
                    <td data-label="契約状況" class="px-4 py-3">
                      <span
                        v-if="CONTRACT_STATUS[child.contract_status]"
                        :class="['px-2 py-1 rounded-full text-xs font-medium', CONTRACT_STATUS[child.contract_status].class]"
                      >{{ CONTRACT_STATUS[child.contract_status].label }}</span>
                    </td>
                    <td class="px-4 py-3">
                      <Link v-if="['admin','leader'].includes($page.props.auth.staff_role)" :href="route('children.edit', child.id)" class="text-sm text-gray-500 hover:text-primary-600">編集</Link>
                    </td>
                  </tr>
                  <tr v-if="children.data.length === 0">
                    <td colspan="9" class="px-4 py-8 text-center text-gray-400">該当する児童がいません。絞り込み条件を確認してください。<Link v-if="['admin','leader'].includes($page.props.auth.staff_role)" :href="route('children.create')" class="ml-3 text-primary-700 underline">児童を登録</Link></td>
                  </tr>
                </tbody>
              </table>
            </div>

            <Pagination class="mt-6" :links="children.links" />
          </div>
        </div>
      </div>
    </div>
  </BreezeAuthenticatedLayout>
</template>
