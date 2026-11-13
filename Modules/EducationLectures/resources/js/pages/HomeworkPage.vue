<script setup>
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ClipboardCheck, Lock, LockOpen, NotebookPen, Paperclip, PenLine, Plus, Send, Trash2, Undo2, X } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppTabs from '@/components/AppTabs.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { confirmAction } from '@/lib/dialogs';
import { formatDate, formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { homeworkApi } from '../api';
import { useLecturesSetup } from '../setup';
import { useListFilters } from '../filters';
import { useRowAction } from '../actions';
import { acceptList, fileFits, homeworkTone } from '../lib';
import LectureCard from '../components/LectureCard.vue';
import HomeworkDialog from '../components/HomeworkDialog.vue';
import ListPager from '../components/ListPager.vue';
import SectionSubjectFilter from '../components/SectionSubjectFilter.vue';

/**
 * Homework at the unit: a teacher's own sections (and what they gave),
 * everything for who manages. Each shows how many answered, are late and
 * wait to be checked. Give, change, add files, publish, close or open
 * again, withdraw (with a reason) or delete a draft, and open the
 * checking screen. The server checks every step again.
 */
const api = homeworkApi(currentOrganization().id);
const setup = useLecturesSetup();
const router = useRouter();
const { section, subject, tab, page, goPage, query } = useListFilters();

const list = useResource(() => api.list({
    section_id: section.value, subject_id: subject.value, page: page.value, per_page: 20,
    ...(tab.value === 'to_check' ? { to_check: 1 } : tab.value === 'all' ? {} : { status: tab.value }),
}));
watch(query, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const tabs = computed(() => ['all', 'to_check', ...(setup.can('post') ? ['draft'] : []), 'published', 'closed', 'withdrawn']
    .map((key) => ({ key, label: t(`education_lectures.homework.tabs.${key}`) })));

const { busy, run } = useRowAction(() => list.reload());
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });

// Giving and changing.
const editing = ref(null);
const dialogOpen = ref(false);
function openNew() {
    editing.value = null;
    dialogOpen.value = true;
}
watch([() => query.value.new, () => setup.data.value], ([value, data]) => {
    if (value && data) {
        openNew();
        router.replace({ query: { ...query.value, new: undefined } });
    }
}, { immediate: true });
function saved() {
    dialogOpen.value = false;
    list.reload();
}

const move = (homework, step) => run(homework, () => api.move(homework.id, step, homework.version), t(`education_lectures.homework.done.${step}`));
async function removeDraft(homework) {
    const yes = await confirmAction({ title: t('education_lectures.homework.delete_title'), message: t('education_lectures.actions.delete_text', { title: homework.title }), confirmLabel: t('education_lectures.actions.delete'), danger: true });
    if (yes) run(homework, () => api.remove(homework.id), t('education_lectures.actions.deleted'));
}
async function removeFile(homework, file) {
    const yes = await confirmAction({ title: t('education_lectures.files.remove_title'), message: t('education_lectures.files.remove_text', { name: file.name }), confirmLabel: t('education_lectures.files.remove'), danger: true });
    if (yes) run(homework, () => api.removeFile(homework.id, file.id), t('education_lectures.files.removed'));
}

// Files: size checked here, content on the server.
const picker = ref(null);
const pickingFor = ref(null);
function pickFile(homework) {
    pickingFor.value = homework;
    picker.value?.click();
}
function filePicked(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file || !pickingFor.value) return;
    if (!fileFits(file, setup.rules.value)) {
        toast.error(t('education_lectures.files.too_big', { mb: Math.max(1, Math.floor((setup.rules.value.max_file_kb ?? 10240) / 1024)) }));
        return;
    }
    run(pickingFor.value, () => api.addFile(pickingFor.value.id, file), t('education_lectures.files.added'));
}

// Withdrawing (with a reason).
const withdrawing = ref(null);
const reason = ref('');
async function withdraw() {
    const homework = withdrawing.value;
    if (await run(homework, () => api.withdraw(homework.id, homework.version, reason.value.trim()), t('education_lectures.homework.done.withdraw'))) withdrawing.value = null;
}
</script>

<template>
    <PageFrame guide="education_lectures.guide.homework" :guide-settings="{ name: 'module-settings', params: { module: 'education_lectures' } }" :title="t('education_lectures.homework.title')" :description="t('education_lectures.homework.text')" width="full">
        <template v-if="setup.can('post')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="openNew">{{ t('education_lectures.homework.new') }}</AppButton>
        </template>

        <ErrorState v-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <template v-else>
            <SectionSubjectFilter v-model:section="section" v-model:subject="subject" />
            <div class="mb-4 overflow-x-auto"><AppTabs v-model="tab" :tabs="tabs" :label="t('education_lectures.homework.title')" /></div>

            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
            <div v-else-if="!rows.length" class="card">
                <EmptyState :icon="NotebookPen" :title="t('education_lectures.homework.empty_title')" :text="t(setup.can('post') ? 'education_lectures.homework.empty_text_post' : 'education_lectures.homework.empty_text')">
                    <AppButton v-if="setup.can('post') && setup.postable.value.length" variant="primary" :icon="Plus" @click="openNew">{{ t('education_lectures.homework.new') }}</AppButton>
                </EmptyState>
            </div>
            <div v-else class="space-y-3">
                <LectureCard v-for="homework in rows" :key="homework.id" :lecture="homework" :names="meta" show-status date-field="given_on" status-key="homework.statuses" :tone="homeworkTone">
                    <template #when>
                        · <span :class="homework.past_due ? 'text-warn' : ''">{{ t('education_lectures.homework.due', { date: day(homework.due_on) }) }}</span>
                        <template v-if="homework.full_marks"> · {{ t('education_lectures.homework.marks_of', { marks: formatNumber(homework.full_marks) }) }}</template>
                    </template>
                    <template v-if="homework.counts && homework.status !== 'draft'" #after>
                        <p class="mt-3 flex flex-wrap gap-1.5 text-[12px]">
                            <span class="rounded-lg bg-subtle px-2 py-1 text-fg-2">{{ t('education_lectures.homework.counts.submitted', { count: formatNumber(homework.counts.submitted), students: formatNumber(homework.counts.students) }) }}</span>
                            <span v-if="homework.counts.to_check" class="rounded-lg bg-warn-soft px-2 py-1 font-medium text-warn">{{ t('education_lectures.homework.counts.to_check', { count: formatNumber(homework.counts.to_check) }) }}</span>
                            <span v-if="homework.counts.checked" class="rounded-lg bg-ok-soft px-2 py-1 text-ok">{{ t('education_lectures.homework.counts.checked', { count: formatNumber(homework.counts.checked) }) }}</span>
                            <span v-if="homework.counts.late" class="rounded-lg bg-subtle px-2 py-1 text-muted">{{ t('education_lectures.homework.counts.late', { count: formatNumber(homework.counts.late) }) }}</span>
                        </p>
                    </template>
                    <template v-if="homework.may_change && homework.status !== 'withdrawn'">
                        <AppButton v-if="homework.status === 'draft'" size="sm" variant="primary" :icon="Send" :loading="busy === homework.id" @click="move(homework, 'publish')">{{ t('education_lectures.actions.publish') }}</AppButton>
                        <AppButton v-else size="sm" variant="primary" :icon="ClipboardCheck" :to="{ name: 'homework-check', params: { id: homework.id } }">{{ t('education_lectures.homework.check') }}</AppButton>
                        <AppButton size="sm" :icon="PenLine" @click="editing = homework; dialogOpen = true">{{ t('education_lectures.actions.edit') }}</AppButton>
                        <AppButton v-if="homework.files.length < (setup.rules.value.max_files ?? 5)" size="sm" :icon="Paperclip" @click="pickFile(homework)">{{ t('education_lectures.files.add') }}</AppButton>
                        <AppButton v-if="homework.status === 'published'" size="sm" :icon="Lock" :loading="busy === homework.id" @click="move(homework, 'close')">{{ t('education_lectures.homework.close') }}</AppButton>
                        <AppButton v-if="homework.status === 'closed'" size="sm" :icon="LockOpen" :loading="busy === homework.id" @click="move(homework, 'reopen')">{{ t('education_lectures.homework.reopen') }}</AppButton>
                        <AppButton v-if="homework.status !== 'draft'" size="sm" variant="danger-soft" :icon="Undo2" @click="withdrawing = homework; reason = ''">{{ t('education_lectures.actions.withdraw') }}</AppButton>
                        <AppButton v-else size="sm" variant="danger-soft" :icon="Trash2" @click="removeDraft(homework)">{{ t('education_lectures.actions.delete') }}</AppButton>
                        <span v-if="homework.files.length" class="flex basis-full flex-wrap gap-1.5 pt-1">
                            <button v-for="file in homework.files" :key="file.id" type="button" class="inline-flex items-center gap-1 rounded-full bg-subtle px-2 py-0.5 text-[11.5px] text-muted hover:text-bad" :aria-label="t('education_lectures.files.remove_named', { name: file.name })" @click="removeFile(homework, file)">
                                <X class="size-3" aria-hidden="true" />{{ file.name }}
                            </button>
                        </span>
                    </template>
                </LectureCard>
                <ListPager :page="page" :pages="meta.last_page ?? 1" @go="goPage" />
            </div>
        </template>

        <input ref="picker" type="file" class="sr-only" tabindex="-1" :accept="acceptList(setup.data.value?.file_types)" @change="filePicked" />
        <HomeworkDialog :open="dialogOpen" :homework="editing" :start="{ section_id: section, subject_id: subject }" @close="dialogOpen = false" @saved="saved" @conflict="dialogOpen = false; list.reload()" />

        <AppDialog :open="withdrawing !== null" tone="bad" :icon="Undo2" :title="t('education_lectures.homework.withdraw_title')" :description="t('education_lectures.homework.withdraw_text')" @close="withdrawing = null">
            <AppField v-slot="{ id }" :label="t('core.words.reason')">
                <input :id="id" v-model="reason" class="field-input" maxlength="300" :placeholder="t('education_lectures.actions.reason_hint')" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="withdrawing = null">{{ t('core.actions.cancel') }}</AppButton>
                <AppButton variant="danger" :disabled="reason.trim().length < 3" :loading="busy !== null" @click="withdraw">{{ t('education_lectures.actions.withdraw') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
