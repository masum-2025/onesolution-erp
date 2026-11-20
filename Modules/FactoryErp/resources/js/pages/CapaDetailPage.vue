<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Ban, CheckCheck, ClipboardCheck, RotateCcw, Save, ShieldCheck } from 'lucide-vue-next';
import { DateInput, PageFrame } from '@/ui';
import AppBadge from '@/components/AppBadge.vue';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { useResource } from '@/lib/useResource';
import { currentOrganization, session } from '@/lib/session';
import { formatDate, formatDateTime } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { factoryApi } from '../api';
import { useFactorySetup } from '../setup';
import { capaTone } from '../lib';

/**
 * One corrective action: the problem and the check it came from; while
 * open, the owner and QC write the root cause, the fix and how it is kept
 * from coming back, then mark it done. A manager who is not the owner
 * checks it and closes it, or sends it back (reopen); it can be cancelled
 * with a reason. Who did what and when is shown.
 */
const api = factoryApi(currentOrganization().id);
const setup = useFactorySetup();
const route = useRoute();
const item = useResource(() => api.capa(route.params.id));
const people = useResource(() => (setup.can('qc') ? api.capas({ status: 'open' }) : Promise.resolve({ meta: { people: [] } })));
const capa = computed(() => item.data.value?.data ?? null);
const day = (date) => formatDate(`${date}T00:00:00Z`, { dateStyle: 'medium', timeZone: 'UTC' });
const when = (iso) => (iso ? formatDateTime(iso) : '');

const form = reactive({ title: '', problem: '', root_cause: '', corrective: '', preventive: '', owner_id: '', due_on: '' });
watch(capa, (value) => {
    if (value) Object.assign(form, { title: value.title, problem: value.problem, root_cause: value.root_cause ?? '', corrective: value.corrective ?? '', preventive: value.preventive ?? '', owner_id: value.owner_id, due_on: value.due_on });
}, { immediate: true });
const editable = computed(() => capa.value?.status === 'open' && setup.can('qc'));
const canManage = computed(() => setup.can('manage'));
const isOwner = computed(() => capa.value?.owner_id === session.me?.user?.id);
const errors = ref({});
const busy = ref(false);

async function run(call, message) {
    busy.value = true;
    errors.value = {};
    try {
        item.data.value = await call();
        toast.success(message);
        return true;
    } catch (error) {
        errors.value = error.errors ?? {};
        toast.error(error.code === 'version_conflict' ? t('factory_erp.conflict') : error.message);
        if (error.code === 'version_conflict') item.reload();
        return false;
    } finally {
        busy.value = false;
    }
}
const text = (value) => (value.trim() === '' ? null : value.trim());
const save = () => run(() => api.updateCapa(capa.value.id, {
    base_version: capa.value.version, title: form.title.trim(), problem: form.problem.trim(), root_cause: text(form.root_cause), corrective: text(form.corrective),
    preventive: text(form.preventive), owner_id: form.owner_id, due_on: form.due_on,
}), t('factory_erp.capas.saved'));
const done = () => run(() => api.capaAction(capa.value.id, 'done', { base_version: capa.value.version, root_cause: text(form.root_cause), corrective: text(form.corrective), preventive: text(form.preventive) }),
    t('factory_erp.capas.done_saved'));

// Close, reopen or cancel: a dialog with a note or reason.
const acting = ref(null);
const note = ref('');
const needsNote = computed(() => acting.value === 'reopen' || acting.value === 'cancel');
async function act() {
    const body = { base_version: capa.value.version, ...(acting.value === 'cancel' ? { reason: note.value.trim() } : note.value.trim() ? { note: note.value.trim() } : {}) };
    if (await run(() => api.capaAction(capa.value.id, acting.value, body), t(`factory_erp.capas.${acting.value}_saved`))) acting.value = null;
}
const sourceText = computed(() => {
    const source = capa.value?.source;
    if (!source) return null;
    if (capa.value.source_kind === 'incoming') return t('factory_erp.capas.from_incoming', { number: source.number, date: day(source.date) });
    if (capa.value.source_kind === 'inline') return t('factory_erp.capas.from_inline', { line: source.line ?? '—', round: source.round, date: day(source.date) });
    return t('factory_erp.capas.from_inspection', { kind: t(`factory_erp.qc.${source.kind}`), order: source.order ?? '—', date: day(source.date) });
});
const sourceLink = computed(() => (capa.value?.source_kind === 'incoming' ? { name: 'fac-incoming-one', params: { id: capa.value.source_id } }
    : capa.value?.source_kind === 'inspection' && capa.value.source?.order_id ? { name: 'fac-order', params: { id: capa.value.source.order_id } } : null));
</script>

<template>
    <PageFrame guide="factory_erp.guide.capas" :title="capa ? `${capa.number} · ${capa.title}` : t('factory_erp.capas.title')" :description="t('factory_erp.capas.detail_text')" width="md">
        <SkeletonRows v-if="item.loading.value && !capa" :rows="6" />
        <ErrorState v-else-if="item.error.value" :error="item.error.value" @retry="item.reload()" />
        <template v-else-if="capa">
            <section class="card mb-5 flex flex-wrap items-center gap-3 p-4 text-[13.5px]">
                <AppBadge :tone="capaTone(capa)" dot>{{ t(`factory_erp.capas.statuses.${capa.overdue ? 'overdue' : capa.status}`) }}</AppBadge>
                <span>{{ t('factory_erp.capas.owner') }}: <strong>{{ capa.owner_name ?? '—' }}</strong></span>
                <span :class="capa.overdue ? 'font-semibold text-bad' : 'text-muted'">{{ t('factory_erp.capas.due', { date: day(capa.due_on) }) }}</span>
                <span class="text-muted">{{ t(`factory_erp.capas.sources.${capa.source_kind}`) }}</span>
                <p v-if="sourceText" class="w-full text-muted">
                    <RouterLink v-if="sourceLink" :to="sourceLink" class="text-brand underline">{{ sourceText }}</RouterLink>
                    <template v-else>{{ sourceText }}</template>
                </p>
                <p v-if="capa.close_note" class="w-full rounded-lg bg-subtle px-3 py-2">{{ t('factory_erp.capas.manager_note', { note: capa.close_note }) }}</p>
                <p v-if="capa.cancel_reason" class="w-full text-bad">{{ t('factory_erp.capas.cancelled_because', { reason: capa.cancel_reason }) }}</p>
            </section>

            <section class="card mb-5 grid gap-4 p-4">
                <AppField v-slot="{ id }" :label="t('factory_erp.capas.title_field')" :error="errors.title?.[0] ?? null">
                    <input :id="id" v-model="form.title" class="field-input" maxlength="160" :disabled="!editable" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.capas.problem')" :error="errors.problem?.[0] ?? null">
                    <textarea :id="id" v-model="form.problem" class="field-input min-h-20" maxlength="2000" :disabled="!editable" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.capas.root_cause')" :hint="t('factory_erp.capas.root_cause_hint')" :error="errors.root_cause?.[0] ?? null">
                    <textarea :id="id" v-model="form.root_cause" class="field-input min-h-20" maxlength="2000" :disabled="!editable" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.capas.corrective')" :hint="t('factory_erp.capas.corrective_hint')" :error="errors.corrective?.[0] ?? null">
                    <textarea :id="id" v-model="form.corrective" class="field-input min-h-20" maxlength="2000" :disabled="!editable" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('factory_erp.capas.preventive')" :hint="t('factory_erp.capas.preventive_hint')" :error="errors.preventive?.[0] ?? null">
                    <textarea :id="id" v-model="form.preventive" class="field-input min-h-20" maxlength="2000" :disabled="!editable" />
                </AppField>
                <div v-if="editable" class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('factory_erp.capas.owner')" :error="errors.owner_id?.[0] ?? null">
                        <select :id="id" v-model="form.owner_id" class="field-input">
                            <option v-for="person in people.data.value?.meta?.people ?? []" :key="person.id" :value="person.id">{{ person.name }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('factory_erp.capas.due_on')" :error="errors.due_on?.[0] ?? null">
                        <DateInput :id="id" v-model="form.due_on" not-past />
                    </AppField>
                </div>
                <div v-if="editable" class="flex flex-wrap gap-2">
                    <AppButton :icon="Save" :loading="busy" @click="save">{{ t('factory_erp.save') }}</AppButton>
                    <AppButton variant="primary" :icon="CheckCheck" :loading="busy" :disabled="!form.root_cause.trim() || !form.corrective.trim()" @click="done">{{ t('factory_erp.capas.mark_done') }}</AppButton>
                </div>
            </section>

            <section v-if="canManage && ['open', 'done'].includes(capa.status)" class="card mb-5 flex flex-wrap items-center gap-2 p-4">
                <template v-if="capa.status === 'done'">
                    <AppButton variant="primary" :icon="ShieldCheck" :disabled="isOwner" @click="acting = 'close'; note = ''">{{ t('factory_erp.capas.close') }}</AppButton>
                    <AppButton :icon="RotateCcw" @click="acting = 'reopen'; note = ''">{{ t('factory_erp.capas.reopen') }}</AppButton>
                </template>
                <AppButton variant="ghost" :icon="Ban" @click="acting = 'cancel'; note = ''">{{ t('factory_erp.capas.cancel') }}</AppButton>
                <p v-if="capa.status === 'done' && isOwner" class="w-full text-[12.5px] text-muted">{{ t('factory_erp.capas.owner_cannot_close') }}</p>
            </section>

            <section class="card p-4 text-[12.5px] text-muted">
                <ul class="grid gap-1">
                    <li>{{ t('factory_erp.capas.log_opened', { who: capa.created_by_name ?? '—', when: when(capa.created_at) }) }}</li>
                    <li v-if="capa.done_at">{{ t('factory_erp.capas.log_done', { who: capa.done_by_name ?? '—', when: when(capa.done_at) }) }}</li>
                    <li v-if="capa.closed_at">{{ t('factory_erp.capas.log_closed', { who: capa.closed_by_name ?? '—', when: when(capa.closed_at) }) }}</li>
                </ul>
            </section>
        </template>

        <AppDialog :open="acting !== null" :tone="acting === 'cancel' ? 'bad' : undefined" :confirm="acting === 'cancel'" :icon="acting === 'close' ? ShieldCheck : acting === 'reopen' ? RotateCcw : Ban"
            :title="acting ? t(`factory_erp.capas.${acting}_title`) : ''" :description="acting ? t(`factory_erp.capas.${acting}_text`) : ''" @close="acting = null">
            <AppField v-slot="{ id }" :label="acting === 'cancel' ? t('factory_erp.steps.reason') : t('factory_erp.capas.note')">
                <input :id="id" v-model="note" class="field-input" maxlength="500" />
            </AppField>
            <template #footer>
                <AppButton variant="ghost" @click="acting = null">{{ t('factory_erp.cancel') }}</AppButton>
                <AppButton :variant="acting === 'cancel' ? 'danger' : 'primary'" :loading="busy" :disabled="needsNote && note.trim().length < 3" @click="act">{{ acting ? t(`factory_erp.capas.${acting}`) : '' }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
