<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { CircleCheck, CircleHelp, PenLine, Plus, Search, Trash2 } from 'lucide-vue-next';
import { AppBadge, AppButton, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { onlineExamApi } from '../api';
import { useExamSetup } from '../setup';
import { marksText, nameOf } from '../lib';
import QuestionDialog from '../components/QuestionDialog.vue';

/**
 * The question bank: questions of the classes and subjects the person
 * teaches (who manages: all), filtered by class, subject, difficulty and
 * type, or found by a word. Write, change, switch off or delete an unused
 * one. The filters stay in the address.
 */
const api = onlineExamApi(currentOrganization().id);
const setup = useExamSetup();
const route = useRoute();
const router = useRouter();
const read = (key) => (typeof route.query[key] === 'string' ? route.query[key] : '');
const filter = (key, clears = []) => computed({
    get: () => read(key),
    set: (value) => router.replace({ query: { ...route.query, [key]: value || undefined, page: undefined, ...Object.fromEntries(clears.map((name) => [name, undefined])) } }),
});
const level = filter('class', ['subject']);
const subject = filter('subject');
const difficulty = filter('difficulty');
const type = filter('type');
const search = ref(read('q'));
const page = computed(() => Number(route.query.page ?? 1) || 1);

const list = useResource(() => api.questions({
    level_id: level.value || undefined, subject_id: subject.value || undefined, difficulty: difficulty.value || undefined, type: type.value || undefined,
    search: read('q') || undefined, page: page.value, per_page: 20,
}));
watch(() => route.query, () => list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
let typing = null;
watch(search, (value) => {
    clearTimeout(typing);
    typing = setTimeout(() => router.replace({ query: { ...route.query, q: value.trim() || undefined, page: undefined } }), 350);
});

const editing = ref(null);
const dialogOpen = ref(false);
function open(question = null) {
    editing.value = question;
    dialogOpen.value = true;
}
async function remove(question) {
    const yes = await confirmAction({ title: t('online_exam.questions.delete_title'), message: t('online_exam.questions.delete_text'), confirmLabel: t('online_exam.actions.delete'), danger: true });
    if (!yes) return;
    try {
        await api.removeQuestion(question.id);
        toast.success(t('online_exam.questions.deleted'));
        list.reload();
    } catch (error) {
        toast.error(error.message);
    }
}
const levelName = (id) => nameOf(meta.value.levels?.[id]?.name);
const subjectName = (id) => nameOf(meta.value.subjects?.[id]?.name);
</script>

<template>
    <PageFrame guide="online_exam.guide.questions" :guide-settings="{ name: 'module-settings', params: { module: 'online_exam' } }" :title="t('online_exam.questions.title')" :description="t('online_exam.questions.text')" width="full">
        <template v-if="setup.can('write')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="open()">{{ t('online_exam.questions.new') }}</AppButton>
        </template>

        <ErrorState v-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <template v-else>
            <div class="mb-4 grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
                <select v-model="level" class="field-input" :aria-label="t('online_exam.fields.class')">
                    <option value="">{{ t('online_exam.filters.all_classes') }}</option>
                    <option v-for="item in setup.levels.value" :key="item.id" :value="item.id">{{ nameOf(item.name) }}</option>
                </select>
                <select v-model="subject" class="field-input" :disabled="!level" :aria-label="t('online_exam.fields.subject')">
                    <option value="">{{ t('online_exam.filters.all_subjects') }}</option>
                    <option v-for="item in setup.subjectsFor(level)" :key="item.id" :value="item.id">{{ nameOf(item.name) }}</option>
                </select>
                <select v-model="difficulty" class="field-input" :aria-label="t('online_exam.questions.difficulty')">
                    <option value="">{{ t('online_exam.filters.any_difficulty') }}</option>
                    <option v-for="value in ['easy', 'medium', 'hard']" :key="value" :value="value">{{ t(`online_exam.difficulty.${value}`) }}</option>
                </select>
                <select v-model="type" class="field-input" :aria-label="t('online_exam.questions.type')">
                    <option value="">{{ t('online_exam.filters.any_type') }}</option>
                    <option v-for="value in ['single', 'multi', 'true_false', 'fill_blank', 'short']" :key="value" :value="value">{{ t(`online_exam.types.${value}`) }}</option>
                </select>
                <label class="relative">
                    <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                    <input v-model="search" type="search" class="field-input ps-9" maxlength="100" :placeholder="t('online_exam.filters.search')" :aria-label="t('online_exam.filters.search')" />
                </label>
            </div>

            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="5" />
            <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
            <div v-else-if="!rows.length" class="card">
                <EmptyState :icon="CircleHelp" :title="t('online_exam.questions.empty_title')" :text="t('online_exam.questions.empty_text')">
                    <AppButton v-if="setup.can('write')" variant="primary" :icon="Plus" @click="open()">{{ t('online_exam.questions.new') }}</AppButton>
                </EmptyState>
            </div>
            <div v-else class="space-y-3">
                <article v-for="question in rows" :key="question.id" class="card p-4" :class="question.is_active ? '' : 'opacity-70'">
                    <div class="flex flex-wrap items-center gap-1.5 text-[12px]">
                        <AppBadge tone="brand">{{ t(`online_exam.types.${question.type}`) }}</AppBadge>
                        <AppBadge>{{ t(`online_exam.difficulty.${question.difficulty}`) }}</AppBadge>
                        <span class="text-muted">{{ levelName(question.level_id) }} · {{ subjectName(question.subject_id) }} · {{ t('online_exam.words.marks', { marks: marksText(question.marks_centi) }) }}</span>
                        <AppBadge v-if="!question.is_active">{{ t('online_exam.words.off') }}</AppBadge>
                        <AppBadge v-if="question.used" tone="outline">{{ t('online_exam.questions.in_use') }}</AppBadge>
                    </div>
                    <p class="mt-2 whitespace-pre-line text-[14.5px] text-fg">{{ question.body }}</p>
                    <img v-if="question.image_url" :src="question.image_url" :alt="t('online_exam.questions.image')" class="mt-2 max-h-40 rounded-lg" loading="lazy" />
                    <ul v-if="question.options.length" class="mt-2 grid gap-1 sm:grid-cols-2">
                        <li v-for="option in question.options" :key="option.id" class="flex items-center gap-1.5 text-[13px]" :class="option.is_correct ? 'font-medium text-ok' : 'text-fg-2'">
                            <CircleCheck v-if="option.is_correct" class="size-4 shrink-0" :aria-label="t('online_exam.answer.right')" />
                            <span v-else class="size-4 shrink-0" aria-hidden="true" />{{ option.body }}
                        </li>
                    </ul>
                    <p v-else-if="question.type === 'true_false'" class="mt-2 text-[13px] text-ok">{{ t('online_exam.answer.right_is', { answer: t(question.correct_value ? 'online_exam.answer.true' : 'online_exam.answer.false') }) }}</p>
                    <p v-else-if="question.type === 'fill_blank'" class="mt-2 text-[13px] text-ok">{{ t('online_exam.answer.right_is', { answer: question.accepted.join(' / ') }) }}</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <AppButton size="sm" :icon="PenLine" @click="open(question)">{{ t('online_exam.actions.edit') }}</AppButton>
                        <AppButton v-if="!question.used" size="sm" variant="danger-soft" :icon="Trash2" @click="remove(question)">{{ t('online_exam.actions.delete') }}</AppButton>
                    </div>
                </article>
                <ListPager :page="page" :pages="meta.last_page ?? 1" @go="(to) => router.replace({ query: { ...route.query, page: to > 1 ? to : undefined } })" />
            </div>
        </template>

        <QuestionDialog :open="dialogOpen" :question="editing" :start="{ level_id: level, subject_id: subject }" @close="dialogOpen = false; list.reload()" @saved="(data) => { if (editing) { dialogOpen = false; list.reload(); } }" @conflict="dialogOpen = false; list.reload()" />
    </PageFrame>
</template>
