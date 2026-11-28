<script setup>
import { ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { AlertTriangle, Rocket } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, toast } from '@/ui';
import { api } from '@/lib/http';
import { t } from '@/lib/i18n';

/**
 * "Publish as an app" (VB-5a): sends the saved blueprint, as the editor shows
 * it, for another owner's approval. Problems the runtime has with it (blocks
 * it does not run yet, things a new version takes away) come back with their
 * places and also show in the editor's tabs.
 */
const props = defineProps({ open: Boolean, id: { type: String, required: true }, version: { type: Number, required: true } });
const emit = defineEmits(['close', 'problems', 'sent']);

const router = useRouter();
const note = ref('');
const busy = ref(false);
const problems = ref([]);
const sent = ref(null);

watch(() => props.open, (open) => {
    if (!open) return;
    note.value = '';
    problems.value = [];
    sent.value = null;
});

function toList() {
    emit('close');
    router.push('/partner/studio/publications');
}

async function send() {
    busy.value = true;
    problems.value = [];
    try {
        const response = await api(`/api/partner/studio/blueprints/${props.id}/publish`, { method: 'POST', body: { base_version: props.version, note: note.value || null } });
        sent.value = response.data;
        toast.success(response.message);
        emit('sent', response.data);
    } catch (caught) {
        problems.value = caught.data?.problems ?? [];
        if (problems.value.length) emit('problems', problems.value);
        toast.error(caught.message);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :title="t('studio.publish.title')" :description="t('studio.publish.text')" :icon="Rocket" @close="emit('close')">
        <div v-if="sent" class="grid gap-3">
            <p class="text-[13.5px] text-fg" role="status">{{ t('studio.publish.sent', { version: sent.version }) }}</p>
            <div class="flex justify-end gap-2">
                <AppButton @click="emit('close')">{{ t('studio.publish.close') }}</AppButton>
                <AppButton variant="primary" @click="toList">{{ t('studio.publish.to_list') }}</AppButton>
            </div>
        </div>
        <form v-else class="grid gap-4" @submit.prevent="send">
            <AppField :label="t('studio.publish.note')" :hint="t('studio.publish.note_hint')" v-slot="{ id }">
                <textarea :id="id" v-model="note" class="field-input min-h-24" maxlength="500" />
            </AppField>
            <div v-if="problems.length" class="rounded-xl border border-bad/40 p-3 text-[13px]" role="alert">
                <p class="flex items-center gap-2 font-medium"><AlertTriangle class="size-4 text-bad" aria-hidden="true" />{{ t('studio.publish.problems') }}</p>
                <ul class="mt-2 grid gap-1" dir="ltr">
                    <li v-for="(problem, index) in problems" :key="index"><code v-if="problem.path" class="me-1 text-[11.5px]">{{ problem.path }}</code>{{ problem.message }}</li>
                </ul>
            </div>
            <div class="flex justify-end gap-2">
                <AppButton @click="emit('close')">{{ t('studio.cancel') }}</AppButton>
                <AppButton type="submit" variant="primary" :icon="Rocket" :loading="busy">{{ t('studio.publish.go') }}</AppButton>
            </div>
        </form>
    </AppDialog>
</template>
