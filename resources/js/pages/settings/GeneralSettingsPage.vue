<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Building2, ImageUp, Lock, Palette, Plus, Trash2 } from 'lucide-vue-next';
import { PageFrame, PaperFooter, PaperHead } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import EmptyState from '@/components/EmptyState.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import TranslatedFields from '@/components/TranslatedFields.vue';
import OrganizationFormDialog from '../organizations/OrganizationFormDialog.vue';
import MailServerCard from './MailServerCard.vue';
import { api } from '@/lib/http';
import { visibleOrganizations } from '@/lib/organizations';
import { can, loadMe, session } from '@/lib/session';
import { cleanTexts, textIn, textsFor } from '@/lib/texts';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * General settings of a company (BR-1): the logo, name, address and
 * registration numbers its papers carry. In a group one of its companies is
 * chosen first; a branch shows its company's. The country, language and
 * currency, and the app's own brand, open from here.
 */
const companyId = ref(session.me?.context?.paper?.company_id ?? null);
const companies = ref([]);
const failed = ref(null);
const loading = ref(false);
const data = ref(null);
const unit = ref(null);

const form = reactive({ name: {}, address: {}, footer: {}, phone: '', email: '', website: '', registrations: [], show_logo: true });
const errors = ref({});
const saving = ref(false);
const uploading = ref(false);
const editing = ref(false);

// Filled from the server on opening and after a save only: a logo upload never wipes what is being written.
function fill(value) {
    const known = value.registrations.map((item) => ({ ...item }));
    const offered = value.registration_labels.filter((label) => !known.some((item) => item.label === label)).map((label) => ({ label, number: '' }));
    Object.assign(form, {
        name: textsFor(value.name), address: textsFor(value.address), footer: textsFor(value.footer),
        phone: value.phone ?? '', email: value.email ?? '', website: value.website ?? '',
        registrations: [...known, ...offered].slice(0, 8), show_logo: value.show_logo,
    });
}

const url = () => `/api/organizations/${companyId.value}/profile`;

async function load() {
    failed.value = null;
    loading.value = true;
    try {
        if (!companyId.value) {
            companies.value = (await visibleOrganizations()).filter((item) => item.type === 'company');
            companyId.value = companies.value[0]?.id ?? null;
            // Choosing a company loads it.
            return;
        }
        const asked = companyId.value;
        const response = await api(url());
        if (asked !== companyId.value) return;
        data.value = response.data;
        errors.value = {};
        fill(response.data);
        unit.value = (await visibleOrganizations()).find((item) => item.id === asked) ?? null;
    } catch (error) {
        failed.value = error;
    } finally {
        loading.value = false;
    }
}
watch(companyId, load);
load();

const preview = computed(() => ({
    ...form,
    name: Object.keys(cleanTexts(form.name)).length ? form.name : data.value?.company.name,
    logo_url: form.show_logo ? data.value?.logo_url : null,
}));

async function send(action) {
    try {
        const response = await action();
        data.value = response.data;
        toast.success(response.message);
        await loadMe().catch(() => null);
        return response.data;
    } catch (error) {
        errors.value = Object.fromEntries(Object.entries(error.errors ?? {}).map(([field, messages]) => [field, messages[0]]));
        if (!Object.keys(errors.value).length || errors.value.file) toast.error(errors.value.file ?? error.message);
        return null;
    }
}

const empty = (value) => value.trim() || null;

async function save() {
    errors.value = {};
    // Rows without a number are only offered, not kept.
    form.registrations = form.registrations.filter((item) => item.number.trim());
    saving.value = true;
    const saved = await send(() => api(url(), {
        method: 'PATCH',
        body: {
            base_version: data.value.version,
            name: cleanTexts(form.name), address: cleanTexts(form.address), footer: cleanTexts(form.footer),
            phone: empty(form.phone), email: empty(form.email), website: empty(form.website),
            registrations: form.registrations.map((item) => ({ label: item.label.trim(), number: item.number.trim() })),
            show_logo: form.show_logo,
        },
    }));
    if (saved) fill(saved);
    saving.value = false;
}

async function upload(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    const body = new FormData();
    body.append('file', file);
    uploading.value = true;
    await send(() => api(`${url()}/logo`, { method: 'POST', body }));
    uploading.value = false;
}

const removeLogo = () => send(() => api(`${url()}/logo`, { method: 'DELETE' }));

async function regionalSaved() {
    await loadMe().catch(() => null);
    unit.value = (await visibleOrganizations()).find((item) => item.id === companyId.value) ?? null;
}
</script>

<template>
    <PageFrame guide="settings.guide.general" :title="t('settings.title')" :description="t('settings.text')" width="full">
        <AppField v-if="companies.length > 1" :label="t('settings.choose')" class="mb-5 max-w-sm">
            <template #default="{ id }">
                <select :id="id" v-model="companyId" class="field-input"><option v-for="item in companies" :key="item.id" :value="item.id">{{ item.display_name }}</option></select>
            </template>
        </AppField>

        <ErrorState v-if="failed" :error="failed" @retry="load" />
        <SkeletonRows v-else-if="loading" :rows="5" />
        <EmptyState v-else-if="!data" :icon="Building2" :title="t('settings.no_company')" />
        <div v-else class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <div class="space-y-6">
                <form class="space-y-6" novalidate @submit.prevent="save">
                    <p v-if="!data.can_edit" class="flex items-center gap-2 rounded-xl bg-subtle p-3 text-[13px] text-fg-2"><Lock class="size-4 text-muted" aria-hidden="true" />{{ t('settings.read_only') }}</p>

                    <fieldset class="card space-y-4 p-5" :disabled="!data.can_edit">
                        <h2 class="text-[14px] font-semibold">{{ t('settings.identity') }}</h2>
                        <div class="space-y-2">
                            <p class="text-[13px] font-medium text-fg">{{ t('settings.logo') }}</p>
                            <p class="text-[12.5px] text-muted">{{ t('settings.logo_hint') }}</p>
                            <div v-if="data.can_edit" class="flex flex-wrap gap-2">
                                <label class="inline-flex cursor-pointer items-center gap-2 rounded-[9px] border border-line-strong bg-surface px-3.5 py-2 text-[13.5px] font-medium text-fg hover:bg-subtle">
                                    <ImageUp class="size-4" aria-hidden="true" />{{ uploading ? t('core.states.loading') : t('settings.upload') }}
                                    <input type="file" accept="image/png,image/webp,image/jpeg" class="sr-only" :disabled="uploading" @change="upload" />
                                </label>
                                <AppButton v-if="data.logo_url" variant="danger-soft" :icon="Trash2" @click="removeLogo">{{ t('settings.remove_logo') }}</AppButton>
                            </div>
                            <label class="flex items-center gap-2 text-[13px]"><input v-model="form.show_logo" type="checkbox" class="size-4 shrink-0 rounded accent-brand" />{{ t('settings.show_logo') }}</label>
                        </div>
                        <TranslatedFields v-model="form.name" :label="t('settings.name')" :errors="errors" />
                        <p class="text-[12.5px] text-muted">{{ t('settings.name_hint', { name: textIn(data.company.name) }) }}</p>
                    </fieldset>

                    <fieldset class="card space-y-4 p-5" :disabled="!data.can_edit">
                        <h2 class="text-[14px] font-semibold">{{ t('settings.contact') }}</h2>
                        <TranslatedFields v-model="form.address" :label="t('settings.address')" :errors="errors" error-prefix="address" :maxlength="300" multiline />
                        <div class="grid gap-4 sm:grid-cols-2">
                            <AppField v-for="[field, type, max] in [['phone', 'tel', 40], ['email', 'email', 150], ['website', 'text', 150]]" :key="field" :label="t(`settings.${field}`)" :error="errors[field]">
                                <template #default="{ id, invalid, describedby }"><input :id="id" v-model="form[field]" :type="type" :maxlength="max" class="field-input" dir="ltr" :aria-invalid="invalid || undefined" :aria-describedby="describedby" /></template>
                            </AppField>
                        </div>
                    </fieldset>

                    <fieldset class="card space-y-3 p-5" :disabled="!data.can_edit">
                        <h2 class="text-[14px] font-semibold">{{ t('settings.registrations') }}</h2>
                        <p class="text-[12.5px] text-muted">{{ t('settings.registrations_hint') }}</p>
                        <div v-for="(item, index) in form.registrations" :key="index">
                            <div class="flex items-center gap-2">
                                <input v-model="item.label" class="field-input" maxlength="40" :aria-label="t('settings.label')" :placeholder="t('settings.label')" />
                                <input v-model="item.number" class="field-input" maxlength="60" dir="ltr" :aria-label="`${item.label} ${t('settings.number')}`" :placeholder="t('settings.number')" />
                                <AppButton v-if="data.can_edit" variant="ghost" size="sm" :icon="Trash2" :aria-label="t('settings.remove_number')" @click="form.registrations.splice(index, 1)" />
                            </div>
                            <p v-if="errors[`registrations.${index}.label`] || errors[`registrations.${index}.number`]" class="mt-1 text-[12.5px] text-bad" role="alert">{{ errors[`registrations.${index}.label`] ?? errors[`registrations.${index}.number`] }}</p>
                        </div>
                        <AppButton v-if="data.can_edit && form.registrations.length < 8" size="sm" :icon="Plus" @click="form.registrations.push({ label: '', number: '' })">{{ t('settings.add_number') }}</AppButton>
                    </fieldset>

                    <fieldset class="card space-y-4 p-5" :disabled="!data.can_edit">
                        <h2 class="text-[14px] font-semibold">{{ t('settings.papers') }}</h2>
                        <TranslatedFields v-model="form.footer" :label="t('settings.footer')" :errors="errors" error-prefix="footer" :maxlength="300" multiline />
                    </fieldset>

                    <AppButton v-if="data.can_edit" type="submit" variant="primary" :loading="saving">{{ t('settings.save') }}</AppButton>
                </form>
                <MailServerCard v-if="data.can_edit" :key="companyId" :company-id="companyId" />
            </div>

            <div class="space-y-6">
                <section class="card" :aria-label="t('settings.preview')">
                    <header class="border-b border-line px-5 py-3 text-[13px] font-medium text-fg-2">{{ t('settings.preview') }}</header>
                    <div class="space-y-4 p-5">
                        <PaperHead :source="preview" />
                        <p class="border-y border-line py-3 text-[15px] font-semibold">{{ t('settings.sample') }}</p>
                        <PaperFooter :source="preview" />
                        <p class="text-[12.5px] text-muted">{{ t('settings.preview_note') }}</p>
                    </div>
                </section>
                <section v-if="unit && data.can_edit" class="card space-y-2 p-5">
                    <h2 class="text-[14px] font-semibold">{{ t('settings.regional') }}</h2>
                    <p class="text-[12.5px] text-muted">{{ t('settings.regional_text') }}</p>
                    <AppButton size="sm" @click="editing = true">{{ t('settings.change') }}</AppButton>
                </section>
                <section v-if="can('branding.manage') && session.me?.context?.account_owner" class="card space-y-2 p-5">
                    <h2 class="text-[14px] font-semibold">{{ t('settings.app_brand') }}</h2>
                    <p class="text-[12.5px] text-muted">{{ t('settings.app_brand_text') }}</p>
                    <AppButton size="sm" :icon="Palette" to="/branding">{{ t('settings.open') }}</AppButton>
                </section>
            </div>
        </div>
        <OrganizationFormDialog v-if="unit" :open="editing" mode="edit" :organization="unit" @close="editing = false" @saved="regionalSaved" />
    </PageFrame>
</template>
