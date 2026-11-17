<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Users } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { educationApi } from '../api';
import { useEducationSetup } from '../setup';

/**
 * Students on the roll (EDU-16, UERP's student report): each class and
 * section of a session, boys, girls and the rest by the gender list, with
 * class and total rows. A teacher sees only their own sections.
 */
const education = educationApi(currentOrganization().id);
const setup = useEducationSetup();
const route = useRoute();
const router = useRouter();
const sessionId = ref(route.query.session ?? '');
const view = useResource(() => education.studentCounts(sessionId.value ? { session_id: sessionId.value } : {}));
const data = computed(() => view.data.value?.data ?? null);
const sessions = computed(() => setup.data.value?.sessions ?? []);
watch(sessionId, (value) => {
    router.replace({ query: value ? { session: value } : {} });
    view.reload();
});
watch(data, (value) => {
    if (value?.session_id && !sessionId.value) sessionId.value = value.session_id;
});

const genders = computed(() => data.value?.genders ?? []);
const genderName = (key) => (key === 'not_given' ? t('education.counts.not_given') : setup.listName('gender', key));
const levelName = (levelId) => textIn(setup.level(levelId)?.name) || '';
// Class by class (in the order classes are taught), each class's sections then its total.
const groups = computed(() => {
    const levels = [...(data.value?.levels ?? [])].sort((a, b) => setup.rank(a.level_id) - setup.rank(b.level_id));

    return levels.map((level) => ({ ...level, sections: (data.value?.sections ?? []).filter((section) => section.level_id === level.level_id) }));
});

const exported = computed(() => ({
    module: 'education',
    page: 'education.student_counts',
    columns: [
        { key: 'class', label: t('education.counts.class'), value: (row) => levelName(row.level_id) },
        { key: 'name', label: t('education.counts.section') },
        ...genders.value.map((key) => ({ key: `g_${key}`, label: genderName(key), type: 'number', value: (row) => row.genders[key] ?? 0 })),
        { key: 'total', label: t('education.counts.total'), type: 'number' },
    ],
    rows: data.value?.sections ?? [],
}));
</script>

<template>
    <PageFrame guide="education.guide.student_counts" :title="t('education.counts.title')" :description="t('education.counts.text')" width="xl" :resource="view" :export="exported" :empty="{ when: !(data?.sections?.length), icon: Users, title: t('education.counts.empty_title'), text: t('education.counts.empty_text') }">
        <template #actions>
            <label class="flex items-center gap-2 text-[13px] text-fg-2">
                <span class="sr-only">{{ t('education.overview.session') }}</span>
                <select v-model="sessionId" class="field-input h-9 w-auto min-w-44" :disabled="!sessions.length">
                    <option v-if="!sessions.length" value="">{{ t('education.overview.no_sessions') }}</option>
                    <option v-for="session in sessions" :key="session.id" :value="session.id">{{ textIn(session.name) }}</option>
                </select>
            </label>
        </template>
        <template v-if="data">
            <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div class="card p-4">
                    <p class="text-[12.5px] text-muted">{{ t('education.counts.total') }}</p>
                    <p class="mt-1 text-[20px] font-semibold tabular">{{ formatNumber(data.total.total) }}</p>
                </div>
                <div v-for="key in genders" :key="key" class="card p-4">
                    <p class="text-[12.5px] text-muted">{{ genderName(key) }}</p>
                    <p class="mt-1 text-[20px] font-semibold tabular">{{ formatNumber(data.total.genders[key] ?? 0) }}</p>
                </div>
            </div>
            <section class="card overflow-x-auto p-4">
                <table class="w-full text-[13.5px]">
                    <thead class="text-[12px] text-muted">
                        <tr>
                            <th class="py-1.5 text-start font-medium">{{ t('education.counts.class') }}</th>
                            <th class="py-1.5 text-start font-medium">{{ t('education.counts.section') }}</th>
                            <th v-for="key in genders" :key="key" class="py-1.5 text-end font-medium">{{ genderName(key) }}</th>
                            <th class="py-1.5 text-end font-medium">{{ t('education.counts.total') }}</th>
                            <th class="py-1.5 text-end font-medium">{{ t('education.counts.seats') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="level in groups" :key="level.level_id">
                            <tr v-for="section in level.sections" :key="section.section_id" class="border-t border-line">
                                <td class="py-1.5">{{ levelName(level.level_id) }}</td>
                                <td class="py-1.5">{{ section.name }}</td>
                                <td v-for="key in genders" :key="key" class="py-1.5 text-end tabular">{{ formatNumber(section.genders[key] ?? 0) }}</td>
                                <td class="py-1.5 text-end tabular">{{ formatNumber(section.total) }}</td>
                                <td class="py-1.5 text-end tabular text-muted">{{ section.capacity ? formatNumber(section.capacity) : '—' }}</td>
                            </tr>
                            <tr class="border-t border-line bg-surface-2 font-semibold">
                                <td class="py-1.5" colspan="2">{{ t('education.counts.class_total', { name: levelName(level.level_id) }) }}</td>
                                <td v-for="key in genders" :key="key" class="py-1.5 text-end tabular">{{ formatNumber(level.genders[key] ?? 0) }}</td>
                                <td class="py-1.5 text-end tabular">{{ formatNumber(level.total) }}</td>
                                <td />
                            </tr>
                        </template>
                    </tbody>
                </table>
            </section>
        </template>
    </PageFrame>
</template>
