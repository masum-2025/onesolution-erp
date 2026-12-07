<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { MapPin } from 'lucide-vue-next';
import { AppField, DateInput, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows, localToday } from '@/ui';
import { formatDate, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { useResource } from '@/lib/useResource';
import { fieldForceApi } from '../api';
import { visitFlags } from '../lib';
import VisitBadges from '../components/VisitBadges.vue';

/** Visits in the territories a supervisor looks after, with the ones to look at marked. Never a person's own point. */
const org = currentOrganization();
const fieldForce = fieldForceApi(org.id);

const filters = reactive({ from: localToday(), to: localToday(), territory_id: '', employee_id: '', flagged: false });
const page = ref(1);
const query = computed(() => ({
    from: filters.from, to: filters.to, territory_id: filters.territory_id || undefined, employee_id: filters.employee_id || undefined, flagged: filters.flagged ? 1 : undefined,
}));
const lookups = useResource(() => fieldForce.lookups());
const list = useResource(() => fieldForce.visits({ ...query.value, page: page.value }));
const items = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? null);
watch(query, () => {
    page.value = 1;
    if (filters.from && filters.to) list.reload();
});

function go(number) {
    page.value = number;
    list.reload();
}

const time = (iso) => (iso ? formatDate(iso, { timeStyle: 'short' }) : '');
const flags = (visit) => visitFlags(visit).map((flag) => t(`field_force.flag.${flag}`)).join(', ');

const exported = computed(() => ({
    module: 'field_force',
    page: 'field_force.visits',
    columns: [
        { key: 'work_date', label: t('field_force.list.date'), type: 'date' },
        { key: 'employee_code', label: t('field_force.list.code') },
        { key: 'employee_name', label: t('field_force.list.person') },
        { key: 'dealer_number', label: t('field_force.list.number') },
        { key: 'dealer_name', label: t('field_force.list.outlet') },
        { key: 'territory_name', label: t('field_force.list.territory') },
        { key: 'started_at', label: t('field_force.list.start'), value: (visit) => time(visit.started_at) },
        { key: 'ended_at', label: t('field_force.list.end'), value: (visit) => time(visit.ended_at) },
        { key: 'minutes', label: t('field_force.list.minutes'), type: 'number' },
        { key: 'outcome', label: t('field_force.list.result'), value: (visit) => t(`field_force.outcome.${visit.outcome ?? 'running'}`) },
        { key: 'distance_m', label: t('field_force.list.metres'), type: 'number' },
        { key: 'flags', label: t('field_force.list.flags'), value: flags },
        { key: 'note', label: t('field_force.list.note') },
    ],
    fetchAll: (maxRows) => fetchPages((number) => fieldForce.visits({ ...query.value, page: number }), maxRows),
}));
</script>

<template>
    <PageFrame guide="field_force.guide.visits" :guide-settings="{ name: 'module-settings', params: { module: 'field_force' } }" :title="t('field_force.list.title')" :description="t('field_force.list.text')" width="full" :export="exported">
        <section class="card mb-5 flex flex-wrap items-end gap-4 p-5 print:hidden">
            <AppField v-slot="{ id }" :label="t('field_force.list.from')" class="w-40"><DateInput :id="id" v-model="filters.from" :max="filters.to" /></AppField>
            <AppField v-slot="{ id }" :label="t('field_force.list.to')" class="w-40"><DateInput :id="id" v-model="filters.to" :min="filters.from" /></AppField>
            <AppField v-slot="{ id }" :label="t('field_force.list.territory')" class="w-52">
                <select :id="id" v-model="filters.territory_id" class="field-input">
                    <option value="">{{ t('field_force.list.all') }}</option>
                    <option v-for="item in lookups.data.value?.data.territories ?? []" :key="item.id" :value="item.id">{{ item.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('field_force.list.person')" class="w-52">
                <select :id="id" v-model="filters.employee_id" class="field-input">
                    <option value="">{{ t('field_force.list.all') }}</option>
                    <option v-for="item in lookups.data.value?.data.employees ?? []" :key="item.id" :value="item.id">{{ item.name }}</option>
                </select>
            </AppField>
            <label class="flex h-10 items-center gap-2 text-[13.5px]"><input v-model="filters.flagged" type="checkbox" class="size-4 accent-brand" />{{ t('field_force.list.only_flagged') }}</label>
        </section>

        <section class="card">
            <p v-if="meta && items.length" class="tabular border-b border-line px-5 py-3 text-[13.5px] font-medium">
                {{ t('field_force.list.totals', { visits: formatNumber(meta.total), orders: formatNumber(meta.orders), flagged: formatNumber(meta.flagged) }) }}
            </p>
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" compact :error="list.error.value" @retry="list.reload()" />
            <EmptyState v-else-if="!items.length" compact :icon="MapPin" :title="t('field_force.list.empty')" :text="t('field_force.list.empty_text')" />
            <ul v-else class="divide-y divide-line">
                <li v-for="visit in items" :key="visit.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
                    <div class="min-w-0 flex-1 basis-60">
                        <p class="truncate text-[14px] font-medium">{{ visit.dealer_name }} <span class="font-normal text-muted">· {{ visit.territory_name }}</span></p>
                        <p class="tabular text-[13px] text-muted">
                            {{ visit.employee_name }} · {{ formatDate(`${visit.work_date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' }) }} · {{ time(visit.started_at) }}
                            <template v-if="visit.minutes !== null"> · {{ t('field_force.list.for_minutes', { minutes: formatNumber(visit.minutes) }) }}</template>
                            <template v-if="visit.distance_m !== null"> · {{ t('field_force.me.metres', { metres: formatNumber(visit.distance_m) }) }}</template>
                        </p>
                        <p v-if="visit.note" class="text-[12.5px] text-muted">“{{ visit.note }}”</p>
                    </div>
                    <VisitBadges :visit="visit" flags />
                </li>
            </ul>
            <ListPager class="px-5 pb-3 print:hidden" :page="page" :pages="meta?.last_page ?? 1" @go="go" />
        </section>
    </PageFrame>
</template>
