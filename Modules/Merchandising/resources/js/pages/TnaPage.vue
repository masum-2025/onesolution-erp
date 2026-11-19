<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { CalendarCheck, CalendarClock } from 'lucide-vue-next';
import { AppBadge, AppButton, AppSegmented, PageFrame, localToday, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can, currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { merchandisingApi } from '../api';
import { day, statusTone } from '../lib';

/**
 * TNA milestones of open orders that are late or due within the warning
 * days, earliest first, for everyone here or only mine. Whoever does one
 * marks it done today (the server checks the permission again).
 */
const merchandising = merchandisingApi(currentOrganization().id);
const route = useRoute();
const router = useRouter();
const who = ref(route.query.mine ? 'mine' : 'all');
const list = useResource(() => merchandising.due(who.value === 'mine' ? { mine: 1 } : {}));
watch(who, () => {
    router.replace({ query: who.value === 'mine' ? { mine: 1 } : {} });
    list.reload();
});
const rows = computed(() => list.data.value?.data ?? []);
const warning = computed(() => list.data.value?.meta?.warning_days ?? 3);
const busy = ref(null);

async function done(row) {
    busy.value = row.id;
    try {
        await merchandising.updateTask(row.id, { base_version: row.version, actual_on: localToday() });
        toast.success(t('merchandising.tna.marked_done'));
        list.reload();
    } catch (error) {
        if (error.code === 'version_conflict') list.reload();
        toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

const exported = computed(() => ({
    module: 'merchandising',
    page: 'merchandising.tna',
    columns: [
        { key: 'name', label: t('merchandising.tna.milestone') },
        { key: 'planned_on', label: t('merchandising.tna.planned_on'), type: 'date' },
        { key: 'ship_on', label: t('merchandising.fields.ship_on'), type: 'date' },
        { key: 'department', label: t('merchandising.tna.department') },
        { key: 'owner', label: t('merchandising.tna.owner') },
        { key: 'state', label: t('merchandising.fields.status'), value: (row) => t(`merchandising.state.${row.state}`) },
    ],
    rows: rows.value,
}));
</script>

<template>
    <PageFrame guide="merchandising.guide.tna" :guide-settings="{ name: 'module-settings', params: { module: 'merchandising' } }" :title="t('merchandising.tna.title')" :description="t('merchandising.tna.text', { days: warning })" width="xl" :export="exported" :resource="list"
               :empty="{ when: !rows.length, icon: CalendarClock, title: t('merchandising.tna.empty'), text: t('merchandising.tna.empty_text') }">
        <template #top>
            <div class="mb-4 print:hidden">
                <AppSegmented v-model="who" :options="[{ value: 'all', label: t('merchandising.tna.all') }, { value: 'mine', label: t('merchandising.tna.mine') }]" :label="t('merchandising.tna.whose')" />
            </div>
        </template>

        <section class="card">
            <ul class="divide-y divide-line">
                <li v-for="row in rows" :key="row.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                    <RouterLink :to="{ name: 'merchandising-order', params: { id: row.factory_order_id } }" class="min-w-0 flex-1 hover:underline">
                        <span class="block text-[14px] font-medium">{{ row.name }}<template v-if="row.is_critical"> · <span class="text-[12px] text-bad">{{ t('merchandising.tna.critical') }}</span></template></span>
                        <span class="block text-[12.5px] text-muted">
                            {{ t('merchandising.tna.planned', { date: day(row.planned_on) }) }} · {{ t('merchandising.inquiries.ship', { date: day(row.ship_on) }) }}
                            <template v-if="row.department"> · {{ row.department }}</template><template v-if="row.owner"> · {{ row.owner }}</template>
                        </span>
                    </RouterLink>
                    <AppBadge :tone="statusTone(row.state)" dot>{{ t(`merchandising.state.${row.state}`) }}</AppBadge>
                    <AppButton v-if="can('merchandising.tna') || can('merchandising.manage')" size="sm" variant="secondary" :icon="CalendarCheck" :loading="busy === row.id" class="print:hidden" @click="done(row)">{{ t('merchandising.tna.done_today') }}</AppButton>
                </li>
            </ul>
        </section>
    </PageFrame>
</template>
