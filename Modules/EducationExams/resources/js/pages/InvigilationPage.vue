<script setup>
import { computed, ref } from 'vue';
import { ClipboardCheck } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import { useResource } from '@/lib/useResource';
import { formatDate, formatNumber } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { examsApi } from '../api';
import { useExamsSetup } from '../setup';
import { subjectName } from '../labels';

/**
 * A teacher's invigilation: the papers they watch from today, by date, each
 * with a button per section to take the exam attendance. Section names come
 * from the exam's routine, asked once per exam.
 */
const api = examsApi(currentOrganization().id);
const setup = useExamsSetup();
const sectionsOf = ref({}); // exam id -> sections

const list = useResource(async () => {
    const result = await api.invigilation();
    const exams = [...new Set(result.data.map((item) => item.exam.id))];
    const found = await Promise.all(exams.map((id) => api.routine(id).then((response) => [id, response.data.sections]).catch(() => [id, []])));
    sectionsOf.value = Object.fromEntries(found);
    return result;
});

const items = computed(() => (list.data.value?.data ?? []).map((item) => {
    const all = sectionsOf.value[item.exam.id] ?? [];
    const ids = item.section_ids?.length ? item.section_ids : all.filter((section) => section.level_id === item.paper.level_id).map((section) => section.id);
    return { ...item, sections: ids.map((id) => ({ id, name: all.find((section) => section.id === id)?.name ?? '—' })) };
}));
const days = computed(() => {
    const groups = new Map();
    for (const item of [...items.value].sort((a, b) => `${a.paper.sits_on} ${a.paper.starts_at ?? ''}`.localeCompare(`${b.paper.sits_on} ${b.paper.starts_at ?? ''}`))) {
        const key = item.paper.sits_on ?? '';
        if (!groups.has(key)) groups.set(key, { date: key, rows: [] });
        groups.get(key).rows.push(item);
    }
    return [...groups.values()];
});
const isToday = (date) => date === setup.today.value;
const dateText = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'full', timeZone: 'UTC' });
const timeText = (paper) => [paper.starts_at?.slice(0, 5), paper.minutes && t('education_exams.paper.minutes_value', { minutes: formatNumber(paper.minutes) })].filter(Boolean).join(' · ');
</script>

<template>
    <PageFrame guide="education_exams.guide.invigilation" :title="t('education_exams.invigilation.title')" :description="t('education_exams.invigilation.text')" :resource="list"
        :empty="{ when: list.data.value && !items.length, icon: ClipboardCheck, title: t('education_exams.invigilation.empty'), text: t('education_exams.invigilation.empty_text') }" width="lg">
        <div v-if="items.length" class="space-y-5">
            <section v-for="day in days" :key="day.date" class="card" :class="isToday(day.date) ? 'ring-2 ring-brand/40' : ''">
                <header class="flex items-center gap-2 border-b border-line px-5 py-3">
                    <h2 class="flex-1 text-[14px] font-semibold text-fg">{{ day.date ? dateText(day.date) : '—' }}</h2>
                    <AppBadge v-if="isToday(day.date)" tone="brand">{{ t('education_exams.invigilation.today') }}</AppBadge>
                </header>
                <ul class="divide-y divide-line">
                    <li v-for="item in day.rows" :key="`${item.paper.id}-${item.room}`" class="px-5 py-3">
                        <p class="text-[14px] font-medium text-fg">{{ subjectName(item.paper.subject) }}</p>
                        <p class="text-[12.5px] text-muted">
                            {{ textIn(item.exam.name) }} · {{ setup.levelName(item.paper.level_id) }}
                        </p>
                        <p class="tabular text-[12.5px] text-fg-2">
                            {{ timeText(item.paper) }} · {{ item.room ? t('education_exams.invigilation.room_value', { room: item.room }) : t('education_exams.invigilation.no_room') }}
                        </p>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <AppButton v-for="section in item.sections" :key="section.id" size="sm" variant="primary" :icon="ClipboardCheck"
                                :to="{ name: 'exams-attendance', params: { id: item.exam.id, paper: item.paper.id }, query: { section: section.id } }">
                                {{ t('education_exams.invigilation.take') }} · {{ section.name }}
                            </AppButton>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </PageFrame>
</template>
