<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ExternalLink, FileText, PenLine, Plus, Search, Trash2 } from 'lucide-vue-next';
import { AppBadge, AppButton, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import { titleOf } from '../lib';
import EbookDialog from '../components/EbookDialog.vue';

/**
 * E-books (PDF or EPUB) by class and subject. A class's e-books show in its
 * students' portal; reading opens a short-lived link made after the
 * person's access was checked.
 */
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();
const route = useRoute();
const router = useRouter();
const search = ref(typeof route.query.q === 'string' ? route.query.q : '');
const levelId = computed({
    get: () => (typeof route.query.level === 'string' ? route.query.level : ''),
    set: (value) => router.replace({ query: { ...route.query, level: value || undefined, page: undefined } }),
});
const page = computed(() => Number(route.query.page ?? 1) || 1);
const query = () => ({ q: route.query.q || undefined, level_id: levelId.value || undefined, page: page.value, per_page: 24 });
const list = useResource(() => api.ebooks(query()));
watch(() => [route.query.q, route.query.level, route.query.page], () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
let timer = null;
watch(search, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => router.replace({ query: { ...route.query, q: value.trim() || undefined, page: undefined } }), 350);
});
const levelName = (id) => titleOf(setup.levels.value.find((level) => level.id === id)?.name);
const subjectName = (id) => titleOf(setup.subjects.value.find((subject) => subject.id === id)?.name);
const sizeText = (bytes) => t('library.ebooks.size_mb', { n: formatNumber((bytes ?? 0) / 1048576, { maximumFractionDigits: 1 }) });

const dialogOpen = ref(false);
const editing = ref(null);
function open(ebook = null) {
    editing.value = ebook;
    dialogOpen.value = true;
}
const busy = ref(null);
async function read(ebook) {
    busy.value = ebook.id;
    // Open the window now (a phone blocks windows opened after waiting), then send it to the link.
    const tab = window.open('', '_blank');
    if (tab) tab.opener = null;
    try {
        const url = (await api.ebookLink(ebook.id)).data.url;
        if (tab) tab.location.href = url;
        else window.location.href = url;
    } catch (error) {
        tab?.close();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
async function remove(ebook) {
    const yes = await confirmAction({ title: t('library.ebooks.remove_title'), message: t('library.ebooks.remove_text', { title: titleOf(ebook.title) }), confirmLabel: t('library.actions.remove'), danger: true });
    if (!yes) return;
    try {
        await api.removeEbook(ebook.id, ebook.version);
        toast.success(t('library.ebooks.removed'));
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('library.conflict') : error.message);
    }
    list.reload();
}

const exported = computed(() => ({
    module: 'library',
    page: 'library.ebooks',
    columns: [
        { key: 'title', label: t('library.fields.title'), value: (ebook) => titleOf(ebook.title) },
        { key: 'authors', label: t('library.fields.authors') },
        { key: 'level', label: t('library.fields.class'), value: (ebook) => (ebook.level_id ? levelName(ebook.level_id) : t('library.ebooks.staff_only')) },
        { key: 'subject', label: t('library.fields.subject_pick'), value: (ebook) => (ebook.subject_id ? subjectName(ebook.subject_id) : '') },
        { key: 'file_mime', label: t('library.ebooks.kind'), value: (ebook) => (ebook.file_mime === 'application/pdf' ? 'PDF' : 'EPUB') },
    ],
    fetchAll: (maxRows) => fetchPages((number) => api.ebooks({ ...query(), page: number, per_page: 100 }), maxRows),
}));
</script>

<template>
    <PageFrame guide="library.guide.ebooks" :guide-settings="{ name: 'module-settings', params: { module: 'library' } }" :title="t('library.ebooks.title')" :description="t('library.ebooks.text')" width="xl" :export="exported">
        <template v-if="setup.can('manage')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="open()">{{ t('library.ebooks.new') }}</AppButton>
        </template>

        <div class="mb-4 flex flex-wrap gap-2">
            <div class="relative min-w-0 flex-1 sm:max-w-sm">
                <Search class="pointer-events-none absolute inset-y-0 start-3 my-auto size-4 text-muted" aria-hidden="true" />
                <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('library.ebooks.search')" :aria-label="t('library.ebooks.search')" />
            </div>
            <select v-if="setup.on('education')" v-model="levelId" class="field-input w-auto" :aria-label="t('library.fields.class')">
                <option value="">{{ t('library.ebooks.every_class') }}</option>
                <option v-for="level in setup.levels.value" :key="level.id" :value="level.id">{{ titleOf(level.name) }}</option>
            </select>
        </div>

        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="6" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="FileText" :title="t('library.ebooks.empty_title')" :text="t('library.ebooks.empty_text')">
                <AppButton v-if="setup.can('manage')" variant="primary" :icon="Plus" @click="open()">{{ t('library.ebooks.new') }}</AppButton>
            </EmptyState>
        </div>
        <template v-else>
            <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <li v-for="ebook in rows" :key="ebook.id" class="card flex gap-3 p-3">
                    <img v-if="ebook.cover_url" :src="ebook.cover_url" alt="" class="h-24 w-16 shrink-0 rounded-md object-cover" loading="lazy" />
                    <div v-else class="grid h-24 w-16 shrink-0 place-items-center rounded-md bg-surface-2 text-muted"><FileText class="size-6" aria-hidden="true" /></div>
                    <div class="min-w-0 flex-1">
                        <h2 class="line-clamp-2 text-[14.5px] font-semibold text-fg">{{ titleOf(ebook.title) }}</h2>
                        <p class="truncate text-[12.5px] text-muted">{{ ebook.authors }}</p>
                        <div class="mt-1.5 flex flex-wrap gap-1.5">
                            <AppBadge tone="outline">{{ ebook.level_id ? levelName(ebook.level_id) : t('library.ebooks.staff_only') }}</AppBadge>
                            <AppBadge v-if="ebook.subject_id" tone="outline">{{ subjectName(ebook.subject_id) }}</AppBadge>
                            <AppBadge>{{ ebook.file_mime === 'application/pdf' ? 'PDF' : 'EPUB' }} · {{ sizeText(ebook.file_bytes) }}</AppBadge>
                            <AppBadge v-if="!ebook.is_active">{{ t('library.books.inactive') }}</AppBadge>
                        </div>
                        <div class="mt-2 flex flex-wrap gap-1">
                            <AppButton size="sm" variant="primary" :icon="ExternalLink" :loading="busy === ebook.id" @click="read(ebook)">{{ t('library.ebooks.read') }}</AppButton>
                            <template v-if="setup.can('manage')">
                                <AppButton size="sm" variant="ghost" :icon="PenLine" :aria-label="t('library.actions.edit')" @click="open(ebook)" />
                                <AppButton size="sm" variant="ghost" :icon="Trash2" :aria-label="t('library.actions.remove')" @click="remove(ebook)" />
                            </template>
                        </div>
                    </div>
                </li>
            </ul>
            <ListPager class="mt-4" :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
        </template>

        <EbookDialog :open="dialogOpen" :ebook="editing" @close="dialogOpen = false" @saved="dialogOpen = false; list.reload()" @conflict="dialogOpen = false; list.reload()" />
    </PageFrame>
</template>
