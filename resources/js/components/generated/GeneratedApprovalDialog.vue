<script setup>
import { computed, ref, watch } from 'vue';
import { History } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { api } from '@/lib/http';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * The approval block of a generated module: deciding on a record (approve
 * with an optional note, turn down with a note the maker reads) and the
 * record's decisions (who, when, what, the note). The server checks who may
 * decide (never the maker or the one who sent it) and that a note is there.
 */
const props = defineProps({
    open: Boolean,
    // 'decide' (a step with a note) or 'history' (the decisions).
    mode: { type: String, default: 'history' },
    title: { type: String, default: '' },
    base: { type: String, required: true },
    record: { type: Object, default: null },
    step: { type: Object, default: null },
    stepLabel: { type: String, default: '' },
    noteRequired: Boolean,
    statusLabel: { type: Function, required: true },
});
const emit = defineEmits(['close', 'done']);

const note = ref('');
const noteError = ref('');
const busy = ref(false);
const state = ref({ loading: true, error: null, items: [] });
const tones = { approved: 'ok', auto: 'ok', rejected: 'bad' };

async function load() {
    state.value = { loading: true, error: null, items: [] };
    try {
        state.value = { loading: false, error: null, items: (await api(`${props.base}/${props.record.id}/decisions`)).data };
    } catch (error) {
        state.value = { loading: false, error, items: [] };
    }
}
watch(() => props.open, (open) => {
    if (!open || !props.record) return;
    note.value = '';
    noteError.value = '';
    if (props.mode === 'history') load();
});

const canSend = computed(() => !props.noteRequired || note.value.trim().length > 0);
async function decide() {
    if (!canSend.value) {
        noteError.value = t('generated.note_needed');
        return;
    }
    busy.value = true;
    noteError.value = '';
    try {
        await api(`${props.base}/${props.record.id}/steps/${props.step.name}`, { method: 'POST', body: { base_version: props.record.version, note: note.value.trim() || null } });
        toast.success(t('generated.step_done'));
        emit('done');
    } catch (error) {
        noteError.value = error.errors?.note?.[0] ?? '';
        if (!noteError.value) toast.error(error.code === 'version_conflict' ? t('generated.conflict') : error.message);
        if (!noteError.value) emit('done');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" size="md" :title="mode === 'decide' ? t('generated.step_title', { step: stepLabel }) : t('generated.decisions_of', { name: title })" @close="emit('close')">
        <template v-if="mode === 'decide'">
            <p class="mb-3 text-[13.5px] text-muted">{{ title }}</p>
            <label for="approval-note" class="mb-1 block text-[13px] font-medium text-fg">
                {{ noteRequired ? t('generated.note_why') : t('generated.note_optional') }}
            </label>
            <textarea id="approval-note" v-model="note" class="field-input min-h-24 w-full" maxlength="500" :aria-invalid="noteError ? 'true' : 'false'" :aria-describedby="noteError ? 'approval-note-error' : undefined" />
            <p v-if="noteError" id="approval-note-error" class="mt-2 text-[13px] text-bad" role="alert">{{ noteError }}</p>
        </template>
        <template v-else>
            <SkeletonRows v-if="state.loading" :rows="3" />
            <ErrorState v-else-if="state.error" :error="state.error" @retry="load()" />
            <EmptyState v-else-if="!state.items.length" :icon="History" :title="t('generated.no_decisions')" />
            <ol v-else class="divide-y divide-line">
                <li v-for="item in state.items" :key="item.id" class="py-2.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <StatusBadge :status="item.outcome" :tones="tones">{{ t(`generated.outcome.${item.outcome}`) }}</StatusBadge>
                        <span class="text-[13px] text-muted">{{ statusLabel(item.from_status) }} → {{ statusLabel(item.to_status) }}</span>
                    </div>
                    <p class="mt-1 text-[13px] text-muted">{{ item.decided_by_name ?? t('generated.someone') }} · <time :datetime="item.created_at">{{ formatDateTime(item.created_at) }}</time></p>
                    <p v-if="item.note" class="mt-1 whitespace-pre-line break-words text-[13.5px] text-fg">{{ item.note }}</p>
                </li>
            </ol>
        </template>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ mode === 'decide' ? t('generated.cancel') : t('generated.close') }}</AppButton>
            <AppButton v-if="mode === 'decide'" :variant="noteRequired ? 'danger' : 'primary'" :loading="busy" @click="decide">{{ stepLabel }}</AppButton>
        </template>
    </AppDialog>
</template>
