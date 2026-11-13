<script setup>
import { CircleCheck, CircleX } from 'lucide-vue-next';
import { AppBadge } from '@/ui';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { marksText } from '../lib';

/**
 * A finished try, question by question: the student's answer, the marks
 * it got and, when shown, the right answer and the explanation. With
 * "markable", a short answer gets a marks box (the teacher's screen).
 */
defineProps({
    paper: { type: Array, default: () => [] },
    markable: Boolean,
});
// question id -> typed marks
const marks = defineModel('marks', { type: Object, default: () => ({}) });

function answerText(item) {
    if (!item.answer) return '';
    if (item.type === 'true_false') return item.answer.text ? t(`online_exam.answer.${item.answer.text}`) : '';
    return item.answer.text ?? '';
}
const chosen = (item, optionId) => (item.answer?.option_ids ?? []).includes(optionId);
const isRight = (item, optionId) => (item.right?.option_ids ?? []).includes(optionId);
function setMarks(item, value) {
    marks.value = { ...marks.value, [item.question_id]: value };
}
</script>

<template>
    <ol class="space-y-3">
        <li v-for="(item, index) in paper" :key="item.question_id" class="rounded-xl border border-line p-3">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <p class="text-[12px] text-muted">{{ t('online_exam.take.question_n', { n: formatNumber(index + 1), count: formatNumber(paper.length) }) }} · {{ t(`online_exam.types.${item.type}`) }}</p>
                <AppBadge v-if="item.awarded_centi === null || item.awarded_centi === undefined" tone="warn">{{ t('online_exam.review.waiting') }}</AppBadge>
                <AppBadge v-else :tone="item.is_correct === true ? 'ok' : item.is_correct === false ? 'bad' : 'neutral'">
                    {{ t('online_exam.review.got', { got: marksText(item.awarded_centi), of: marksText(item.marks_centi) }) }}
                </AppBadge>
            </div>
            <p class="mt-1 whitespace-pre-line text-[14px] text-fg">{{ item.body }}</p>
            <img v-if="item.image_url" :src="item.image_url" :alt="t('online_exam.questions.image')" class="mt-2 max-h-48 rounded-lg" loading="lazy" />

            <ul v-if="item.options.length" class="mt-2 space-y-1">
                <li
                    v-for="option in item.options"
                    :key="option.id"
                    class="flex items-center gap-2 rounded-lg px-2 py-1 text-[13px]"
                    :class="isRight(item, option.id) ? 'bg-ok-soft text-ok' : chosen(item, option.id) ? 'bg-bad-soft text-bad' : 'text-fg-2'"
                >
                    <CircleCheck v-if="isRight(item, option.id)" class="size-4 shrink-0" :aria-label="t('online_exam.answer.right')" />
                    <CircleX v-else-if="chosen(item, option.id)" class="size-4 shrink-0" :aria-label="t('online_exam.answer.wrong')" />
                    <span v-else class="size-4 shrink-0" aria-hidden="true" />
                    <span>{{ option.body }}</span>
                    <span v-if="chosen(item, option.id)" class="ms-auto text-[11.5px] font-medium">{{ t('online_exam.review.chosen') }}</span>
                </li>
            </ul>
            <p v-else class="mt-2 rounded-lg bg-subtle px-3 py-2 text-[13px]" :class="answerText(item) ? 'text-fg' : 'italic text-muted'">
                {{ answerText(item) || t('online_exam.review.no_answer') }}
            </p>
            <p v-if="item.right?.value !== null && item.right?.value !== undefined" class="mt-1 text-[12.5px] text-ok">{{ t('online_exam.answer.right_is', { answer: t(item.right.value ? 'online_exam.answer.true' : 'online_exam.answer.false') }) }}</p>
            <p v-if="item.right?.accepted?.length" class="mt-1 text-[12.5px] text-ok">{{ t('online_exam.answer.right_is', { answer: item.right.accepted.join(' / ') }) }}</p>
            <p v-if="item.explanation" class="mt-1 text-[12.5px] text-fg-2">{{ t('online_exam.review.explanation', { text: item.explanation }) }}</p>

            <label v-if="markable && item.type === 'short' && item.answer" class="mt-2 flex items-center gap-2 text-[13px]">
                <span>{{ t('online_exam.review.give_marks', { of: marksText(item.marks_centi) }) }}</span>
                <input class="field-input tabular w-24" inputmode="decimal" :value="marks[item.question_id] ?? ''" @input="setMarks(item, $event.target.value)" />
            </label>
        </li>
    </ol>
</template>
