<script setup>
import { computed, nextTick, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ArrowLeft, Save, Send } from 'lucide-vue-next';
import { PageFrame } from '@/ui';
import AppButton from '@/components/AppButton.vue';
import AppField from '@/components/AppField.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import ErrorState from '@/components/ErrorState.vue';
import SkeletonRows from '@/components/SkeletonRows.vue';
import { currentOrganization } from '@/lib/session';
import { FALLBACK_LOCALE, cleanTexts, textIn, textLocales, textsFor } from '@/lib/texts';
import { languageName, t } from '@/lib/i18n';
import { toast } from '@/lib/toast';
import { noticesApi } from '../api';
import { useNoticesSetup } from '../setup';
import { audienceForm, audiencePayload, hasAudience, insertField, newUlid, toIso, toLocalInput } from '../lib';
import AudiencePicker from '../components/AudiencePicker.vue';
import EstimateDialog from '../components/EstimateDialog.vue';
import SmsCounter from '../components/SmsCounter.vue';

/**
 * Write a notice: wording in each language (a template fills it in), fields
 * inserted at the cursor, channels, who gets it, when. "Save draft" keeps it;
 * "Send" saves, then shows the estimate (people, SMS, cost) to confirm.
 * A new notice carries one op_id, so a double click never makes two.
 */
const route = useRoute();
const router = useRouter();
const api = noticesApi(currentOrganization().id);
const setup = useNoticesSetup();
const editingId = computed(() => route.params.id ?? null);

const form = reactive({
    title: textsFor({}), body: textsFor({}), channels: ['board'], audience: audienceForm(null),
    show_on_website: false, requires_ack: false, scheduled: false, send_at: '',
});
const saved = ref(null); // the notice as the server has it (its version)
const opId = ref(newUlid());
const errors = ref({});
const problem = ref('');
const busy = ref('');
const loadError = ref(null);
const loading = ref(false);
const estimating = ref(false);
const sessionLoading = ref(false);
const template = ref('');

function fill(notice) {
    saved.value = notice;
    form.title = textsFor(notice.title);
    form.body = textsFor(notice.body);
    form.channels = [...notice.channels];
    form.audience = audienceForm(notice.audience);
    form.show_on_website = notice.show_on_website;
    form.requires_ack = notice.requires_ack;
    form.scheduled = !!notice.send_at;
    form.send_at = toLocalInput(notice.send_at);
}

async function load() {
    const id = editingId.value ?? saved.value?.id;
    if (!id) return;
    loading.value = true;
    loadError.value = null;
    try {
        const notice = (await api.show(id)).data;
        if (notice.status !== 'draft') return router.replace({ name: 'notices-show', params: { id: notice.id } });
        fill(notice);
        // Its session's classes and sections.
        if (notice.audience?.education?.session_id) await setup.reload(notice.audience.education.session_id);
    } catch (error) {
        loadError.value = error;
    } finally {
        loading.value = false;
    }
}
load();

// A new notice offers the first open session when the sender picks the education part (AudiencePicker asks).
async function sessionChosen(id) {
    sessionLoading.value = true;
    await setup.reload(id);
    sessionLoading.value = false;
}

function useTemplate(id) {
    const found = setup.templates.value.find((item) => item.id === id);
    if (!found) return;
    form.title = textsFor(found.title);
    form.body = textsFor(found.body);
}

// Fields at the cursor of the box last used.
const boxes = {};
const focused = ref({ kind: 'body', locale: FALLBACK_LOCALE });
const fieldNames = computed(() => (form.show_on_website ? setup.fields.value.filter((name) => !setup.personalFields.value.includes(name)) : setup.fields.value));
async function addField(name) {
    const { kind, locale } = focused.value;
    const box = boxes[`${kind}.${locale}`];
    const result = insertField(form[kind][locale], name, box?.selectionStart ?? null, box?.selectionEnd ?? null);
    form[kind][locale] = result.text;
    await nextTick();
    box?.focus();
    box?.setSelectionRange(result.cursor, result.cursor);
}
const bind = (kind, locale) => (el) => { boxes[`${kind}.${locale}`] = el; };

function toggleChannel(channel) {
    form.channels = form.channels.includes(channel) ? form.channels.filter((item) => item !== channel) : [...form.channels, channel];
}
const smsOn = computed(() => form.channels.includes('sms'));
// A chosen SMS that cannot be sent now is dropped on the server with an error; say it before.
const smsBlocked = computed(() => !setup.sms.value.enabled);

function payload() {
    const body = {
        title: cleanTexts(form.title), body: cleanTexts(form.body), channels: form.channels, audience: audiencePayload(form.audience),
        show_on_website: form.show_on_website, requires_ack: form.requires_ack, send_at: form.scheduled && form.send_at ? toIso(form.send_at) : null,
    };
    if (saved.value) body.base_version = saved.value.version;
    else body.op_id = opId.value;

    return body;
}

function check() {
    if (!Object.keys(cleanTexts(form.title)).length || !Object.keys(cleanTexts(form.body)).length) return t('notices.compose.need_words');
    if (!form.channels.length) return t('notices.compose.need_channel');
    if (!hasAudience(form.audience)) return t('notices.compose.need_audience');
    if (form.scheduled && !form.send_at) return t('notices.compose.need_time');

    return '';
}

/** Saves the draft; true when the server has it now. */
async function save(kind) {
    errors.value = {};
    problem.value = check();
    if (problem.value) return false;
    busy.value = kind;
    try {
        const result = saved.value ? await api.change(saved.value.id, payload()) : await api.create(payload());
        saved.value = result.data;

        return true;
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('notices.conflict'));
            await load();
        } else {
            errors.value = error.errors ?? {};
            problem.value = error.message;
        }

        return false;
    } finally {
        busy.value = '';
    }
}
async function saveDraft() {
    if (await save('draft')) {
        toast.success(t('notices.compose.saved'));
        router.push({ name: 'notices-show', params: { id: saved.value.id } });
    }
}
async function sendNow() {
    if (await save('send')) estimating.value = true;
}
function sent(notice) {
    estimating.value = false;
    router.push({ name: 'notices-show', params: { id: notice.id } });
}

const locales = textLocales();
const channelLabel = (channel) => t(`notices.channel.${channel}`);
</script>

<template>
    <PageFrame guide="notices.guide.compose" :title="editingId ? t('notices.compose.edit_title') : t('notices.compose.title')" :description="t('notices.compose.text')" width="md">
        <template #before>
            <AppButton variant="ghost" size="sm" :icon="ArrowLeft" :to="{ name: 'notices-sent' }">{{ t('notices.back') }}</AppButton>
        </template>

        <SkeletonRows v-if="loading || (setup.loading.value && !setup.data.value)" :rows="6" />
        <ErrorState v-else-if="loadError || setup.error.value" :error="loadError || setup.error.value" @retry="loadError ? load() : setup.reload()" />
        <form v-else class="space-y-5" novalidate @submit.prevent="saveDraft">
            <p v-if="problem" class="rounded-lg bg-bad-soft px-3 py-2 text-[13.5px] text-bad" role="alert">{{ problem }}</p>

            <section class="card space-y-4 p-4">
                <AppField v-if="setup.templates.value.length" v-slot="{ id }" :label="t('notices.compose.template')" :hint="t('notices.compose.template_hint')" optional>
                    <select :id="id" v-model="template" class="field-input" @change="useTemplate(template)">
                        <option value="">{{ t('notices.compose.template_none') }}</option>
                        <option v-for="item in setup.templates.value" :key="item.id" :value="item.id">{{ textIn(item.name) }}</option>
                    </select>
                </AppField>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div v-for="locale in locales" :key="locale" class="space-y-3">
                        <AppField v-slot="{ id }" :label="`${t('notices.fields.title')} (${languageName(locale)})`" :error="errors[`title.${locale}`]?.[0]" :optional="locale !== FALLBACK_LOCALE">
                            <input :id="id" :ref="bind('title', locale)" v-model="form.title[locale]" type="text" maxlength="150" class="field-input" @focus="focused = { kind: 'title', locale }" />
                        </AppField>
                        <AppField v-slot="{ id }" :label="`${t('notices.fields.body')} (${languageName(locale)})`" :error="errors[`body.${locale}`]?.[0]" :optional="locale !== FALLBACK_LOCALE">
                            <textarea :id="id" :ref="bind('body', locale)" v-model="form.body[locale]" rows="6" maxlength="2000" class="field-input" @focus="focused = { kind: 'body', locale }"></textarea>
                        </AppField>
                        <SmsCounter v-if="smsOn" :title="form.title[locale]" :body="form.body[locale]" :label="`${t('notices.channel.sms')} (${languageName(locale)})`" />
                    </div>
                </div>
                <p v-if="errors.title?.[0] || errors.body?.[0]" class="text-[12.5px] text-bad" role="alert">{{ errors.title?.[0] || errors.body?.[0] }}</p>

                <div>
                    <h3 class="mb-1.5 text-[13px] font-medium">{{ t('notices.compose.fields') }}</h3>
                    <div class="flex flex-wrap gap-1.5">
                        <button v-for="name in fieldNames" :key="name" type="button" class="rounded-full bg-brand-soft px-2.5 py-1 text-[12.5px] font-medium text-brand-text hover:opacity-80" @mousedown.prevent @click="addField(name)">{{ t(`notices.field.${name}`) }}</button>
                    </div>
                    <p class="mt-1 text-[12.5px] text-muted">{{ form.show_on_website ? t('notices.compose.fields_website') : t('notices.compose.fields_hint') }}</p>
                </div>
            </section>

            <section class="card space-y-3 p-4">
                <h2 class="text-[15px] font-semibold">{{ t('notices.compose.channels') }}</h2>
                <div class="flex flex-wrap gap-2">
                    <label v-for="channel in setup.channels.value" :key="channel" class="inline-flex items-center gap-2 rounded-lg bg-subtle px-3 py-2 text-[13.5px]" :class="channel === 'sms' && smsBlocked ? 'opacity-60' : ''">
                        <input type="checkbox" class="size-4 accent-brand" :checked="form.channels.includes(channel)" :disabled="channel === 'sms' && smsBlocked" @change="toggleChannel(channel)" />
                        {{ channelLabel(channel) }}
                    </label>
                </div>
                <p v-if="smsBlocked" class="text-[12.5px] text-warn" role="status">{{ t('notices.sms.off') }}</p>
                <p v-if="errors['channels']?.[0]" class="text-[12.5px] text-bad" role="alert">{{ errors['channels'][0] }}</p>
            </section>

            <section class="card space-y-3 p-4">
                <h2 class="text-[15px] font-semibold">{{ t('notices.compose.audience') }}</h2>
                <AudiencePicker v-model="form.audience" :options="setup.audience.value" :loading="sessionLoading" :errors="errors" @session="sessionChosen" />
            </section>

            <section class="card space-y-3 p-4">
                <AppSwitch v-model="form.show_on_website" :label="t('notices.fields.show_on_website')" show-label />
                <p class="text-[12.5px] text-muted">{{ t('notices.compose.website_hint') }}</p>
                <AppSwitch v-model="form.requires_ack" :label="t('notices.fields.requires_ack')" show-label />
                <p class="text-[12.5px] text-muted">{{ t('notices.compose.ack_hint') }}</p>
                <AppSwitch v-model="form.scheduled" :label="t('notices.compose.schedule')" show-label />
                <AppField v-if="form.scheduled" v-slot="{ id }" :label="t('notices.compose.send_at')" :hint="t('notices.compose.send_at_hint')" :error="errors.send_at?.[0]">
                    <input :id="id" v-model="form.send_at" type="datetime-local" class="field-input" />
                </AppField>
            </section>

            <div class="flex flex-wrap justify-end gap-2">
                <AppButton :icon="Save" :loading="busy === 'draft'" :disabled="!!busy" @click="saveDraft">{{ t('notices.compose.save_draft') }}</AppButton>
                <AppButton variant="primary" :icon="Send" :loading="busy === 'send'" :disabled="!!busy" @click="sendNow">{{ t('notices.compose.send') }}</AppButton>
            </div>
            <button type="submit" class="sr-only" tabindex="-1">{{ t('notices.compose.save_draft') }}</button>
        </form>

        <EstimateDialog :open="estimating" :api="api" :notice="saved" @close="estimating = false" @sent="sent" @conflict="estimating = false; load()" />
    </PageFrame>
</template>
