<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Award, Ban, Check, Globe, Pencil, Plus, X } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSegmented, AppSwitch, DateInput, EmptyState, ErrorState, ListPager, PageFrame, SkeletonRows, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { fetchPages } from '@/lib/pageExport';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { recognitionApi } from '../api';
import { useRecognitionSetup } from '../setup';
import { fieldErrors, nameOf, statusTone, yearRange } from '../lib';
import AwardDialog from '../components/AwardDialog.vue';

/**
 * Awards given (newest first), waiting ones on their own tab: give one
 * (?new=1), change its words, cancel it, approve or refuse someone else's
 * cash award, put it on the website (with the consent the rule asks for).
 * ?view=report shows the year's awards by kind, month and person.
 */
const api = recognitionApi(currentOrganization().id);
const setup = useRecognitionSetup();
const route = useRoute();
const router = useRouter();
const setQuery = (patch) => router.replace({ query: { ...route.query, ...patch } });

const view = computed({
    get: () => (route.query.view === 'report' ? 'report' : 'list'),
    set: (value) => setQuery({ view: value === 'report' ? 'report' : undefined, page: undefined }),
});
const status = computed({
    get: () => (typeof route.query.status === 'string' ? route.query.status : 'all'),
    set: (value) => setQuery({ status: value === 'all' ? undefined : value, page: undefined }),
});
const search = ref(typeof route.query.q === 'string' ? route.query.q : '');
let timer = null;
watch(search, (value) => {
    clearTimeout(timer);
    timer = setTimeout(() => setQuery({ q: value.trim() || undefined, page: undefined }), 300);
});
const typeId = computed({
    get: () => (typeof route.query.type === 'string' ? route.query.type : ''),
    set: (value) => setQuery({ type: value || undefined, page: undefined }),
});
const page = computed(() => Number(route.query.page ?? 1) || 1);
const query = () => ({ status: status.value === 'all' ? undefined : status.value, q: route.query.q || undefined, award_type_id: typeId.value || undefined, page: page.value });
const list = useResource(() => api.awards(query()));
watch(() => [route.query.status, route.query.q, route.query.type, route.query.page], () => view.value === 'list' && list.reload());
const rows = computed(() => list.data.value?.data ?? []);
const meta = computed(() => list.data.value?.meta ?? {});
const money = (amount, currency) => formatMoney({ amount, currency });

// "Give an award" (?new=1 from the header's New menu) and "Change".
const giving = ref(typeof route.query.new === 'string' ? null : undefined);
watch(() => route.query.new, (value) => {
    if (value) giving.value = null;
});
function closeGiving() {
    giving.value = undefined;
    if (route.query.new) setQuery({ new: undefined });
}
function saved() {
    closeGiving();
    list.reload();
}

// Approve or refuse a waiting cash award; cancel a given one.
const acting = ref(null);
const action = ref('approve');
const note = ref('');
const noteError = ref('');
const sending = ref(false);
function act(row, kind) {
    acting.value = row;
    action.value = kind;
    note.value = '';
    noteError.value = '';
}
async function sendAction() {
    if (action.value !== 'approve' && note.value.trim().length < 3) {
        noteError.value = t('recognition.decide.note_needed');
        return;
    }
    sending.value = true;
    try {
        const id = acting.value.id;
        if (action.value === 'approve') await api.approve(id, note.value.trim());
        else if (action.value === 'reject') await api.reject(id, note.value.trim());
        else await api.cancel(id, note.value.trim());
        toast.success(t(`recognition.decide.done_${action.value}`));
        acting.value = null;
        list.reload();
    } catch (error) {
        toast.error(error.message);
    } finally {
        sending.value = false;
    }
}

// On or off the website, with how the person agreed when the office took it.
const webbing = ref(null);
const webShow = ref(false);
const consentNote = ref('');
const webErrors = ref({});
const webSaving = ref(false);
function openWeb(row) {
    webbing.value = row;
    webShow.value = !row.show_on_web;
    consentNote.value = '';
    webErrors.value = {};
}
const askConsent = computed(() => webShow.value && setup.needsConsent.value && !webbing.value?.consent);
async function sendWeb() {
    webErrors.value = {};
    webSaving.value = true;
    try {
        await api.web(webbing.value.id, { show_on_web: webShow.value, consent_note: consentNote.value.trim() || null, base_version: webbing.value.version });
        toast.success(t(webShow.value ? 'recognition.web.shown' : 'recognition.web.hidden'));
        webbing.value = null;
        list.reload();
    } catch (error) {
        webErrors.value = fieldErrors(error) ?? {};
        if (!fieldErrors(error)) toast.error(error.message);
    } finally {
        webSaving.value = false;
    }
}

// The report: a range (this year by default) and the approved awards in it.
const range = ref({ from: '', to: '' });
watch(() => setup.today.value, (today) => {
    if (!range.value.from && today) range.value = yearRange(today);
}, { immediate: true });
const report = useResource(() => (view.value === 'report' && range.value.from ? api.report({ from: range.value.from, to: range.value.to }) : Promise.resolve(null)));
watch(() => [view.value, range.value.from, range.value.to], () => report.reload());
const summary = computed(() => report.data.value?.data ?? null);

const exported = computed(() => (view.value === 'report'
    ? {
        module: 'recognition',
        page: 'recognition.report',
        columns: [
            { key: 'name', label: t('recognition.fields.type'), value: (row) => row.name ?? t('recognition.report.no_type') },
            { key: 'count', label: t('recognition.report.count'), type: 'number' },
            { key: 'cash_minor', label: t('recognition.fields.cash'), type: 'money', currency: summary.value?.currency },
        ],
        rows: summary.value?.by_type ?? [],
    }
    : {
        module: 'recognition',
        page: 'recognition.awards',
        columns: [
            { key: 'awarded_on', label: t('recognition.fields.awarded_on'), type: 'date' },
            { key: 'name', label: t('recognition.fields.name'), value: (row) => row.recipient.name },
            { key: 'kind', label: t('recognition.fields.recipient'), value: (row) => t(`recognition.recipient.${row.recipient.type}`) },
            { key: 'title', label: t('recognition.fields.title'), value: (row) => row.title_text },
            { key: 'type', label: t('recognition.fields.type'), value: (row) => row.award_type?.name ?? '' },
            { key: 'gift', label: t('recognition.fields.gift') },
            { key: 'cash_minor', label: t('recognition.fields.cash'), type: 'money' },
            { key: 'status', label: t('recognition.fields.status'), value: (row) => t(`recognition.status.${row.status}`) },
        ],
        fetchAll: (maxRows) => fetchPages((number) => api.awards({ ...query(), page: number }), maxRows),
    }));
</script>

<template>
    <PageFrame guide="recognition.guide.awards" :guide-settings="{ name: 'module-settings', params: { module: 'recognition' } }" :title="t(view === 'report' ? 'recognition.report.title' : 'recognition.awards.title')" :description="t(view === 'report' ? 'recognition.report.text' : 'recognition.awards.text')" width="lg" :export="exported">
        <template v-if="setup.can('manage')" #actions>
            <AppButton variant="primary" :icon="Plus" @click="giving = null">{{ t('recognition.give.title') }}</AppButton>
        </template>

        <AppSegmented v-model="view" class="mb-4 print:hidden" :options="[{ value: 'list', label: t('recognition.awards.tab_list') }, { value: 'report', label: t('recognition.awards.tab_report') }]" :label="t('recognition.awards.tab')" />

        <template v-if="view === 'list'">
            <div class="mb-4 flex flex-wrap items-end gap-3 print:hidden">
                <AppSegmented v-model="status" size="sm" :options="['all', 'pending', 'approved', 'cancelled'].map((value) => ({ value, label: t(`recognition.awards.show_${value}`) }))" :label="t('recognition.awards.show')" />
                <input v-model="search" type="search" class="field-input w-48" :placeholder="t('recognition.awards.search')" :aria-label="t('recognition.awards.search')" />
                <select v-model="typeId" class="field-input w-48" :aria-label="t('recognition.fields.type')">
                    <option value="">{{ t('recognition.awards.all_types') }}</option>
                    <option v-for="item in setup.types.value" :key="item.id" :value="item.id">{{ nameOf(item.name) }}</option>
                </select>
            </div>

            <SkeletonRows v-if="list.loading.value && !list.data.value" :rows="4" />
            <ErrorState v-else-if="list.error.value" :error="list.error.value" @retry="list.reload()" />
            <div v-else-if="!rows.length" class="card">
                <EmptyState :icon="Award" :title="t('recognition.awards.empty_title')" :text="t(setup.can('manage') ? 'recognition.awards.empty_text' : 'recognition.awards.empty_text_reader')" />
            </div>
            <template v-else>
                <ul class="space-y-3">
                    <li v-for="row in rows" :key="row.id" class="card p-4">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-medium text-fg">{{ row.title_text }}</p>
                                <p class="text-[13px] text-fg-2">
                                    {{ row.recipient.name }} · {{ t(`recognition.recipient.${row.recipient.type}`) }} · {{ formatDate(row.awarded_on) }}
                                    <template v-if="row.award_type"> · {{ row.award_type.name }}</template>
                                </p>
                                <p v-if="row.gift || row.cash_minor" class="text-[13px] text-fg-2">
                                    <template v-if="row.gift">{{ t('recognition.awards.gift', { gift: row.gift }) }}</template>
                                    <template v-if="row.gift && row.cash_minor"> · </template>
                                    <template v-if="row.cash_minor">{{ t('recognition.awards.cash', { amount: money(row.cash_minor, row.currency) }) }}</template>
                                </p>
                                <p v-if="row.reason" class="mt-1 text-[12.5px] text-muted">{{ row.reason }}</p>
                                <p v-if="row.decision_note" class="mt-1 text-[12.5px] text-muted">{{ t('recognition.awards.note_was', { note: row.decision_note }) }}</p>
                            </div>
                            <div class="flex flex-wrap gap-1.5">
                                <AppBadge :tone="statusTone(row.status)">{{ t(`recognition.status.${row.status}`) }}</AppBadge>
                                <AppBadge v-if="row.show_on_web" tone="brand">{{ t('recognition.awards.on_web') }}</AppBadge>
                                <AppBadge v-if="row.consent" tone="outline">{{ t(`recognition.awards.consent_${row.consent.source}`) }}</AppBadge>
                            </div>
                        </div>
                        <div v-if="row.can.decide || row.can.change || row.can.web || row.can.cancel" class="mt-3 flex flex-wrap gap-2 print:hidden">
                            <template v-if="row.can.decide">
                                <AppButton variant="primary" size="sm" :icon="Check" @click="act(row, 'approve')">{{ t('recognition.decide.approve') }}</AppButton>
                                <AppButton size="sm" :icon="X" @click="act(row, 'reject')">{{ t('recognition.decide.reject') }}</AppButton>
                            </template>
                            <AppButton v-if="row.can.web" size="sm" :icon="Globe" @click="openWeb(row)">{{ t(row.show_on_web ? 'recognition.web.hide' : 'recognition.web.show') }}</AppButton>
                            <AppButton v-if="row.can.change" size="sm" :icon="Pencil" @click="giving = row">{{ t('recognition.actions.edit') }}</AppButton>
                            <AppButton v-if="row.can.cancel" size="sm" :icon="Ban" @click="act(row, 'cancel')">{{ t('recognition.decide.cancel') }}</AppButton>
                        </div>
                    </li>
                </ul>
                <ListPager class="mt-4 print:hidden" :page="page" :pages="meta.last_page ?? 1" @go="(to) => setQuery({ page: to > 1 ? to : undefined })" />
            </template>
        </template>

        <template v-else>
            <div class="mb-4 grid max-w-md grid-cols-2 gap-3 print:hidden">
                <AppField v-slot="{ id }" :label="t('recognition.report.from')">
                    <DateInput :id="id" v-model="range.from" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('recognition.report.to')">
                    <DateInput :id="id" v-model="range.to" :min="range.from" />
                </AppField>
            </div>
            <SkeletonRows v-if="report.loading.value && !summary" :rows="3" />
            <ErrorState v-else-if="report.error.value" :error="report.error.value" @retry="report.reload()" />
            <template v-else-if="summary">
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <div class="card p-4">
                        <p class="text-[12.5px] text-muted">{{ t('recognition.report.awards') }}</p>
                        <p class="mt-1 text-[20px] font-semibold tabular">{{ formatNumber(summary.total.count) }}</p>
                    </div>
                    <div class="card p-4">
                        <p class="text-[12.5px] text-muted">{{ t('recognition.report.cash') }}</p>
                        <p class="mt-1 text-[20px] font-semibold tabular">{{ money(summary.total.cash_minor, summary.currency) }}</p>
                    </div>
                    <div v-for="item in summary.by_recipient_type" :key="item.type" class="card p-4">
                        <p class="text-[12.5px] text-muted">{{ t(`recognition.report.to_${item.type}`) }}</p>
                        <p class="mt-1 text-[20px] font-semibold tabular">{{ formatNumber(item.count) }}</p>
                    </div>
                </div>
                <div v-if="!summary.total.count" class="card mt-4">
                    <EmptyState :icon="Award" :title="t('recognition.report.empty_title')" :text="t('recognition.report.empty_text')" />
                </div>
                <div v-else class="mt-4 grid gap-4 md:grid-cols-2">
                    <section class="card overflow-x-auto p-4">
                        <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('recognition.report.by_type') }}</h2>
                        <table class="w-full text-[13.5px]">
                            <thead class="text-[12px] text-muted">
                                <tr>
                                    <th class="py-1.5 text-start font-medium">{{ t('recognition.fields.type') }}</th>
                                    <th class="py-1.5 text-end font-medium">{{ t('recognition.report.count') }}</th>
                                    <th class="py-1.5 text-end font-medium">{{ t('recognition.fields.cash') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in summary.by_type" :key="item.award_type_id ?? 'none'" class="border-t border-line">
                                    <td class="py-1.5">{{ item.name ?? t('recognition.report.no_type') }}</td>
                                    <td class="py-1.5 text-end tabular">{{ formatNumber(item.count) }}</td>
                                    <td class="py-1.5 text-end tabular">{{ money(item.cash_minor, summary.currency) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </section>
                    <section class="card overflow-x-auto p-4">
                        <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('recognition.report.by_month') }}</h2>
                        <table class="w-full text-[13.5px]">
                            <tbody>
                                <tr v-for="item in summary.by_month" :key="item.month" class="border-t border-line first:border-t-0">
                                    <td class="py-1.5">{{ formatDate(`${item.month}-01`, { month: 'long', year: 'numeric' }) }}</td>
                                    <td class="py-1.5 text-end tabular">{{ formatNumber(item.count) }}</td>
                                    <td class="py-1.5 text-end tabular">{{ money(item.cash_minor, summary.currency) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </section>
                </div>
            </template>
        </template>

        <template #top>
            <AwardDialog :open="giving !== undefined" :award="giving ?? null" @close="closeGiving" @saved="saved" @conflict="saved" />
        </template>

        <AppDialog :open="!!acting" :tone="action === 'approve' ? 'warn' : 'brand'" :title="t(`recognition.decide.${action}_title`, { name: acting?.recipient?.name ?? '' })" :description="t(`recognition.decide.${action}_text`)" @close="acting = null">
            <form id="recognition-decision" @submit.prevent="sendAction">
                <AppField v-slot="{ id }" :label="t(action === 'cancel' ? 'recognition.decide.reason' : 'recognition.decide.note')" :error="noteError" :optional="action === 'approve'">
                    <textarea :id="id" v-model="note" class="field-input" rows="2" maxlength="500" />
                </AppField>
            </form>
            <template #footer>
                <AppButton @click="acting = null">{{ t('recognition.actions.cancel') }}</AppButton>
                <AppButton type="submit" form="recognition-decision" :variant="action === 'reject' ? 'primary' : 'danger'" :loading="sending">{{ t(`recognition.decide.${action}`) }}</AppButton>
            </template>
        </AppDialog>

        <AppDialog :open="!!webbing" :icon="Globe" :title="t('recognition.web.title')" :description="t('recognition.web.text')" @close="webbing = null">
            <form id="recognition-web" class="space-y-4" @submit.prevent="sendWeb">
                <AppSwitch v-model="webShow" :label="t('recognition.web.switch')" show-label />
                <p v-if="webShow && webbing?.consent" class="text-[13px] text-fg-2">{{ t(`recognition.web.has_consent_${webbing.consent.source}`) }}</p>
                <AppField v-if="askConsent" v-slot="{ id }" :label="t('recognition.fields.consent_note')" :hint="t('recognition.web.consent_hint')" :error="webErrors.consent_note?.[0]">
                    <input :id="id" v-model="consentNote" class="field-input" maxlength="300" />
                </AppField>
            </form>
            <template #footer>
                <AppButton @click="webbing = null">{{ t('recognition.actions.cancel') }}</AppButton>
                <AppButton type="submit" form="recognition-web" variant="primary" :loading="webSaving">{{ t('recognition.actions.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
