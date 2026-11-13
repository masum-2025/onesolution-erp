<script setup>
import { computed, ref } from 'vue';
import { BellRing, PenLine, Plus, Power, Trash2 } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import EmptyState from '@/components/EmptyState.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { timetableApi } from '../api';
import { useTimetableSetup } from '../setup';
import { rangeText } from '../lib';
import BellDialog from '../components/BellDialog.vue';

/**
 * Bell times of the campus: the periods of a school day. Add, change, switch
 * off (a routine that uses them keeps working) and remove (refused while a
 * routine uses them: the server says which).
 */
const api = timetableApi(currentOrganization().id);
const setup = useTimetableSetup();
const list = useResource(() => api.bells());
const rows = computed(() => list.data.value?.data ?? []);
const number = (value) => formatNumber(value);

const editing = ref(null);
const dialogOpen = ref(false);
const openNew = () => { editing.value = null; dialogOpen.value = true; };
const openEdit = (schedule) => { editing.value = schedule; dialogOpen.value = true; };
async function refresh() {
    dialogOpen.value = false;
    await Promise.all([list.reload(), setup.reload()]);
}

const busy = ref('');
async function toggle(schedule) {
    busy.value = schedule.id;
    try {
        await api.saveBells({ is_active: !schedule.is_active, base_version: schedule.version }, schedule.id);
        toast.success(t(schedule.is_active ? 'timetable.bells.switched_off' : 'timetable.bells.switched_on'));
        await refresh();
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('timetable.conflict') : error.message);
        if (error.code === 'version_conflict') await refresh();
    } finally {
        busy.value = '';
    }
}
async function remove(schedule) {
    const yes = await confirmAction({ title: t('timetable.bells.remove_title'), message: t('timetable.bells.remove_text', { name: textIn(schedule.name) }), confirmLabel: t('timetable.bells.remove'), danger: true });
    if (!yes) return;
    busy.value = schedule.id;
    try {
        await api.removeBells(schedule.id, schedule.version);
        toast.success(t('timetable.bells.removed'));
        await refresh();
    } catch (error) {
        // 409: in use by a routine; the message says which.
        toast.error(error.code === 'version_conflict' ? t('timetable.conflict') : error.message);
        if (error.code === 'version_conflict') await refresh();
    } finally {
        busy.value = '';
    }
}

const exported = computed(() => ({
    module: 'timetable',
    page: 'timetable.bells',
    columns: [{ key: 'name', label: t('timetable.fields.name') }, { key: 'periods', label: t('timetable.bells.periods') }, { key: 'status', label: t('timetable.fields.status') }],
    rows: rows.value.map((schedule) => ({
        name: textIn(schedule.name),
        periods: schedule.periods.map((period) => `${textIn(period.name)} ${rangeText(period.starts_at, period.ends_at)}`).join('; '),
        status: t(schedule.is_active ? 'timetable.bells.on' : 'timetable.bells.off'),
    })),
}));
</script>

<template>
    <PageFrame
        guide="timetable.guide.bells"
        :guide-settings="{ name: 'module-settings', params: { module: 'timetable' } }"
        :title="t('timetable.bells.title')"
        :description="t('timetable.bells.text')"
        :resource="list"
        :export="exported"
    >
        <template #actions>
            <AppButton variant="primary" :icon="Plus" @click="openNew">{{ t('timetable.bells.new') }}</AppButton>
        </template>

        <section v-if="!rows.length" class="card">
            <EmptyState :icon="BellRing" :title="t('timetable.bells.empty_title')" :text="t('timetable.bells.empty_text')">
                <AppButton variant="primary" :icon="Plus" @click="openNew">{{ t('timetable.bells.new') }}</AppButton>
            </EmptyState>
        </section>
        <div v-else class="space-y-3">
            <section v-for="schedule in rows" :key="schedule.id" class="card p-4">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="text-[15px] font-semibold">{{ textIn(schedule.name) }}</h2>
                    <AppBadge :tone="schedule.is_active ? 'ok' : 'neutral'" dot>{{ t(schedule.is_active ? 'timetable.bells.on' : 'timetable.bells.off') }}</AppBadge>
                    <span class="ms-auto flex flex-wrap gap-2 print:hidden">
                        <AppButton size="sm" :icon="PenLine" @click="openEdit(schedule)">{{ t('core.actions.edit') }}</AppButton>
                        <AppButton size="sm" :icon="Power" :loading="busy === schedule.id" @click="toggle(schedule)">{{ t(schedule.is_active ? 'timetable.bells.switch_off' : 'timetable.bells.switch_on') }}</AppButton>
                        <AppButton size="sm" variant="danger-soft" :icon="Trash2" @click="remove(schedule)">{{ t('timetable.bells.remove') }}</AppButton>
                    </span>
                </div>
                <ol class="mt-3 grid gap-1.5 sm:grid-cols-2 lg:grid-cols-3">
                    <li v-for="period in schedule.periods" :key="period.id" class="flex items-baseline justify-between gap-2 rounded-lg px-2.5 py-1.5 text-[13px]" :class="period.is_break ? 'bg-subtle text-muted' : 'bg-brand-soft/50'">
                        <span class="font-medium">{{ number(period.number) }}. {{ textIn(period.name) }}</span>
                        <span class="tabular text-muted">{{ rangeText(period.starts_at, period.ends_at, number) }}</span>
                    </li>
                </ol>
            </section>
        </div>

        <BellDialog :open="dialogOpen" :api="api" :schedule="editing" :minutes="setup.rules.value.default_period_minutes ?? 45" @close="dialogOpen = false" @saved="refresh" @conflict="refresh" />
    </PageFrame>
</template>
