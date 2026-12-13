<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { AlertTriangle, CheckCircle2, Mail, Send, Trash2 } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { api } from '@/lib/http';
import { confirmAction } from '@/lib/dialogs';
import { formatDateTime } from '@/lib/format';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/**
 * A company's own mail server (MAIL-CO): its notices leave from its own
 * address once a test email went through. The password is never shown;
 * left empty, the saved one stays.
 */
const props = defineProps({ companyId: { type: String, required: true } });

const data = ref(null);
const failed = ref(null);
const loading = ref(false);
const saving = ref(false);
const testing = ref(false);
const errors = ref({});
const form = reactive({ host: '', port: 587, encryption: 'starttls', username: '', password: '', from_address: '', from_name: '', reply_to: '' });

const url = () => `/api/organizations/${props.companyId}/mail-server`;

function fill(value) {
    const server = value.server;
    Object.assign(form, {
        host: server?.host ?? '', port: server?.port ?? 587, encryption: server?.encryption ?? 'starttls',
        username: server?.username ?? '', password: '', from_address: server?.from_address ?? '',
        from_name: server?.from_name ?? '', reply_to: server?.reply_to ?? '',
    });
}

async function load() {
    failed.value = null;
    loading.value = true;
    try {
        const response = await api(url());
        data.value = response.data;
        errors.value = {};
        fill(response.data);
    } catch (error) {
        failed.value = error;
    } finally {
        loading.value = false;
    }
}
watch(() => props.companyId, load, { immediate: true });

async function send(action) {
    try {
        const response = await action();
        data.value = response.data;
        toast.success(response.message);
        return response.data;
    } catch (error) {
        errors.value = Object.fromEntries(Object.entries(error.errors ?? {}).map(([field, messages]) => [field, messages[0]]));
        if (error.data?.field) errors.value[error.data.field] = error.message;
        else if (!Object.keys(errors.value).length) toast.error(error.message);
        if (error.code === 'mail_test_failed' || error.code === 'mail_server_version_conflict') await load();
        return null;
    }
}

const empty = (value) => String(value ?? '').trim() || null;

async function save() {
    errors.value = {};
    saving.value = true;
    const saved = await send(() => api(url(), {
        method: 'PUT',
        body: {
            base_version: data.value.version,
            host: form.host.trim(), port: Number(form.port), encryption: form.encryption,
            username: form.username.trim(), password: form.password || null,
            from_address: form.from_address.trim(), from_name: empty(form.from_name), reply_to: empty(form.reply_to),
        },
    }));
    if (saved) fill(saved);
    saving.value = false;
}

async function test() {
    testing.value = true;
    await send(() => api(`${url()}/test`, { method: 'POST' }));
    testing.value = false;
}

async function remove() {
    const ok = await confirmAction({ title: t('settings.mail.remove_title'), message: t('settings.mail.remove_text'), danger: true, confirmLabel: t('settings.mail.remove') });
    if (!ok) return;
    const removed = await send(() => api(url(), { method: 'DELETE' }));
    if (removed) fill(removed);
}

// Port 465 talks TLS from the start; the others start plain and switch to TLS.
watch(() => form.port, (port) => { form.encryption = Number(port) === 465 ? 'ssl' : 'starttls'; });

const server = computed(() => data.value?.server ?? null);
const status = computed(() => {
    if (!server.value) return { tone: 'text-muted', icon: Mail, text: t('settings.mail.status_none') };
    if (server.value.in_use && server.value.status === 'active') return { tone: 'text-good', icon: CheckCircle2, text: t('settings.mail.status_active', { from: server.value.from_address }) };
    if (server.value.status === 'failing') return { tone: 'text-bad', icon: AlertTriangle, text: t('settings.mail.status_failing') };
    return { tone: 'text-warn', icon: AlertTriangle, text: t('settings.mail.status_untested') };
});
</script>

<template>
    <section class="card space-y-4 p-5" :aria-label="t('settings.mail.title')">
        <div class="space-y-1">
            <h2 class="text-[14px] font-semibold">{{ t('settings.mail.title') }}</h2>
            <p class="text-[12.5px] text-muted">{{ t('settings.mail.text') }}</p>
        </div>

        <ErrorState v-if="failed" :error="failed" @retry="load" />
        <SkeletonRows v-else-if="loading && !data" :rows="3" />
        <p v-else-if="data && !data.allowed" class="rounded-xl bg-subtle p-3 text-[13px] text-fg-2">{{ t('settings.mail.not_allowed') }}</p>
        <form v-else-if="data" class="space-y-4" novalidate @submit.prevent="save">
            <div class="space-y-1 rounded-xl bg-subtle p-3 text-[13px]" role="status">
                <p class="flex items-center gap-2 font-medium" :class="status.tone"><component :is="status.icon" class="size-4 shrink-0" aria-hidden="true" />{{ status.text }}</p>
                <p v-if="server?.last_error" class="text-[12.5px] text-fg-2" dir="auto">{{ t('settings.mail.last_error', { when: formatDateTime(server.failed_at), error: server.last_error }) }}</p>
                <p v-else-if="server?.tested_at" class="text-[12.5px] text-muted">{{ t('settings.mail.tested_at', { when: formatDateTime(server.tested_at) }) }}</p>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <AppField :label="t('settings.mail.host')" :error="errors.host" :hint="t('settings.mail.host_hint')" class="sm:col-span-2">
                    <template #default="{ id, invalid, describedby }"><input :id="id" v-model="form.host" class="field-input" dir="ltr" maxlength="190" autocomplete="off" placeholder="smtp.example.com" :aria-invalid="invalid || undefined" :aria-describedby="describedby" /></template>
                </AppField>
                <AppField :label="t('settings.mail.port')" :error="errors.port">
                    <template #default="{ id }"><select :id="id" v-model.number="form.port" class="field-input"><option v-for="port in data.ports" :key="port" :value="port">{{ port }}</option></select></template>
                </AppField>
                <AppField :label="t('settings.mail.encryption')" :error="errors.encryption">
                    <template #default="{ id }">
                        <select :id="id" v-model="form.encryption" class="field-input">
                            <option value="starttls">{{ t('settings.mail.starttls') }}</option>
                            <option value="ssl">{{ t('settings.mail.ssl') }}</option>
                        </select>
                    </template>
                </AppField>
                <AppField :label="t('settings.mail.username')" :error="errors.username">
                    <template #default="{ id, invalid, describedby }"><input :id="id" v-model="form.username" class="field-input" dir="ltr" maxlength="190" autocomplete="off" :aria-invalid="invalid || undefined" :aria-describedby="describedby" /></template>
                </AppField>
                <AppField :label="t('settings.mail.password')" :error="errors.password" :hint="server ? t('settings.mail.password_kept') : ''">
                    <template #default="{ id, invalid, describedby }"><input :id="id" v-model="form.password" type="password" class="field-input" dir="ltr" maxlength="190" autocomplete="new-password" :aria-invalid="invalid || undefined" :aria-describedby="describedby" /></template>
                </AppField>
                <AppField :label="t('settings.mail.from_address')" :error="errors.from_address">
                    <template #default="{ id, invalid, describedby }"><input :id="id" v-model="form.from_address" type="email" class="field-input" dir="ltr" maxlength="190" placeholder="hr@example.com" :aria-invalid="invalid || undefined" :aria-describedby="describedby" /></template>
                </AppField>
                <AppField :label="t('settings.mail.from_name')" :error="errors.from_name">
                    <template #default="{ id, invalid, describedby }"><input :id="id" v-model="form.from_name" class="field-input" maxlength="120" :aria-invalid="invalid || undefined" :aria-describedby="describedby" /></template>
                </AppField>
                <AppField :label="t('settings.mail.reply_to')" :error="errors.reply_to" class="sm:col-span-2">
                    <template #default="{ id, invalid, describedby }"><input :id="id" v-model="form.reply_to" type="email" class="field-input" dir="ltr" maxlength="190" :aria-invalid="invalid || undefined" :aria-describedby="describedby" /></template>
                </AppField>
            </div>

            <p class="text-[12.5px] text-muted">{{ t('settings.mail.which') }}</p>
            <div class="flex flex-wrap gap-2">
                <AppButton type="submit" variant="primary" :loading="saving">{{ t('settings.mail.save') }}</AppButton>
                <AppButton v-if="server" :icon="Send" :loading="testing" @click="test">{{ t('settings.mail.test') }}</AppButton>
                <AppButton v-if="server" variant="danger-soft" :icon="Trash2" @click="remove">{{ t('settings.mail.remove') }}</AppButton>
            </div>
        </form>
    </section>
</template>
