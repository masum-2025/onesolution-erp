<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Ban, ChevronLeft, ChevronRight, ExternalLink, ListChecks, PenLine, Plus, Video } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatNumber } from '@/lib/format';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { liveClassesApi } from '../api';
import { useLecturesSetup } from '../setup';
import { useListFilters } from '../filters';
import { useRowAction } from '../actions';
import { addDays, liveTone } from '../lib';
import LiveClassDialog from '../components/LiveClassDialog.vue';
import SectionSubjectFilter from '../components/SectionSubjectFilter.vue';

/**
 * Live classes a week at a time, by day: the time, subject and section,
 * the teacher, how many came, and the meeting link. Schedule, change or
 * cancel (with a reason) a class, and take attendance once it began.
 */
const api = liveClassesApi(currentOrganization().id);
const setup = useLecturesSetup();
const route = useRoute();
const router = useRouter();
const { section, subject, query } = useListFilters();

const from = computed(() => (typeof route.query.from === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(route.query.from) ? route.query.from : setup.today.value));
const to = computed(() => (from.value ? addDays(from.value, 6) : ''));
const goWeek = (days) => router.replace({ query: { ...route.query, from: addDays(from.value, days) } });

const list = useResource(() => (from.value
    ? api.list({ from: from.value, to: to.value, section_id: section.value, subject_id: subject.value, per_page: 100 })
    : Promise.resolve({ data: [], meta: {} })));
watch([query, from], () => list.reload());
const meta = computed(() => list.data.value?.meta ?? {});
const days = computed(() => {
    const groups = new Map();
    for (const item of list.data.value?.data ?? []) {
        if (item.class_on < from.value) continue;
        if (!groups.has(item.class_on)) groups.set(item.class_on, []);
        groups.get(item.class_on).push(item);
    }
    return [...groups.entries()].map(([day, items]) => ({ day, items }));
});
const day = (date, style = 'full') => formatDate(`${date}T00:00:00Z`, { dateStyle: style, timeZone: 'UTC' });
const host = (url) => {
    try {
        return new URL(url).hostname.replace(/^www\./, '');
    } catch {
        return '';
    }
};

const { busy, run } = useRowAction(() => list.reload());
const editing = ref(null);
const dialogOpen = ref(false);
function openNew() {
    editing.value = null;
    dialogOpen.value = true;
}
function saved() {
    dialogOpen.value = false;
    list.reload();
}

const cancelling = ref(null);
const reason = ref('');
async function cancel() {
    const live = cancelling.value;
    if (await run(live, () => api.cancel(live.id, live.version, reason.value.trim()), t('education_lectures.live.cancelled'))) cancelling.value = null;
}
</script>

<template>
    <PageFrame guide="education_lectures.guide.live" :guide-settings="{ name: 'module-settings', params: { module: 'education_lectures' } }" :title="t('education_lectures.live.title')" :description="t('education_lectures.live.text')" width="full">
        <template v-if="setup.can('post')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="openNew">{{ t('education_lectures.live.new') }}</AppButton>
        </template>

        <ErrorState v-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <template v-else>
            <SectionSubjectFilter v-model:section="section" v-model:subject="subject" />
            <div v-if="from" class="mb-4 flex items-center gap-2">
                <AppButton size="sm" variant="ghost" :icon="ChevronLeft" :aria-label="t('education_lectures.live.week_before')" @click="goWeek(-7)" />
                <p class="tabular text-[13.5px] font-medium text-fg">{{ day(from, 'medium') }} – {{ day(to, 'medium') }}</p>
                <AppButton size="sm" variant="ghost" :icon="ChevronRight" :aria-label="t('education_lectures.live.week_after')" @click="goWeek(7)" />
                <AppButton v-if="from !== setup.today.value" size="sm" variant="ghost" @click="router.replace({ query: { ...route.query, from: undefined } })">{{ t('education_lectures.live.this_week') }}</AppButton>
            </div>

            <SkeletonRows v-if="(list.loading.value || setup.loading.value) && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
            <div v-else-if="!days.length" class="card">
                <EmptyState :icon="Video" :title="t('education_lectures.live.empty_title')" :text="t(setup.can('post') ? 'education_lectures.live.empty_text_post' : 'education_lectures.live.empty_text')">
                    <AppButton v-if="setup.can('post') && setup.postable.value.length" variant="primary" :icon="Plus" @click="openNew">{{ t('education_lectures.live.new') }}</AppButton>
                </EmptyState>
            </div>
            <div v-else class="space-y-5">
                <section v-for="group in days" :key="group.day">
                    <h2 class="mb-2 text-[13px] font-semibold text-fg-2">{{ day(group.day) }}</h2>
                    <ul class="space-y-2">
                        <li v-for="live in group.items" :key="live.id" class="card flex flex-wrap items-start gap-3 p-4">
                            <span class="tabular w-24 shrink-0 text-[13.5px] font-semibold text-fg">{{ live.starts }}–{{ live.ends }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="text-[12px] font-medium text-brand-text">
                                    {{ meta.subjects?.[live.subject_id] ? textIn(meta.subjects[live.subject_id].name) : '—' }}
                                    <template v-if="meta.sections?.[live.section_id]"> · {{ textIn(meta.sections[live.section_id].level) }} {{ meta.sections[live.section_id].name }}</template>
                                </p>
                                <h3 class="text-[15px] font-semibold leading-snug text-fg">{{ live.title }}</h3>
                                <p class="mt-0.5 text-[12.5px] text-muted">
                                    <template v-if="live.teacher_id && meta.teachers?.[live.teacher_id]">{{ meta.teachers[live.teacher_id] }} · </template>
                                    {{ t('education_lectures.live.present_count', { count: formatNumber(live.present) }) }}
                                </p>
                                <p v-if="live.status === 'cancelled' && live.cancel_reason" class="mt-2 rounded-lg bg-bad-soft px-3 py-1.5 text-[12.5px] text-bad">{{ t('education_lectures.live.cancel_reason', { reason: live.cancel_reason }) }}</p>
                                <div class="mt-3 flex flex-wrap gap-2">
                                    <a v-if="live.join_url && live.status !== 'cancelled' && live.state !== 'over'" :href="live.join_url" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 rounded-lg border border-line bg-surface px-2.5 py-1.5 text-[12.5px] font-medium text-fg hover:border-brand/40">
                                        <Video class="size-4 text-brand-text" aria-hidden="true" />{{ t('education_lectures.live.open_link', { site: host(live.join_url) }) }}<ExternalLink class="size-3.5 text-faint" aria-hidden="true" />
                                    </a>
                                    <template v-if="live.may_change && live.status !== 'cancelled'">
                                        <AppButton v-if="live.state !== 'upcoming'" size="sm" variant="primary" :icon="ListChecks" :to="{ name: 'live-attendance', params: { id: live.id } }">{{ t('education_lectures.live.attendance') }}</AppButton>
                                        <template v-if="live.state !== 'over'">
                                            <AppButton size="sm" :icon="PenLine" @click="editing = live; dialogOpen = true">{{ t('education_lectures.actions.edit') }}</AppButton>
                                            <AppButton size="sm" variant="danger-soft" :icon="Ban" :loading="busy === live.id" @click="cancelling = live; reason = ''">{{ t('education_lectures.live.cancel') }}</AppButton>
                                        </template>
                                    </template>
                                </div>
                            </div>
                            <AppBadge :tone="liveTone(live.state)" dot>{{ t(`education_lectures.live.states.${live.state}`) }}</AppBadge>
                        </li>
                    </ul>
                </section>
            </div>
        </template>

        <LiveClassDialog :open="dialogOpen" :live-class="editing" :start="{ section_id: section, subject_id: subject }" @close="dialogOpen = false" @saved="saved" @conflict="dialogOpen = false; list.reload()" />

        <AppDialog :open="cancelling !== null" tone="bad" :icon="Ban" :title="t('education_lectures.live.cancel_title')" :description="t('education_lectures.live.cancel_text')" @close="cancelling = null">
            <AppField v-slot="{ id }" :label="t('core.words.reason')">
                <input :id="id" v-model="reason" class="field-input" maxlength="300" :placeholder="t('education_lectures.live.cancel_hint')" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="cancelling = null">{{ t('core.actions.cancel') }}</AppButton>
                <AppButton variant="danger" :disabled="reason.trim().length < 3" :loading="busy !== null" @click="cancel">{{ t('education_lectures.live.cancel') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
