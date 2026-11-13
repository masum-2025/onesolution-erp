<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { BarChart3, ClipboardList, Lock, PenLine, Plus, Send, Trash2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppTabs, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDateTime, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { onlineExamApi } from '../api';
import { useExamSetup } from '../setup';
import { marksText, nameOf, testTone } from '../lib';
import TestDialog from '../components/TestDialog.vue';

/**
 * Online tests at the unit: a teacher's own sections (and the tests they
 * set), every test for who manages. Set a test, change it, publish it
 * (students see it at its opening time), close it, delete a draft, and
 * open its results. The server checks every step again.
 */
const api = onlineExamApi(currentOrganization().id);
const setup = useExamSetup();
const route = useRoute();
const router = useRouter();
const tab = computed({
    get: () => (typeof route.query.tab === 'string' ? route.query.tab : 'all'),
    set: (value) => router.replace({ query: { ...route.query, tab: value === 'all' ? undefined : value, page: undefined } }),
});
const page = computed(() => Number(route.query.page ?? 1) || 1);
const list = useResource(() => api.tests({ ...(tab.value === 'all' ? {} : tab.value === 'mine' ? { mine: 1 } : { status: tab.value }), page: page.value, per_page: 20 }));
watch(() => [route.query.tab, route.query.page], () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const tabs = computed(() => ['all', ...(setup.can('write') ? ['mine', 'draft'] : []), 'published', 'closed'].map((key) => ({ key, label: t(`online_exam.tests.tabs.${key}`) })));

const editing = ref(null);
const dialogOpen = ref(false);
function open(test = null) {
    editing.value = test;
    dialogOpen.value = true;
}
watch([() => route.query.new, () => setup.data.value], ([value, data]) => {
    if (value && data) {
        open();
        router.replace({ query: { ...route.query, new: undefined } });
    }
}, { immediate: true });

const busy = ref(null);
async function run(test, action, done) {
    busy.value = test.id;
    try {
        await action();
        toast.success(done);
        list.reload();
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('online_exam.conflict') : error.message);
        list.reload();
    } finally {
        busy.value = null;
    }
}
async function publish(test) {
    const yes = await confirmAction({ title: t('online_exam.tests.publish_title'), message: t('online_exam.tests.publish_text', { title: test.title }), confirmLabel: t('online_exam.tests.publish') });
    if (yes) run(test, () => api.move(test.id, 'publish', test.version), t('online_exam.tests.published'));
}
async function close(test) {
    const yes = await confirmAction({ title: t('online_exam.tests.close_title'), message: t('online_exam.tests.close_text', { title: test.title }), confirmLabel: t('online_exam.tests.close'), danger: true });
    if (yes) run(test, () => api.move(test.id, 'close', test.version), t('online_exam.tests.closed'));
}
async function remove(test) {
    const yes = await confirmAction({ title: t('online_exam.tests.delete_title'), message: t('online_exam.tests.delete_text', { title: test.title }), confirmLabel: t('online_exam.actions.delete'), danger: true });
    if (yes) run(test, () => api.removeTest(test.id), t('online_exam.tests.deleted'));
}
const sectionNames = (test) => test.section_ids.map((id) => meta.value.sections?.[id]?.name).filter(Boolean).join(', ');
</script>

<template>
    <PageFrame guide="online_exam.guide.tests" :guide-settings="{ name: 'module-settings', params: { module: 'online_exam' } }" :title="t('online_exam.tests.title')" :description="t('online_exam.tests.text')" width="full">
        <template v-if="setup.can('write')" #actions>
            <AppButton :to="{ name: 'online-questions' }">{{ t('online_exam.questions.title') }}</AppButton>
            <AppButton variant="primary" :icon="Plus" @click="open()">{{ t('online_exam.tests.new') }}</AppButton>
        </template>

        <ErrorState v-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <template v-else>
            <div class="mb-4 overflow-x-auto"><AppTabs v-model="tab" :tabs="tabs" :label="t('online_exam.tests.title')" /></div>
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
            <div v-else-if="!rows.length" class="card">
                <EmptyState :icon="ClipboardList" :title="t('online_exam.tests.empty_title')" :text="t(setup.can('write') ? 'online_exam.tests.empty_text_write' : 'online_exam.tests.empty_text')">
                    <AppButton v-if="setup.can('write')" variant="primary" :icon="Plus" @click="open()">{{ t('online_exam.tests.new') }}</AppButton>
                </EmptyState>
            </div>
            <div v-else class="space-y-3">
                <article v-for="test in rows" :key="test.id" class="card p-4">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <h2 class="text-[15px] font-semibold text-fg">{{ test.title }}</h2>
                            <p class="mt-0.5 text-[12.5px] text-muted">
                                {{ nameOf(meta.levels?.[test.level_id]?.name) }} · {{ sectionNames(test) }} · {{ nameOf(meta.subjects?.[test.subject_id]?.name) }}
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <AppBadge v-if="test.is_open" tone="ok" dot>{{ t('online_exam.tests.open_now') }}</AppBadge>
                            <AppBadge :tone="testTone(test.status)">{{ t(`online_exam.statuses.${test.status}`) }}</AppBadge>
                        </div>
                    </div>
                    <p class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-[12.5px] text-fg-2">
                        <span>{{ t('online_exam.tests.window', { opens: formatDateTime(test.opens_at), closes: formatDateTime(test.closes_at) }) }}</span>
                        <span>{{ t('online_exam.tests.minutes_n', { n: formatNumber(test.minutes) }) }}</span>
                        <span>{{ t('online_exam.tests.full_marks', { marks: marksText(test.full_marks_centi) }) }}</span>
                        <span>{{ t('online_exam.tests.attempts_n', { n: formatNumber(test.max_attempts) }) }}</span>
                        <span v-if="test.question_mode === 'random'">{{ t('online_exam.tests.mode_random') }}</span>
                    </p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <AppButton v-if="test.status !== 'draft' && (test.may_change || setup.can('mark'))" size="sm" variant="primary" :icon="BarChart3" :to="{ name: 'online-results', params: { id: test.id } }">{{ t('online_exam.tests.results') }}</AppButton>
                        <template v-if="test.may_change">
                            <AppButton v-if="test.status === 'draft'" size="sm" variant="primary" :icon="Send" :loading="busy === test.id" @click="publish(test)">{{ t('online_exam.tests.publish') }}</AppButton>
                            <AppButton v-if="test.status !== 'closed'" size="sm" :icon="PenLine" @click="open(test)">{{ t('online_exam.actions.edit') }}</AppButton>
                            <AppButton v-if="test.status === 'published'" size="sm" :icon="Lock" :loading="busy === test.id" @click="close(test)">{{ t('online_exam.tests.close') }}</AppButton>
                            <AppButton v-if="test.status === 'draft'" size="sm" variant="danger-soft" :icon="Trash2" @click="remove(test)">{{ t('online_exam.actions.delete') }}</AppButton>
                        </template>
                    </div>
                </article>
                <ListPager :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
            </div>
        </template>

        <TestDialog :open="dialogOpen" :test="editing" @close="dialogOpen = false" @saved="dialogOpen = false; list.reload()" @conflict="dialogOpen = false; list.reload()" />
    </PageFrame>
</template>
