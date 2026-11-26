<script setup>
import { computed, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ArrowLeft, Ban, CheckCircle2, ExternalLink, FileText, Pencil, RotateCcw, Send, Tags, Trash2, Undo2, Upload, XCircle } from 'lucide-vue-next';
import { AppBadge, AppButton, AppField, PageFrame, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { can as allowed, currentOrganization, session } from '@/lib/session';
import { appUrl } from '@/lib/basePath';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { dealerApi } from '../api';
import DealerDialog from '../components/DealerDialog.vue';
import { DANGER_STEPS, REASON_STEPS, registrationLabel, statusTone } from '../lib';

/**
 * One dealer: who and where, its kind, territory and serving dealer, its
 * registration numbers and papers (KYC, agreement, photos, opened by a
 * short-lived link), and the next steps the person may take (send for
 * approval, approve or send back, suspend, reactivate, close; a reason where
 * the dealer and the team need one). The server decides what is allowed
 * ("can"); buttons only show it.
 */
const dn = dealerApi(currentOrganization().id);
const route = useRoute();
const resource = useResource(() => dn.dealer(route.params.id));
const lookups = useResource(() => dn.lookups());
const dealer = computed(() => resource.data.value?.data ?? null);
const look = computed(() => lookups.data.value?.data ?? null);
const can = computed(() => dealer.value?.can ?? {});
const busy = ref(null);
const editing = ref(false);
// Its prices, credit and deposit live in Dealer sales, when that is on here.
const salesOn = computed(() => (session.me?.modules ?? []).includes('dealer_sales') && allowed('dealer_sales.view'));

const STEP_ICONS = { submit: Send, approve: CheckCircle2, reject: Undo2, suspend: Ban, reactivate: RotateCcw, close: XCircle };
const STEP_VARIANTS = { submit: 'primary', approve: 'primary', reject: 'secondary', suspend: 'secondary', reactivate: 'secondary', close: 'ghost' };
const steps = computed(() => ['submit', 'approve', 'reject', 'suspend', 'reactivate', 'close'].filter((step) => can.value[step]));
const address = computed(() => ['line1', 'line2', 'area', 'city', 'postcode'].map((key) => dealer.value?.address?.[key]).filter(Boolean).join(', '));
const registration = computed(() => Object.entries(dealer.value?.registration ?? {}));
const place = computed(() => (dealer.value?.latitude_micro != null ? { lat: (dealer.value.latitude_micro / 1e6).toFixed(5), lng: (dealer.value.longitude_micro / 1e6).toFixed(5) } : null));
const kycMissing = computed(() => dealer.value?.status === 'pending' && look.value?.require_kyc_before_approval && !(dealer.value?.files ?? []).some((file) => file.kind === 'kyc'));

async function run(key, call) {
    busy.value = key;
    try {
        const result = await call();
        return result ?? true;
    } catch (error) {
        toast.error(error.message);
        return null;
    } finally {
        busy.value = null;
    }
}

async function step(name) {
    const confirmed = await confirmAction({
        title: t(`dealer_network.steps.${name}_title`, { name: dealer.value.name }),
        message: t(`dealer_network.steps.${name}_text`),
        confirmLabel: t(`dealer_network.steps.${name}`),
        ...(REASON_STEPS.includes(name) ? { reason: 'required' } : {}),
        danger: DANGER_STEPS.includes(name),
    });
    if (!confirmed) return;
    const done = await run(name, () => dn.dealerStep(dealer.value.id, name, { base_version: dealer.value.version, ...(confirmed.reason ? { reason: confirmed.reason } : {}) }));
    if (done) {
        toast.success(t(`dealer_network.steps.${name}_done`));
        resource.reload();
    }
}

// Papers: chosen file, its kind and title; checked again by the server.
const fileInput = ref(null);
const fileKind = ref('kyc');
const fileTitle = ref('');
const fileError = ref('');
async function upload() {
    const file = fileInput.value?.files?.[0];
    fileError.value = '';
    if (!file) {
        fileError.value = t('dealer_network.files.choose');
        return;
    }
    if (look.value && file.size > look.value.file_max_kb * 1024) {
        fileError.value = t('dealer_network.files.too_big', { max: look.value.file_max_kb });
        return;
    }
    busy.value = 'upload';
    try {
        await dn.uploadFile(dealer.value.id, file, fileKind.value, fileTitle.value.trim());
        toast.success(t('dealer_network.files.added'));
        fileTitle.value = '';
        fileInput.value.value = '';
        resource.reload();
    } catch (error) {
        fileError.value = error.errors?.file?.[0] ?? error.errors?.kind?.[0] ?? '';
        if (!fileError.value) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}
async function openFile(file) {
    const result = await run(`open-${file.id}`, () => dn.fileLink(dealer.value.id, file.id));
    if (result) window.open(appUrl(result.data.url), '_blank', 'noopener');
}
async function removeFile(file) {
    const confirmed = await confirmAction({ title: t('dealer_network.files.remove_title'), message: t('dealer_network.files.remove_text', { title: file.title }), confirmLabel: t('dealer_network.files.remove'), danger: true });
    if (!confirmed) return;
    if (await run(`remove-${file.id}`, () => dn.removeFile(dealer.value.id, file.id))) resource.reload();
}

function saved() {
    editing.value = false;
    resource.reload();
}
const when = (value) => (value ? formatDate(value, { dateStyle: 'medium' }) : '');
</script>

<template>
    <PageFrame guide="dealer_network.guide.dealer" :title="dealer?.name ?? t('dealer_network.dealer.title')" :description="dealer ? `${dealer.number} · ${dealer.tier_name} · ${dealer.territory_name}` : ''" width="lg" :resource="resource">
        <template #actions>
            <AppButton variant="ghost" :icon="ArrowLeft" :to="{ name: 'dealer-network-dealers' }">{{ t('dealer_network.dealers.title') }}</AppButton>
            <AppButton v-if="salesOn && dealer" variant="secondary" :icon="Tags" :to="{ name: 'dealer-sales-dealer', params: { id: dealer.id } }">{{ t('dealer_network.dealer.sales_account') }}</AppButton>
            <AppButton v-if="can.edit" variant="secondary" :icon="Pencil" :disabled="!look" @click="editing = true">{{ t('dealer_network.common.edit') }}</AppButton>
        </template>

        <template v-if="dealer">
            <section class="card mb-5 p-5">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <AppBadge :tone="statusTone(dealer.status)" dot>{{ t(`dealer_network.status.${dealer.status}`) }}</AppBadge>
                    <AppBadge v-if="dealer.outlet_class" tone="brand">{{ t(`dealer_network.classes.${dealer.outlet_class}`) }}</AppBadge>
                    <AppBadge v-if="dealer.is_customer" tone="ok">{{ t('dealer_network.dealer.is_customer') }}</AppBadge>
                    <span v-if="dealer.approved_at" class="text-[12.5px] text-muted">{{ t('dealer_network.dealer.approved_on', { date: when(dealer.approved_at) }) }}</span>
                </div>
                <p v-if="dealer.status_reason" class="mb-3 rounded-md bg-surface-2 px-3 py-2 text-[13px]">{{ t('dealer_network.dealer.reason', { reason: dealer.status_reason }) }}</p>
                <p v-if="kycMissing" class="mb-3 rounded-md bg-warn-soft px-3 py-2 text-[13px]">{{ t('dealer_network.dealer.kyc_needed') }}</p>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-3 text-[13.5px] sm:grid-cols-2">
                    <div><dt class="text-muted">{{ t('dealer_network.fields.owner_name') }}</dt><dd>{{ dealer.owner_name || '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t('dealer_network.fields.phone') }}</dt><dd dir="ltr" class="text-start">{{ dealer.phone || '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t('dealer_network.fields.email') }}</dt><dd dir="ltr" class="text-start">{{ dealer.email || '—' }}</dd></div>
                    <div><dt class="text-muted">{{ t('dealer_network.fields.channel') }}</dt><dd>{{ dealer.channel_name || '—' }}</dd></div>
                    <div v-if="dealer.parent_dealer_id"><dt class="text-muted">{{ t('dealer_network.fields.parent_dealer') }}</dt>
                        <dd><RouterLink :to="{ name: 'dealer-network-dealer', params: { id: dealer.parent_dealer_id } }" class="text-brand hover:underline">{{ dealer.parent_dealer_name }}</RouterLink></dd></div>
                    <div class="sm:col-span-2"><dt class="text-muted">{{ t('dealer_network.fields.address') }}</dt><dd>{{ address || '—' }}</dd></div>
                    <div v-if="place" class="sm:col-span-2"><dt class="text-muted">{{ t('dealer_network.fields.place') }}</dt>
                        <dd><a :href="`https://www.openstreetmap.org/?mlat=${place.lat}&mlon=${place.lng}#map=17/${place.lat}/${place.lng}`" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 text-brand hover:underline" dir="ltr">{{ place.lat }}, {{ place.lng }}<ExternalLink class="size-3.5" aria-hidden="true" /></a></dd></div>
                    <div v-for="[key, value] in registration" :key="key"><dt class="text-muted">{{ registrationLabel(key) }}</dt><dd dir="ltr" class="text-start font-mono">{{ value }}</dd></div>
                    <div v-if="dealer.note" class="sm:col-span-2"><dt class="text-muted">{{ t('dealer_network.fields.note') }}</dt><dd class="whitespace-pre-line">{{ dealer.note }}</dd></div>
                </dl>
                <div v-if="steps.length" class="mt-5 flex flex-wrap gap-2 border-t border-line pt-4 print:hidden">
                    <AppButton v-for="name in steps" :key="name" :variant="STEP_VARIANTS[name]" :icon="STEP_ICONS[name]" :loading="busy === name" @click="step(name)">{{ t(`dealer_network.steps.${name}`) }}</AppButton>
                </div>
            </section>

            <section class="card mb-5">
                <h2 class="flex items-center gap-2 border-b border-line px-5 py-3 text-[14.5px] font-semibold"><FileText class="size-4" aria-hidden="true" />{{ t('dealer_network.files.title') }}</h2>
                <p v-if="!dealer.files.length" class="px-5 py-4 text-[13px] text-muted">{{ t('dealer_network.files.empty') }}</p>
                <ul v-else class="divide-y divide-line">
                    <li v-for="file in dealer.files" :key="file.id" class="flex flex-wrap items-center gap-3 px-5 py-3">
                        <span class="min-w-0 flex-1">
                            <span class="block text-[14px] font-medium">{{ file.title }}</span>
                            <span class="block text-[12.5px] text-muted">{{ t(`dealer_network.file_kinds.${file.kind}`) }} · {{ Math.max(1, Math.round(file.size_bytes / 1024)) }} KB<template v-if="file.uploaded_by"> · {{ file.uploaded_by }}</template> · {{ when(file.uploaded_at) }}</span>
                        </span>
                        <AppButton size="sm" variant="secondary" :icon="ExternalLink" :loading="busy === `open-${file.id}`" @click="openFile(file)">{{ t('dealer_network.files.open') }}</AppButton>
                        <AppButton v-if="can.remove_file" size="icon-sm" variant="ghost" :icon="Trash2" :aria-label="t('dealer_network.files.remove')" :loading="busy === `remove-${file.id}`" @click="removeFile(file)" />
                    </li>
                </ul>
                <form v-if="can.add_file" class="grid grid-cols-1 gap-3 border-t border-line px-5 py-4 sm:grid-cols-3 print:hidden" novalidate @submit.prevent="upload">
                    <AppField v-slot="{ id }" :label="t('dealer_network.files.file')" :error="fileError" :hint="look ? t('dealer_network.files.hint', { types: look.file_types.join(', ').toUpperCase(), max: look.file_max_kb }) : ''" class="sm:col-span-3">
                        <input :id="id" ref="fileInput" type="file" class="field-input" accept=".pdf,.jpg,.jpeg,.png,.webp" capture="environment" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('dealer_network.files.kind')">
                        <select :id="id" v-model="fileKind" class="field-input">
                            <option v-for="kind in look?.file_kinds ?? ['kyc']" :key="kind" :value="kind">{{ t(`dealer_network.file_kinds.${kind}`) }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('dealer_network.files.title_field')" optional>
                        <input :id="id" v-model="fileTitle" class="field-input" maxlength="150" />
                    </AppField>
                    <div class="flex items-end">
                        <AppButton type="submit" variant="secondary" :icon="Upload" :loading="busy === 'upload'">{{ t('dealer_network.files.add') }}</AppButton>
                    </div>
                </form>
            </section>
        </template>

        <DealerDialog :open="editing" :api="dn" :look="look" :dealer="dealer" @close="editing = false" @saved="saved" />
    </PageFrame>
</template>
