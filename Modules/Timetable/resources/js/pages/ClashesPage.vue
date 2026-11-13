<script setup>
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { CircleCheck, TriangleAlert } from 'lucide-vue-next';
import { PageFrame, DateInput } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { writePref } from '@/lib/storage';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { timetableApi } from '../api';
import { useTimetableSetup } from '../setup';

/**
 * Every clash in the routines running on a day (a teacher, a room or a section
 * in two places at once; a teacher over the day's limit), for who manages
 * routines. Each opens the routine it is in.
 */
const orgId = currentOrganization().id;
const api = timetableApi(orgId);
const router = useRouter();
const setup = useTimetableSetup();
const date = ref('');

const list = useResource(() => api.clashes(date.value || undefined));
watch(date, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const shownDate = computed(() => list.data.value?.meta?.date ?? '');

const tone = (kind) => (kind === 'teacher_day_full' ? 'warn' : 'bad');
function sectionsOf(clash) {
    return (clash.timetable_ids ?? []).map((id) => setup.sections.value.find((item) => item.timetable?.id === id)).filter(Boolean);
}
function open(section) {
    writePref(`timetable.section.${orgId}`, section.id);
    router.push({ name: 'timetable-sections' });
}

const exported = computed(() => ({
    module: 'timetable',
    page: 'timetable.clashes',
    columns: [{ key: 'kind', label: t('timetable.clashes.kind') }, { key: 'day', label: t('timetable.fields.day') }, { key: 'message', label: t('timetable.clashes.message') }],
    rows: rows.value.map((clash) => ({ kind: t(`timetable.clashes.kinds.${clash.kind}`), day: t(`timetable.days.${clash.day}`), message: clash.message })),
}));
</script>

<template>
    <PageFrame guide="timetable.guide.clashes" :guide-settings="{ name: 'module-settings', params: { module: 'timetable' } }" :title="t('timetable.clashes.title')" :description="t('timetable.clashes.text')" width="xl" :export="exported">
        <div class="mb-4 w-full sm:w-60 print:hidden">
            <AppField v-slot="{ id }" :label="t('timetable.clashes.date')" :hint="shownDate ? '' : t('timetable.clashes.date_hint')" optional>
                <DateInput :id="id" v-model="date" />
            </AppField>
        </div>

        <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
        <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
        <section v-else-if="!rows.length" class="card">
            <EmptyState :icon="CircleCheck" :title="t('timetable.clashes.none_title')" :text="t('timetable.clashes.none_text')" />
        </section>
        <ul v-else class="space-y-2">
            <li v-for="(clash, index) in rows" :key="index" class="card flex flex-wrap items-start gap-3 p-3">
                <TriangleAlert class="mt-0.5 size-4 shrink-0" :class="tone(clash.kind) === 'warn' ? 'text-warn' : 'text-bad'" aria-hidden="true" />
                <div class="min-w-0 flex-1">
                    <p class="flex flex-wrap items-center gap-2 text-[13.5px] text-fg">
                        <AppBadge :tone="tone(clash.kind)">{{ t(`timetable.clashes.kinds.${clash.kind}`) }}</AppBadge>
                        <span class="text-muted">{{ t(`timetable.days.${clash.day}`) }}</span>
                    </p>
                    <p class="mt-1 text-[13.5px]">{{ clash.message }}</p>
                </div>
                <div class="flex flex-wrap gap-2 print:hidden">
                    <AppButton v-for="section in sectionsOf(clash)" :key="section.id" size="sm" @click="open(section)">
                        {{ t('timetable.clashes.open', { section: `${textIn(section.level)} · ${section.name}` }) }}
                    </AppButton>
                </div>
            </li>
        </ul>
    </PageFrame>
</template>
