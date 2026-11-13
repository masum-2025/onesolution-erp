<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ChevronLeft, ChevronRight, Clock, CloudOff, Play, Send, TriangleAlert } from 'lucide-vue-next';
import { AppBadge, AppButton, EmptyState, ErrorState, PageFrame, SkeletonRows, confirmAction, newOpId, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { readTabNote, writeTabNote } from '@/lib/storage';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { portalExamApi } from '../api';
import { clockText, marksText, nameOf } from '../lib';

/**
 * Taking a test in the portal, one question at a time (a phone first).
 *
 * - Start (or go on): the server fixes the paper and the time; the clock
 *   here counts down from the seconds it gave, so a wrong phone clock does
 *   not matter.
 * - Every answer is saved by itself, with an op_id and a counter (seq):
 *   on a weak network unsent answers wait here (and in this tab, if the
 *   page is reloaded) and are sent again on their own; the server keeps
 *   the newest.
 * - At zero the test is handed in by itself. Opened on another device,
 *   this one stops and says so.
 */
const route = useRoute();
const router = useRouter();
const testId = route.params.test;

// What the test is, before starting.
const list = useResource(() => portalExamApi.list(null));
const info = computed(() => (list.data.value?.data ?? []).find((test) => test.id === testId) ?? null);
const subjects = computed(() => list.data.value?.meta?.subjects ?? {});

const attempt = ref(null);
const key = ref('');
const starting = ref(false);
const stopped = ref('');
const answers = reactive({});
const seqs = {};
const pending = reactive({});
const sending = ref(false);
const offlineNow = ref(false);
const index = ref(0);
const secondsLeft = ref(0);
let deadline = 0;
let ticker = null;
let retry = null;
const noteKey = () => `oex.pending.${attempt.value?.id}`;

async function start() {
    starting.value = true;
    try {
        const { data } = await portalExamApi.start(testId);
        attempt.value = data;
        key.value = data.key;
        for (const item of data.paper) {
            answers[item.question_id] = item.answer ? { option_ids: item.answer.option_ids ?? [], text: item.answer.text ?? '' } : { option_ids: [], text: '' };
            seqs[item.question_id] = item.answer?.seq ?? 0;
        }
        // Answers this tab had not sent yet (a reload on a weak network).
        try {
            for (const row of JSON.parse(readTabNote(noteKey()) ?? '[]')) {
                if (row.seq > (seqs[row.question_id] ?? 0)) {
                    answers[row.question_id] = { option_ids: row.option_ids ?? [], text: row.text ?? '' };
                    seqs[row.question_id] = row.seq;
                    pending[row.question_id] = row;
                }
            }
        } catch {
            // A damaged note is ignored: the server has every answer it took.
        }
        deadline = Date.now() + data.seconds_left * 1000;
        tick();
        ticker = setInterval(tick, 1000);
        retry = setInterval(flush, 5000);
        flush();
    } catch (error) {
        toast.error(error.message);
        list.reload();
    } finally {
        starting.value = false;
    }
}

function tick() {
    secondsLeft.value = Math.max(0, Math.round((deadline - Date.now()) / 1000));
    if (secondsLeft.value === 0 && attempt.value && !stopped.value) handIn(true);
}

// Saving answers one by one.
const paper = computed(() => attempt.value?.paper ?? []);
const current = computed(() => paper.value[index.value] ?? null);
const isAnswered = (item) => (answers[item.question_id]?.option_ids?.length ?? 0) > 0 || (answers[item.question_id]?.text ?? '').trim() !== '';
const unanswered = computed(() => paper.value.filter((item) => !isAnswered(item)).length);
const unsent = computed(() => Object.keys(pending).length);
const typingTimers = {};

function queue(item, value, wait = 0) {
    answers[item.question_id] = value;
    clearTimeout(typingTimers[item.question_id]);
    typingTimers[item.question_id] = setTimeout(() => {
        seqs[item.question_id] = (seqs[item.question_id] ?? 0) + 1;
        pending[item.question_id] = {
            question_id: item.question_id, seq: seqs[item.question_id], op_id: newOpId(),
            ...(item.options.length ? { option_ids: [...value.option_ids] } : { text: value.text }),
        };
        keepNote();
        flush();
    }, wait);
}
function keepNote() {
    if (attempt.value) writeTabNote(noteKey(), JSON.stringify(Object.values(pending)));
}

async function flush() {
    if (sending.value || stopped.value || !attempt.value) return;
    sending.value = true;
    try {
        for (const row of Object.values(pending)) {
            try {
                await portalExamApi.answer(attempt.value.id, { key: key.value, ...row });
                offlineNow.value = false;
                if (pending[row.question_id]?.seq === row.seq) delete pending[row.question_id];
                keepNote();
            } catch (error) {
                if (error.code === 'network' || error.status === 429 || !error.status || error.status >= 500) {
                    offlineNow.value = true;
                    return;
                }
                if (error.code === 'session_moved' || error.code === 'time_over') {
                    stop(error.code, error.message);
                    return;
                }
                // Anything else (a refused answer): drop it and say why; the student answers again.
                delete pending[row.question_id];
                keepNote();
                toast.error(error.message);
            }
        }
    } finally {
        sending.value = false;
    }
}

function stop(code, message) {
    stopped.value = code;
    clearInterval(ticker);
    clearInterval(retry);
    if (code === 'time_over') {
        toast.error(message);
        router.replace({ name: 'online-test-result', params: { attempt: attempt.value.id } });
    }
}

async function handIn(byTime = false) {
    if (!byTime) {
        const yes = await confirmAction({
            title: t('online_exam.take.submit_title'),
            message: unanswered.value ? t('online_exam.take.submit_unanswered', { n: formatNumber(unanswered.value) }) : t('online_exam.take.submit_text'),
            confirmLabel: t('online_exam.take.submit'),
        });
        if (!yes) return;
    }
    await flush();
    if (unsent.value && !byTime) {
        toast.error(t('online_exam.take.unsent_wait'));
        return;
    }
    try {
        await portalExamApi.submit(attempt.value.id, key.value);
        writeTabNote(noteKey(), '[]');
        stopped.value = 'done';
        clearInterval(ticker);
        clearInterval(retry);
        toast.success(t('online_exam.take.submitted'));
        router.replace({ name: 'online-test-result', params: { attempt: attempt.value.id } });
    } catch (error) {
        if (error.code === 'session_moved') stop('session_moved');
        else toast.error(error.message);
    }
}

function choose(item, optionId) {
    const now = answers[item.question_id]?.option_ids ?? [];
    const next = item.type === 'single' ? [optionId] : now.includes(optionId) ? now.filter((id) => id !== optionId) : [...now, optionId];
    queue(item, { option_ids: next, text: '' });
}

const online = () => flush();
window.addEventListener('online', online);
onBeforeUnmount(() => {
    clearInterval(ticker);
    clearInterval(retry);
    window.removeEventListener('online', online);
});
watch(index, () => window.scrollTo?.({ top: 0 }));
const warnTime = computed(() => secondsLeft.value > 0 && secondsLeft.value <= 60);
</script>

<template>
    <PageFrame guide="online_exam.guide.take" :title="attempt?.test?.title ?? info?.title ?? t('online_exam.take.title')" :description="info ? nameOf(subjects[info.subject_id]?.name) : ''" width="md">
        <!-- Before starting: what the test is. -->
        <template v-if="!attempt">
            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="3" />
            <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
            <div v-else-if="!info" class="card">
                <EmptyState :icon="TriangleAlert" :title="t('online_exam.take.not_found')" :text="t('online_exam.take.not_found_text')">
                    <AppButton :to="{ name: 'online-tests-portal' }">{{ t('online_exam.portal.title') }}</AppButton>
                </EmptyState>
            </div>
            <section v-else class="card p-5">
                <ul class="space-y-1.5 text-[14px] text-fg-2">
                    <li>{{ t('online_exam.tests.minutes_n', { n: formatNumber(info.minutes) }) }} · {{ t('online_exam.tests.full_marks', { marks: marksText(info.full_marks_centi) }) }}</li>
                    <li>{{ t('online_exam.portal.tries_left', { n: formatNumber(info.attempts_left), max: formatNumber(info.max_attempts) }) }}</li>
                    <li v-if="info.negative_percent" class="text-warn">{{ t('online_exam.portal.negative', { n: formatNumber(info.negative_percent) }) }}</li>
                    <li>{{ t('online_exam.take.before_1') }}</li>
                    <li>{{ t('online_exam.take.before_2') }}</li>
                </ul>
                <AppButton v-if="info.state === 'open' || info.state === 'in_progress'" class="mt-4" variant="primary" :icon="Play" :loading="starting" @click="start">
                    {{ info.state === 'in_progress' ? t('online_exam.portal.continue') : t('online_exam.portal.start') }}
                </AppButton>
                <p v-else class="mt-4 rounded-xl bg-subtle px-4 py-3 text-[13px] text-fg-2">{{ t(`online_exam.take.cannot.${info.state}`) }}</p>
            </section>
        </template>

        <!-- Opened on another device. -->
        <div v-else-if="stopped === 'session_moved'" class="card">
            <EmptyState :icon="TriangleAlert" :title="t('online_exam.take.moved_title')" :text="t('online_exam.take.moved_text')">
                <AppButton variant="primary" @click="stopped = ''; attempt = null; start()">{{ t('online_exam.take.take_back') }}</AppButton>
            </EmptyState>
        </div>

        <!-- Taking it. -->
        <template v-else>
            <div class="sticky top-0 z-10 -mx-4 mb-3 flex items-center justify-between gap-2 border-b border-line bg-surface px-4 py-2 sm:mx-0 sm:rounded-xl sm:border">
                <span class="inline-flex items-center gap-1.5 tabular text-[16px] font-semibold" :class="warnTime ? 'text-bad' : 'text-fg'" role="timer" :aria-label="t('online_exam.take.time_left')">
                    <Clock class="size-4" aria-hidden="true" />{{ clockText(secondsLeft) }}
                </span>
                <span class="text-[12.5px]" aria-live="polite">
                    <AppBadge v-if="offlineNow" tone="warn" :icon="CloudOff">{{ t('online_exam.take.offline', { n: formatNumber(unsent) }) }}</AppBadge>
                    <span v-else-if="unsent" class="text-muted">{{ t('online_exam.take.saving') }}</span>
                    <span v-else class="text-ok">{{ t('online_exam.take.saved') }}</span>
                </span>
                <AppButton size="sm" variant="primary" :icon="Send" @click="handIn()">{{ t('online_exam.take.submit') }}</AppButton>
            </div>

            <details v-if="attempt.instruction" class="card mb-3 p-3 text-[13px]">
                <summary class="cursor-pointer font-medium text-fg">{{ attempt.instruction.title }}</summary>
                <p class="mt-2 whitespace-pre-line text-fg-2">{{ attempt.instruction.body }}</p>
            </details>

            <section v-if="current" class="card p-4">
                <p class="text-[12px] text-muted">
                    {{ t('online_exam.take.question_n', { n: formatNumber(index + 1), count: formatNumber(paper.length) }) }} ·
                    {{ t('online_exam.words.marks', { marks: marksText(current.marks_centi) }) }} · {{ t(`online_exam.types.${current.type}`) }}
                </p>
                <p class="mt-2 whitespace-pre-line text-[16px] leading-relaxed text-fg">{{ current.body }}</p>
                <img v-if="current.image_url" :src="current.image_url" :alt="t('online_exam.questions.image')" class="mt-3 max-h-64 rounded-lg" />

                <div v-if="current.options.length" class="mt-4 space-y-2" role="group" :aria-label="t('online_exam.take.choose')">
                    <label v-for="option in current.options" :key="option.id" class="flex cursor-pointer items-center gap-3 rounded-xl border px-3 py-3 text-[15px]" :class="answers[current.question_id]?.option_ids?.includes(option.id) ? 'border-brand bg-brand-soft' : 'border-line'">
                        <input :type="current.type === 'single' ? 'radio' : 'checkbox'" :name="current.question_id" class="size-5 shrink-0" :checked="answers[current.question_id]?.option_ids?.includes(option.id)" @change="choose(current, option.id)" />
                        <span>{{ option.body }}</span>
                    </label>
                    <p v-if="current.type === 'multi'" class="text-[12.5px] text-muted">{{ t('online_exam.take.multi_hint') }}</p>
                </div>
                <div v-else-if="current.type === 'true_false'" class="mt-4 grid grid-cols-2 gap-2">
                    <button v-for="value in ['true', 'false']" :key="value" type="button" class="rounded-xl border px-3 py-3 text-[15px] font-medium" :class="answers[current.question_id]?.text === value ? 'border-brand bg-brand-soft text-fg' : 'border-line text-fg-2'" :aria-pressed="answers[current.question_id]?.text === value" @click="queue(current, { option_ids: [], text: value })">
                        {{ t(`online_exam.answer.${value}`) }}
                    </button>
                </div>
                <input v-else-if="current.type === 'fill_blank'" class="field-input mt-4 text-[15px]" maxlength="2000" :value="answers[current.question_id]?.text" :aria-label="t('online_exam.take.your_answer')" :placeholder="t('online_exam.take.your_answer')" @input="queue(current, { option_ids: [], text: $event.target.value }, 800)" />
                <textarea v-else class="field-input mt-4 min-h-32 text-[15px]" maxlength="2000" :value="answers[current.question_id]?.text" :aria-label="t('online_exam.take.your_answer')" :placeholder="t('online_exam.take.your_answer')" @input="queue(current, { option_ids: [], text: $event.target.value }, 800)" />

                <div class="mt-4 flex justify-between gap-2">
                    <AppButton :icon="ChevronLeft" :disabled="index === 0" @click="index--">{{ t('core.actions.previous') }}</AppButton>
                    <AppButton v-if="index < paper.length - 1" variant="primary" @click="index++">{{ t('core.actions.next') }}<ChevronRight class="size-4" aria-hidden="true" /></AppButton>
                    <AppButton v-else variant="primary" :icon="Send" @click="handIn()">{{ t('online_exam.take.submit') }}</AppButton>
                </div>
            </section>

            <nav class="mt-3 flex flex-wrap gap-1.5" :aria-label="t('online_exam.take.all_questions')">
                <button
                    v-for="(item, at) in paper"
                    :key="item.question_id"
                    type="button"
                    class="tabular size-9 rounded-lg border text-[13px] font-medium"
                    :class="[at === index ? 'border-brand ring-2 ring-brand/40' : 'border-line', pending[item.question_id] ? 'bg-warn-soft text-warn' : isAnswered(item) ? 'bg-ok-soft text-ok' : 'text-fg-2']"
                    :aria-current="at === index ? 'step' : undefined"
                    :aria-label="t('online_exam.take.go_to', { n: formatNumber(at + 1) })"
                    @click="index = at"
                >
                    {{ formatNumber(at + 1) }}
                </button>
            </nav>
            <p class="mt-2 text-[12px] text-muted">{{ t('online_exam.take.legend') }}</p>
        </template>
    </PageFrame>
</template>
