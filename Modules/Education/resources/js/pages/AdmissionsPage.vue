<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ChevronLeft, ChevronRight, FilePlus, FileText, Globe, Handshake, ListOrdered, Search, X } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { formatDate } from '@/lib/format';
import { currentOrganization } from '@/lib/session';
import { textIn } from '@/lib/texts';
import { t } from '@/lib/i18n';
import { educationApi } from '../api';
import { useEducationSetup } from '../setup';
import { ADMISSION_STATUSES, admissionTone, phoneText, scoreText } from '../lib';
import { formatMoney } from '@/lib/format';
import AppSegmented from '@/components/AppSegmented.vue';
import ApplicationDialog from '../components/ApplicationDialog.vue';
import StudentAvatar from '../components/StudentAvatar.vue';

/**
 * Applications of this unit and below (education.admit): by status in tabs
 * with counts, searched by number, name or phone, filtered by program. New
 * applications from here or the header "New" menu (?new=1).
 */
const org = currentOrganization();
const education = educationApi(org.id);
const setup = useEducationSetup();
const route = useRoute();
const router = useRouter();
const STATUSES = ADMISSION_STATUSES;

const search = ref(route.query.q ?? '');
const status = ref(STATUSES.includes(route.query.status) ? route.query.status : 'all');
const programId = ref(route.query.program ?? '');
// EDU-3b: one admission round, and its merit list (scored applications, highest first).
const roundId = ref(route.query.round ?? '');
const view = ref(route.query.view === 'merit' && route.query.round ? 'merit' : 'list');
const page = ref(Number(route.query.page) || 1);

const rounds = useResource(() => education.rounds());
const roundOptions = computed(() => rounds.data.value?.data ?? []);
const merit = computed(() => view.value === 'merit' && roundId.value !== '');
const query = (number, perPage) => ({
    q: search.value.trim(), status: status.value === 'all' ? '' : status.value, program_id: programId.value, round_id: roundId.value,
    ...(merit.value ? { sort: 'merit' } : {}), page: number, per_page: perPage,
});
const list = useResource(() => education.admissions(query(page.value, 25)));
const admissions = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? null);
const counts = computed(() => meta.value?.counts ?? {});
const filtering = computed(() => search.value.trim() !== '' || programId.value !== '' || roundId.value !== '');
/** Place on the merit list (across pages). */
const rank = (index) => ((meta.value?.page ?? 1) - 1) * 25 + index + 1;
const feeDue = (admission) => (admission.fee_due_minor > 0 ? formatMoney({ amount: admission.fee_due_minor, currency: roundOptions.value.find((round) => round.id === admission.round_id)?.currency ?? setup.data.value?.currency }) : '');
const tabs = computed(() => [
    { key: 'all', label: t('education.admissions.all'), count: Object.values(counts.value).reduce((sum, count) => sum + count, 0) },
    ...STATUSES.map((key) => ({ key, label: t(`education.admission_statuses.${key}`), count: counts.value[key] ?? 0 })),
]);

let timer = null;
watch([search, programId], () => {
    clearTimeout(timer);
    timer = setTimeout(() => go(1), 300);
});
watch([status, roundId, view], () => {
    if (!roundId.value) view.value = 'list';
    go(1);
});
onBeforeUnmount(() => clearTimeout(timer));

function go(to) {
    page.value = to;
    router.replace({
        query: {
            ...(search.value.trim() ? { q: search.value.trim() } : {}),
            ...(status.value !== 'all' ? { status: status.value } : {}),
            ...(programId.value ? { program: programId.value } : {}),
            ...(roundId.value ? { round: roundId.value } : {}),
            ...(merit.value ? { view: 'merit' } : {}),
            ...(page.value > 1 ? { page: page.value } : {}),
        },
    });
    list.reload();
}

const adding = ref(route.query.new === '1');
// Opened from a website enquiry: its details come in the page's history state (never in the address or server logs).
const prefill = ref(window.history.state?.prefill ?? null);
function closeAdding() {
    adding.value = false;
    prefill.value = null;
    if (route.query.new) router.replace({ query: { ...route.query, new: undefined } });
}
function saved(admission) {
    adding.value = false;
    router.push({ name: 'education-admission', params: { id: admission.id } });
}

const placeText = (admission) => (admission.level_id ? setup.levelText(admission.level_id) : t('education.admissions.no_place'));
const guardianPhone = (admission) => admission.applicant?.guardians?.find((guardian) => guardian.is_primary)?.phone ?? admission.applicant?.guardians?.[0]?.phone ?? admission.applicant?.phone;

// Export and print: every application of the tab and search (not only this page).
const exported = computed(() => ({
    module: 'education',
    page: 'education.admissions',
    columns: [
        ...(merit.value ? [{ key: 'rank', label: t('education.admissions.rank'), value: (admission) => String(admission.rank ?? '') }, { key: 'score', label: t('education.admissions.score'), value: (admission) => scoreText(admission.test_score_centi) }] : []),
        { key: 'number', label: t('education.export.number') },
        { key: 'applicant', label: t('education.export.name'), value: (admission) => admission.applicant?.name ?? '' },
        { key: 'place', label: t('education.export.place'), value: (admission) => placeText(admission) },
        { key: 'phone', label: t('education.export.phone'), value: (admission) => phoneText(guardianPhone(admission)) },
        { key: 'created_at', label: t('education.export.applied_on'), value: (admission) => formatDate(admission.created_at) },
        { key: 'status', label: t('education.export.status'), value: (admission) => t(`education.admission_statuses.${admission.status}`) },
    ],
    fetchAll: async (maxRows) => (await fetchPages((number) => education.admissions(query(number, 100)), maxRows)).map((admission, index) => ({ ...admission, rank: index + 1 })),
}));
</script>

<template>
    <PageFrame guide="education.guide.admissions" :guide-settings="{ name: 'module-settings', params: { module: 'education' } }" :title="t('education.admissions.title')" :description="t('education.admissions.text')" width="full" :export="exported">
        <template #actions>
            <AppButton variant="primary" :icon="FilePlus" :disabled="!setup.ready.value" @click="adding = true">{{ t('education.admissions.new') }}</AppButton>
        </template>

        <div class="mb-4 overflow-x-auto print:hidden"><AppTabs v-model="status" :tabs="tabs" :label="t('education.admissions.title')" /></div>

        <div class="mb-5 flex flex-col gap-3 print:hidden sm:flex-row sm:items-end">
            <AppField v-slot="{ id }" :label="t('education.admissions.search')" sr-only-label class="flex-1">
                <div class="relative">
                    <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-faint" aria-hidden="true" />
                    <input :id="id" v-model="search" type="search" class="field-input ps-9" :placeholder="t('education.admissions.search')" autocomplete="off" />
                </div>
            </AppField>
            <AppField v-slot="{ id }" :label="t('education.students.filters.program')" sr-only-label class="sm:w-56">
                <select :id="id" v-model="programId" class="field-input">
                    <option value="">{{ t('education.students.filters.all_programs') }}</option>
                    <option v-for="item in setup.data.value?.programs ?? []" :key="item.id" :value="item.id">{{ textIn(item.name) }}</option>
                </select>
            </AppField>
            <AppField v-if="roundOptions.length" v-slot="{ id }" :label="t('education.admissions.round')" sr-only-label class="sm:w-56">
                <select :id="id" v-model="roundId" class="field-input">
                    <option value="">{{ t('education.admissions.all_rounds') }}</option>
                    <option v-for="item in roundOptions" :key="item.id" :value="item.id">{{ textIn(item.name) }}</option>
                </select>
            </AppField>
            <AppSegmented
                v-if="roundId"
                v-model="view"
                :label="t('education.admissions.view')"
                :options="[{ value: 'list', label: t('education.admissions.view_list'), icon: FileText }, { value: 'merit', label: t('education.admissions.view_merit'), icon: ListOrdered }]"
            />
            <AppButton v-if="filtering" variant="ghost" :icon="X" @click="search = ''; programId = ''; roundId = ''">{{ t('education.students.filters.clear') }}</AppButton>
        </div>
        <p v-if="merit" class="mb-4 rounded-xl bg-subtle px-4 py-3 text-[12.5px] text-muted print:hidden">{{ t('education.admissions.merit_hint') }}</p>

        <section class="card">
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="6" avatar />
            <ErrorState v-else-if="list.error.value" compact :error="list.error.value" @retry="list.reload()" />
            <EmptyState
                v-else-if="!admissions.length"
                :icon="FileText"
                :title="merit ? t('education.admissions.merit_empty_title') : filtering || status !== 'all' ? t('education.admissions.none_title') : t('education.admissions.empty_title')"
                :text="merit ? t('education.admissions.merit_empty_text') : filtering || status !== 'all' ? t('education.admissions.none_text') : t('education.admissions.empty_text')"
                compact
            >
                <AppButton v-if="!filtering && status === 'all' && setup.ready.value" variant="primary" :icon="FilePlus" @click="adding = true">{{ t('education.admissions.new') }}</AppButton>
            </EmptyState>
            <template v-else>
                <header class="border-b border-line px-4 py-2.5 text-[12.5px] text-muted sm:px-5">{{ t('education.admissions.count', { count: meta?.total ?? admissions.length }) }}</header>
                <ul class="divide-y divide-line">
                    <li v-for="(admission, index) in admissions" :key="admission.id">
                        <RouterLink :to="{ name: 'education-admission', params: { id: admission.id } }" class="flex items-center gap-3.5 px-4 py-3 transition hover:bg-subtle/60 sm:px-5">
                            <span v-if="merit" class="tabular w-8 shrink-0 text-center text-[15px] font-semibold text-fg" :aria-label="t('education.admissions.rank')">{{ rank(index) }}</span>
                            <StudentAvatar :name="admission.applicant?.name ?? '?'" />
                            <span class="min-w-0 flex-1">
                                <span class="flex items-center gap-2 truncate text-[14px] font-medium text-fg">
                                    <span class="truncate">{{ admission.applicant?.name || '—' }}</span>
                                    <Handshake v-if="admission.source === 'crm'" class="size-3.5 shrink-0 text-muted" :aria-label="t('education.admissions.from_crm')" />
                                    <Globe v-if="admission.source === 'online'" class="size-3.5 shrink-0 text-muted" :aria-label="t('education.admissions.from_online')" />
                                    <AppBadge v-if="admission.fee_due_minor > 0" tone="warn" class="shrink-0">{{ t('education.admissions.fee_due', { amount: feeDue(admission) }) }}</AppBadge>
                                </span>
                                <span class="mt-0.5 block truncate text-[12.5px] text-muted">
                                    <span class="font-mono" dir="ltr">{{ admission.number }}</span> · {{ placeText(admission) }}
                                    <template v-if="guardianPhone(admission)"> · <span dir="ltr">{{ phoneText(guardianPhone(admission)) }}</span></template>
                                </span>
                            </span>
                            <span v-if="merit" class="tabular shrink-0 text-[14px] font-semibold text-fg" :aria-label="t('education.admissions.score')">{{ scoreText(admission.test_score_centi) }}</span>
                            <span v-else class="hidden shrink-0 text-[12px] text-faint md:block">{{ t('education.admissions.applied_on', { date: formatDate(admission.created_at) }) }}</span>
                            <AppBadge :tone="admissionTone(admission.status)" dot class="shrink-0">{{ t(`education.admission_statuses.${admission.status}`) }}</AppBadge>
                        </RouterLink>
                    </li>
                </ul>
            </template>
            <footer v-if="meta && meta.last_page > 1" class="flex items-center justify-between border-t border-line px-5 py-3 print:hidden">
                <span class="tabular text-[12.5px] text-muted">{{ t('education.admissions.page', { page: meta.page, pages: meta.last_page }) }}</span>
                <div class="flex gap-2">
                    <AppButton size="sm" :icon="ChevronLeft" :disabled="meta.page <= 1" @click="go(meta.page - 1)">{{ t('core.actions.previous') }}</AppButton>
                    <AppButton size="sm" :icon-end="ChevronRight" :disabled="meta.page >= meta.last_page" @click="go(meta.page + 1)">{{ t('core.actions.next') }}</AppButton>
                </div>
            </footer>
        </section>

        <ApplicationDialog :open="adding" :prefill="prefill" @close="closeAdding" @saved="saved" />
    </PageFrame>
</template>
