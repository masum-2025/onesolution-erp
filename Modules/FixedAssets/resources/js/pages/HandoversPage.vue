<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { HandHelping, Undo2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppSegmented, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { nameOf, sendOrKeep } from '../lib';

/**
 * Who holds what now: every open hand-over, oldest first, the late ones
 * marked; "only late" narrows it. Taking a thing back is one tap (offline
 * too).
 */
const api = assetsApi(currentOrganization().id);
const setup = useAssetsSetup();
const route = useRoute();
const router = useRouter();
const late = computed({
    get: () => route.query.late === '1',
    set: (value) => router.replace({ query: { ...route.query, late: value ? '1' : undefined, page: undefined } }),
});
const page = computed(() => Number(route.query.page ?? 1) || 1);
const query = () => ({ late: late.value ? 1 : undefined, page: page.value });
const list = useResource(() => api.handovers(query()));
watch(() => [route.query.late, route.query.page], () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});

const busy = ref(null);
async function takeBack(row) {
    const yes = await confirmAction({ title: t('fixed_assets.handover.back_title'), message: t('fixed_assets.handover.back_text', { name: row.holder.name }), confirmLabel: t('fixed_assets.handover.take_back') });
    if (!yes) return;
    busy.value = row.id;
    try {
        const sent = await sendOrKeep(() => api.receive(row.asset_id, {}), { action: 'return', tag: row.asset?.tag_no ?? '' });
        toast.success(t(sent.sent ? 'fixed_assets.handover.taken_back' : 'fixed_assets.handover.kept'));
        list.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

const exported = computed(() => ({
    module: 'fixed_assets',
    page: 'fixed_assets.handovers',
    columns: [
        { key: 'tag', label: t('fixed_assets.fields.tag'), value: (row) => row.asset?.tag_no ?? '' },
        { key: 'name', label: t('fixed_assets.fields.name'), value: (row) => nameOf(row.asset?.name) },
        { key: 'holder', label: t('fixed_assets.fields.holder'), value: (row) => row.holder.name },
        { key: 'type', label: t('fixed_assets.fields.holder_type'), value: (row) => t(`fixed_assets.holder.${row.holder.type}`) },
        { key: 'assigned_on', label: t('fixed_assets.fields.assigned_on'), type: 'date' },
        { key: 'due_on', label: t('fixed_assets.fields.due_on'), type: 'date' },
    ],
    fetchAll: (maxRows) => fetchPages((number) => api.handovers({ ...query(), page: number }), maxRows),
}));
</script>

<template>
    <PageFrame guide="fixed_assets.guide.handovers" :guide-settings="{ name: 'module-settings', params: { module: 'fixed_assets' } }" :title="t('fixed_assets.handovers.title')" :description="t('fixed_assets.handovers.text')" width="lg" :export="exported">
        <AppSegmented v-model="late" class="mb-4 print:hidden" :options="[{ value: false, label: t('fixed_assets.handovers.all') }, { value: true, label: t('fixed_assets.handovers.late') }]" :label="t('fixed_assets.handovers.show')" />

        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <div v-else-if="!rows.length" class="card">
            <EmptyState :icon="HandHelping" :title="t(late ? 'fixed_assets.handovers.none_late' : 'fixed_assets.handovers.empty_title')" :text="t('fixed_assets.handovers.empty_text')" />
        </div>
        <template v-else>
            <ul class="card divide-y divide-line">
                <li v-for="row in rows" :key="row.id" class="flex flex-wrap items-center justify-between gap-3 p-3">
                    <div class="min-w-0">
                        <RouterLink :to="{ name: 'fixed-assets-asset', params: { id: row.asset_id } }" class="font-medium text-fg hover:text-brand">{{ nameOf(row.asset?.name) }}</RouterLink>
                        <span class="ms-1 text-[12px] text-muted tabular" dir="ltr">{{ row.asset?.tag_no }}</span>
                        <p class="text-[13px] text-fg-2">{{ row.holder.name }} · {{ t(`fixed_assets.holder.${row.holder.type}`) }} · {{ t('fixed_assets.handovers.since', { date: formatDate(row.assigned_on) }) }}</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <AppBadge v-if="row.due_on" :tone="row.late ? 'bad' : 'outline'">{{ t(row.late ? 'fixed_assets.handovers.was_due' : 'fixed_assets.handovers.due', { date: formatDate(row.due_on) }) }}</AppBadge>
                        <AppButton v-if="setup.can('assign')" size="sm" :icon="Undo2" :loading="busy === row.id" class="print:hidden" @click="takeBack(row)">{{ t('fixed_assets.handover.take_back') }}</AppButton>
                    </div>
                </li>
            </ul>
            <ListPager class="mt-4 print:hidden" :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
        </template>
    </PageFrame>
</template>
