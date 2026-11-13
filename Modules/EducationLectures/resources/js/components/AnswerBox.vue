<script setup>
import { computed, ref, watch } from 'vue';
import { FileText, Paperclip, Send, X } from 'lucide-vue-next';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import { confirmAction } from '@/lib/dialogs';
import { newOpId } from '@/lib/billing';
import { formatNumber } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { portalClassworkApi } from '../api';
import { acceptList, answerTone, sizeText } from '../lib';

/**
 * A student's answer to one homework in the portal: what the teacher said
 * (marks, comment, "do it again"), and while it may still change, the text
 * and files. A guardian sees the same, read-only. Files go up once the
 * text is sent; the server checks their size, kind and count again.
 */
const props = defineProps({
    homework: { type: Object, required: true },
    mayAnswer: Boolean,
    lateAllowed: Boolean,
    // From the answer's meta: the rules max_file_kb and max_files, and the file kinds taken.
    limits: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['changed']);

const answer = computed(() => props.homework.submission);
const maxKb = computed(() => props.limits.max_file_kb ?? 10240);
const open = computed(() => props.homework.status === 'published' && (!props.homework.past_due || props.lateAllowed));
const editable = computed(() => props.mayAnswer && open.value && (!answer.value || answer.value.status !== 'checked'));
const text = ref('');
const busy = ref(false);
const picker = ref(null);
let opId = newOpId();
watch(answer, (value) => {
    text.value = value?.body ?? '';
}, { immediate: true });

async function send() {
    busy.value = true;
    try {
        const body = { body: text.value.trim() || null, ...(answer.value ? { base_version: answer.value.version } : { op_id: opId }) };
        const { data } = await portalClassworkApi.submit(props.homework.id, body);
        opId = newOpId();
        toast.success(t(answer.value ? 'education_lectures.answer.changed' : 'education_lectures.answer.sent'));
        emit('changed', data);
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('education_lectures.conflict') : error.errors?.body?.[0] ?? error.message);
        if (error.code === 'version_conflict') emit('changed');
    } finally {
        busy.value = false;
    }
}

async function addFile(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    if (file.size > maxKb.value * 1024) {
        toast.error(t('education_lectures.files.too_big', { mb: Math.max(1, Math.floor(maxKb.value / 1024)) }));
        return;
    }
    busy.value = true;
    try {
        const { data } = await portalClassworkApi.addFile(props.homework.id, file);
        toast.success(t('education_lectures.files.added'));
        emit('changed', data);
    } catch (error) {
        toast.error(error.errors?.file?.[0] ?? error.message);
    } finally {
        busy.value = false;
    }
}

async function removeFile(file) {
    const yes = await confirmAction({ title: t('education_lectures.files.remove_title'), message: t('education_lectures.files.remove_text', { name: file.name }), confirmLabel: t('education_lectures.files.remove'), danger: true });
    if (!yes) return;
    try {
        const { data } = await portalClassworkApi.removeFile(props.homework.id, file.id);
        emit('changed', data);
    } catch (error) {
        toast.error(error.message);
    }
}
</script>

<template>
    <div class="mt-4 rounded-xl border border-line bg-subtle/50 p-3">
        <div class="mb-2 flex flex-wrap items-center gap-2">
            <h4 class="text-[13px] font-semibold text-fg">{{ t('education_lectures.answer.title') }}</h4>
            <AppBadge v-if="answer" :tone="answerTone(answer.status)" dot>{{ t(`education_lectures.answer_statuses.${answer.status}`) }}</AppBadge>
            <AppBadge v-if="answer?.is_late" tone="warn">{{ t('education_lectures.check.late') }}</AppBadge>
            <span v-if="answer?.status === 'checked' && answer.marks !== null" class="ms-auto text-[13px] font-semibold text-ok">
                {{ t('education_lectures.answer.marks', { marks: formatNumber(answer.marks), full: formatNumber(homework.full_marks ?? 0) }) }}
            </span>
        </div>
        <p v-if="answer?.comment" class="mb-2 rounded-lg bg-surface px-3 py-2 text-[13px] text-fg-2">{{ t('education_lectures.answer.teacher_said', { comment: answer.comment }) }}</p>

        <template v-if="editable">
            <label class="sr-only" :for="`answer-${homework.id}`">{{ t('education_lectures.answer.title') }}</label>
            <textarea :id="`answer-${homework.id}`" v-model="text" class="field-input min-h-24" maxlength="10000" :placeholder="t('education_lectures.answer.hint')" />
        </template>
        <p v-else-if="answer?.body" class="whitespace-pre-line break-words text-[13.5px] text-fg-2">{{ answer.body }}</p>
        <p v-else-if="!answer" class="text-[13px] text-muted">
            {{ !mayAnswer ? t('education_lectures.answer.none_yet') : homework.status === 'closed' ? t('education_lectures.answer.closed') : t('education_lectures.answer.too_late') }}
        </p>

        <div v-if="answer?.files.length" class="mt-2 flex flex-wrap gap-2">
            <span v-for="file in answer.files" :key="file.id" class="inline-flex max-w-full items-center gap-1 rounded-lg border border-line bg-surface ps-2.5 text-[12.5px]">
                <a :href="file.url" class="inline-flex min-w-0 items-center gap-1.5 py-1.5 text-fg" :aria-label="t('education_lectures.card.download', { name: file.name })">
                    <FileText class="size-4 shrink-0 text-brand-text" aria-hidden="true" /><span class="truncate">{{ file.name }}</span>
                    <span class="tabular shrink-0 text-faint">{{ sizeText(file.size_bytes, formatNumber) }}</span>
                </a>
                <button v-if="editable" type="button" class="grid size-8 place-items-center text-muted hover:text-bad" :aria-label="t('education_lectures.files.remove_named', { name: file.name })" @click="removeFile(file)">
                    <X class="size-3.5" aria-hidden="true" />
                </button>
                <span v-else class="pe-2.5" />
            </span>
        </div>

        <div v-if="editable" class="mt-3 flex flex-wrap gap-2">
            <AppButton variant="primary" :icon="Send" :loading="busy" @click="send">{{ answer ? t('education_lectures.answer.change') : t('education_lectures.answer.send') }}</AppButton>
            <AppButton v-if="answer && answer.files.length < (limits.max_files ?? 5)" :icon="Paperclip" :disabled="busy" @click="picker?.click()">{{ t('education_lectures.files.add') }}</AppButton>
            <p v-else class="self-center text-[12px] text-muted">{{ t('education_lectures.answer.files_after') }}</p>
            <input ref="picker" type="file" class="sr-only" tabindex="-1" :accept="acceptList(limits.file_types)" @change="addFile" />
        </div>
    </div>
</template>
