<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { BookOpen, Plus, Search } from 'lucide-vue-next';
import { AppBadge, AppButton, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import { titleOf } from '../lib';
import BookDialog from '../components/BookDialog.vue';

/**
 * The catalogue: each book with how many copies are on the shelf and out.
 * Search by title, writer, ISBN or a copy's number or barcode. Who manages
 * adds books (with their first copies); a book's page holds its copies.
 */
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();
const route = useRoute();
const router = useRouter();
const search = ref(typeof route.query.q === 'string' ? route.query.q : '');
const active = computed({
    get: () => (route.query.active === '0' ? '0' : '1'),
    set: (value) => router.replace({ query: { ...route.query, active: value === '1' ? undefined : value, page: undefined } }),
});
const page = computed(() => Number(route.query.page ?? 1) || 1);
const query = () => ({ q: (route.query.q ?? '') || undefined, active: active.value, page: page.value, per_page: 25 });
const list = useResource(() => api.books(query()));
watch(() => [route.query.q, route.query.active, route.query.page], () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});

let timer = null;
watch(search, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => router.replace({ query: { ...route.query, q: value.trim() || undefined, page: undefined } }), 350);
});

const dialogOpen = ref(false);
watch([() => route.query.new, () => setup.data.value], ([value, data]) => {
    if (value && data && setup.can('manage')) {
        dialogOpen.value = true;
        router.replace({ query: { ...route.query, new: undefined } });
    }
}, { immediate: true });

const exported = computed(() => ({
    module: 'library',
    page: 'library.books',
    columns: [
        { key: 'title', label: t('library.fields.title'), value: (book) => titleOf(book.title) },
        { key: 'authors', label: t('library.fields.authors') },
        { key: 'subject', label: t('library.fields.subject') },
        { key: 'shelf', label: t('library.fields.shelf') },
        { key: 'isbn', label: t('library.fields.isbn') },
        { key: 'total', label: t('library.books.copies_total'), type: 'number', value: (book) => book.copies?.total ?? 0 },
        { key: 'available', label: t('library.books.copies_in'), type: 'number', value: (book) => book.copies?.available ?? 0 },
        { key: 'on_loan', label: t('library.books.copies_out'), type: 'number', value: (book) => book.copies?.on_loan ?? 0 },
        { key: 'price_minor', label: t('library.fields.price'), type: 'money' },
    ],
    fetchAll: (maxRows) => fetchPages((number) => api.books({ ...query(), page: number, per_page: 100 }), maxRows),
}));
</script>

<template>
    <PageFrame guide="library.guide.books" :guide-settings="{ name: 'module-settings', params: { module: 'library' } }" :title="t('library.books.title')" :description="t('library.books.text')" width="xl" :export="exported">
        <template v-if="setup.can('manage')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="dialogOpen = true">{{ t('library.books.new') }}</AppButton>
        </template>

        <div class="mb-4 flex flex-wrap gap-2">
            <div class="relative min-w-0 flex-1 sm:max-w-sm">
                <Search class="pointer-events-none absolute inset-y-0 start-3 my-auto size-4 text-muted" aria-hidden="true" />
                <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('library.books.search')" :aria-label="t('library.books.search')" />
            </div>
            <select v-model="active" class="field-input w-auto" :aria-label="t('library.books.show')">
                <option value="1">{{ t('library.books.show_active') }}</option>
                <option value="0">{{ t('library.books.show_inactive') }}</option>
            </select>
        </div>

        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="6" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="BookOpen" :title="t(route.query.q ? 'library.books.none_found' : 'library.books.empty_title')" :text="t(setup.can('manage') ? 'library.books.empty_text_manage' : 'library.books.empty_text')">
                <AppButton v-if="setup.can('manage') && !route.query.q" variant="primary" :icon="Plus" @click="dialogOpen = true">{{ t('library.books.new') }}</AppButton>
            </EmptyState>
        </div>
        <template v-else>
            <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <li v-for="book in rows" :key="book.id">
                    <RouterLink :to="{ name: 'library-book', params: { id: book.id } }" class="card flex h-full gap-3 p-3 transition hover:border-brand">
                        <img v-if="book.cover_url" :src="book.cover_url" alt="" class="h-24 w-16 shrink-0 rounded-md object-cover" loading="lazy" />
                        <div v-else class="grid h-24 w-16 shrink-0 place-items-center rounded-md bg-surface-2 text-muted"><BookOpen class="size-6" aria-hidden="true" /></div>
                        <div class="min-w-0 flex-1">
                            <h2 class="line-clamp-2 text-[14.5px] font-semibold text-fg">{{ titleOf(book.title) }}</h2>
                            <p class="truncate text-[12.5px] text-muted">{{ book.authors }}</p>
                            <p class="mt-1 text-[12px] text-fg-2">{{ [book.subject, book.shelf && t('library.books.shelf_n', { shelf: book.shelf }), book.price_minor !== null ? formatMoney({ amount: book.price_minor, currency: book.currency }) : null].filter(Boolean).join(' · ') }}</p>
                            <div class="mt-2 flex flex-wrap gap-1.5">
                                <AppBadge :tone="book.copies?.available ? 'ok' : 'warn'">{{ t('library.books.in_n', { n: formatNumber(book.copies?.available ?? 0) }) }}</AppBadge>
                                <AppBadge v-if="book.copies?.on_loan" tone="brand">{{ t('library.books.out_n', { n: formatNumber(book.copies.on_loan) }) }}</AppBadge>
                                <AppBadge v-if="!book.is_active" tone="neutral">{{ t('library.books.inactive') }}</AppBadge>
                            </div>
                        </div>
                    </RouterLink>
                </li>
            </ul>
            <ListPager class="mt-4" :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
        </template>

        <BookDialog :open="dialogOpen" @close="dialogOpen = false" @saved="dialogOpen = false; list.reload()" @conflict="dialogOpen = false; list.reload()" />
    </PageFrame>
</template>
