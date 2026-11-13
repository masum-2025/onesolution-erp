<script setup>
import { computed, ref, watch } from 'vue';
import { Search } from 'lucide-vue-next';
import { AppBadge, ErrorState, SkeletonRows } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { onlineExamApi } from '../api';
import { centiInput, marksText, toCenti } from '../lib';

/**
 * Picking a test's questions from the bank (switched-on questions of its
 * class and subject): tick a question to add it; its marks in this test
 * start as the question's own and can be changed. The order of ticking is
 * the order on the paper (the test may shuffle it).
 */
const props = defineProps({
    levelId: { type: String, default: '' },
    subjectId: { type: String, default: '' },
    disabled: Boolean,
});
// [{ question_id, marks_centi }]
const picked = defineModel({ type: Array, default: () => [] });
const api = onlineExamApi(currentOrganization().id);
const search = ref('');

const bank = useResource(() => (props.levelId && props.subjectId
    ? api.questions({ level_id: props.levelId, subject_id: props.subjectId, active: 1, search: search.value.trim() || undefined, per_page: 100 })
    : Promise.resolve({ data: [] })));
let typing = null;
watch(search, () => {
    clearTimeout(typing);
    typing = setTimeout(() => bank.reload(), 350);
});
watch(() => [props.levelId, props.subjectId], () => bank.reload());
const rows = computed(() => bank.data.value?.data ?? []);

const chosen = computed(() => new Map(picked.value.map((item) => [item.question_id, item])));
const marksTyped = ref({});
function toggle(question) {
    if (chosen.value.has(question.id)) picked.value = picked.value.filter((item) => item.question_id !== question.id);
    else picked.value = [...picked.value, { question_id: question.id, marks_centi: question.marks_centi }];
}
function setMarks(question, text) {
    marksTyped.value = { ...marksTyped.value, [question.id]: text };
    const centi = toCenti(text);
    if (centi > 0) picked.value = picked.value.map((item) => (item.question_id === question.id ? { ...item, marks_centi: centi } : item));
}
const total = computed(() => picked.value.reduce((sum, item) => sum + (item.marks_centi ?? 0), 0));
</script>

<template>
    <div class="rounded-xl border border-line p-3">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <p class="text-[13px] font-medium text-fg">{{ t('online_exam.picker.chosen', { count: formatNumber(picked.length), marks: marksText(total) }) }}</p>
            <label class="relative w-full sm:w-60">
                <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted" aria-hidden="true" />
                <input v-model="search" type="search" class="field-input ps-9" :placeholder="t('online_exam.filters.search')" :aria-label="t('online_exam.filters.search')" />
            </label>
        </div>
        <p v-if="!levelId || !subjectId" class="text-[13px] text-muted">{{ t('online_exam.picker.pick_class_first') }}</p>
        <SkeletonRows v-else-if="bank.loading.value && !bank.data.value" :rows="3" />
        <ErrorState v-else-if="bank.error.value" :error="bank.error.value" @retry="bank.reload()" />
        <p v-else-if="!rows.length" class="text-[13px] text-muted">{{ t('online_exam.picker.empty') }}</p>
        <ul v-else class="max-h-80 space-y-1.5 overflow-y-auto">
            <li v-for="question in rows" :key="question.id" class="flex items-start gap-2 rounded-lg px-2 py-1.5" :class="chosen.has(question.id) ? 'bg-brand-soft' : ''">
                <input type="checkbox" class="mt-1 size-4 shrink-0" :checked="chosen.has(question.id)" :disabled="disabled" :aria-label="t('online_exam.picker.add', { question: question.body.slice(0, 60) })" @change="toggle(question)" />
                <div class="min-w-0 flex-1">
                    <p class="line-clamp-2 text-[13.5px] text-fg">{{ question.body }}</p>
                    <p class="mt-0.5 flex flex-wrap gap-1 text-[11.5px]">
                        <AppBadge tone="brand">{{ t(`online_exam.types.${question.type}`) }}</AppBadge>
                        <AppBadge>{{ t(`online_exam.difficulty.${question.difficulty}`) }}</AppBadge>
                    </p>
                </div>
                <input
                    v-if="chosen.has(question.id)"
                    class="field-input tabular w-20 shrink-0"
                    inputmode="decimal"
                    :disabled="disabled"
                    :value="marksTyped[question.id] ?? centiInput(chosen.get(question.id).marks_centi)"
                    :aria-label="t('online_exam.picker.marks')"
                    @input="setMarks(question, $event.target.value)"
                />
            </li>
        </ul>
    </div>
</template>
