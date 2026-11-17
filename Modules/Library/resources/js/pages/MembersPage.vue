<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Search, UserPlus, Users } from 'lucide-vue-next';
import { AppBadge, AppButton, AppTabs, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import MemberDialog from '../components/MemberDialog.vue';

/**
 * Library members: students, staff and other people, each with a card
 * number and how many books they have now. Who manages adds a whole class
 * at once; a member's page shows their books and fines.
 */
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();
const route = useRoute();
const router = useRouter();
const type = computed({
    get: () => (typeof route.query.type === 'string' ? route.query.type : 'all'),
    set: (value) => router.replace({ query: { ...route.query, type: value === 'all' ? undefined : value, page: undefined } }),
});
const search = ref(typeof route.query.q === 'string' ? route.query.q : '');
const page = computed(() => Number(route.query.page ?? 1) || 1);
const query = () => ({ type: type.value === 'all' ? undefined : type.value, q: route.query.q || undefined, page: page.value, per_page: 25 });
const list = useResource(() => api.members(query()));
watch(() => [route.query.type, route.query.q, route.query.page], () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
let timer = null;
watch(search, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => router.replace({ query: { ...route.query, q: value.trim() || undefined, page: undefined } }), 350);
});
const tabs = computed(() => ['all', ...(setup.on('education') ? ['student'] : []), ...(setup.on('hrm') ? ['staff'] : []), 'other']
    .map((key) => ({ key, label: key === 'all' ? t('library.members.all') : t(`library.member_types.${key}`) })));
const dialogOpen = ref(false);

const exported = computed(() => ({
    module: 'library',
    page: 'library.members',
    columns: [
        { key: 'card_no', label: t('library.fields.card_no') },
        { key: 'name', label: t('library.fields.name') },
        { key: 'type', label: t('library.members.type'), value: (member) => t(`library.member_types.${member.type}`) },
        { key: 'detail', label: t('library.members.detail') },
        { key: 'open_loans', label: t('library.members.books_now'), type: 'number' },
        { key: 'expires_on', label: t('library.fields.expires_on'), type: 'date' },
        { key: 'is_active', label: t('library.members.state'), value: (member) => t(member.is_active ? 'library.members.active' : 'library.members.stopped') },
    ],
    fetchAll: (maxRows) => fetchPages((number) => api.members({ ...query(), page: number, per_page: 100 }), maxRows),
}));
</script>

<template>
    <PageFrame guide="library.guide.members" :guide-settings="{ name: 'module-settings', params: { module: 'library' } }" :title="t('library.members.title')" :description="t('library.members.text')" width="xl" :export="exported">
        <template v-if="setup.can('manage')" #actions>
            <AppButton variant="primary" :icon="UserPlus" @click="dialogOpen = true">{{ t('library.members.new') }}</AppButton>
        </template>

        <div class="mb-4 flex flex-wrap items-center gap-2">
            <div class="overflow-x-auto"><AppTabs v-model="type" :tabs="tabs" :label="t('library.members.type')" /></div>
            <div class="relative min-w-0 flex-1 sm:max-w-xs">
                <Search class="pointer-events-none absolute inset-y-0 start-3 my-auto size-4 text-muted" aria-hidden="true" />
                <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('library.members.search')" :aria-label="t('library.members.search')" />
            </div>
        </div>

        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="6" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="Users" :title="t(route.query.q ? 'library.members.none_found' : 'library.members.empty_title')" :text="t('library.members.empty_text')">
                <AppButton v-if="setup.can('manage') && !route.query.q" variant="primary" :icon="UserPlus" @click="dialogOpen = true">{{ t('library.members.new') }}</AppButton>
            </EmptyState>
        </div>
        <template v-else>
            <div class="card overflow-x-auto">
                <table class="w-full text-[13px]">
                    <thead class="border-b border-line text-muted">
                        <tr>
                            <th class="px-4 py-2.5 text-start font-medium">{{ t('library.fields.name') }}</th>
                            <th class="px-4 py-2.5 text-start font-medium">{{ t('library.fields.card_no') }}</th>
                            <th class="px-4 py-2.5 text-start font-medium">{{ t('library.members.type') }}</th>
                            <th class="px-4 py-2.5 text-end font-medium">{{ t('library.members.books_now') }}</th>
                            <th class="px-4 py-2.5 text-start font-medium">{{ t('library.members.state') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr v-for="member in rows" :key="member.id" class="hover:bg-surface-2">
                            <td class="px-4 py-2.5">
                                <RouterLink :to="{ name: 'library-member', params: { id: member.id } }" class="font-medium text-fg hover:text-brand">{{ member.name }}</RouterLink>
                                <p v-if="member.detail" class="text-[12px] text-muted">{{ member.detail }}</p>
                            </td>
                            <td class="px-4 py-2.5 tabular">{{ member.card_no }}</td>
                            <td class="px-4 py-2.5">{{ t(`library.member_types.${member.type}`) }}</td>
                            <td class="px-4 py-2.5 text-end tabular">{{ formatNumber(member.open_loans) }}</td>
                            <td class="px-4 py-2.5">
                                <AppBadge :tone="member.is_active ? 'ok' : 'neutral'">{{ t(member.is_active ? 'library.members.active' : 'library.members.stopped') }}</AppBadge>
                                <p v-if="member.expires_on" class="mt-0.5 text-[12px] text-muted">{{ t('library.members.until', { date: formatDate(member.expires_on) }) }}</p>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <ListPager class="mt-4" :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
        </template>

        <MemberDialog :open="dialogOpen" @close="dialogOpen = false" @saved="dialogOpen = false; list.reload()" />
    </PageFrame>
</template>
