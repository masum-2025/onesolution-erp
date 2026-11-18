<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { HeartHandshake } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSegmented from '@/components/AppSegmented.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import { currentOrganization } from '@/lib/session';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';
import { feesApi } from '../api';

/**
 * A donor (a person or an organization) added or changed: a record only, no
 * login. Families see the name only when "show the name" is on.
 */
const props = defineProps({ open: Boolean, donor: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);
const api = feesApi(currentOrganization().id);

const form = reactive({ kind: 'person', name: '', phone: '', email: '', address: '', note: '', show_name: false });
const errors = ref({});
const saving = ref(false);
watch(() => props.open, (open) => {
    if (!open) return;
    const donor = props.donor ?? {};
    Object.assign(form, { kind: donor.kind ?? 'person', name: donor.name ?? '', phone: donor.phone ?? '', email: donor.email ?? '', address: donor.address ?? '', note: donor.note ?? '', show_name: donor.show_name ?? false });
    errors.value = {};
});
const ready = computed(() => form.name.trim().length >= 2);

async function save() {
    saving.value = true;
    errors.value = {};
    const body = { kind: form.kind, name: form.name.trim(), phone: form.phone.trim() || null, email: form.email.trim() || null, address: form.address.trim() || null, note: form.note.trim() || null, show_name: form.show_name };
    try {
        const { data } = props.donor ? await api.updateDonor(props.donor.id, { ...body, base_version: props.donor.version }) : await api.createDonor(body);
        toast.success(t('education_fees.donors.saved'));
        emit('saved', data);
    } catch (error) {
        errors.value = error.errors ?? {};
        if (!Object.keys(errors.value).length) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :title="t(donor ? 'education_fees.donors.edit_title' : 'education_fees.donors.add_title')" :description="t('education_fees.donors.dialog_text')" :icon="HeartHandshake" @close="emit('close')">
        <form id="fee-donor" class="grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="ready && save()">
            <AppField :label="t('education_fees.donors.kind')" class="sm:col-span-2">
                <AppSegmented v-model="form.kind" :label="t('education_fees.donors.kind')" :options="[{ value: 'person', label: t('education_fees.donors.kinds.person') }, { value: 'organization', label: t('education_fees.donors.kinds.organization') }]" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.donors.name')" class="sm:col-span-2" :error="errors.name?.[0] ?? null">
                <input :id="id" v-model="form.name" class="field-input" maxlength="160" autocomplete="off" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.donors.phone')" :error="errors.phone?.[0] ?? null">
                <input :id="id" v-model="form.phone" class="field-input" inputmode="tel" maxlength="30" dir="ltr" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.donors.email')" :error="errors.email?.[0] ?? null">
                <input :id="id" v-model="form.email" type="email" class="field-input" maxlength="160" dir="ltr" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.donors.address')" class="sm:col-span-2" :error="errors.address?.[0] ?? null">
                <input :id="id" v-model="form.address" class="field-input" maxlength="300" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('education_fees.donors.note')" class="sm:col-span-2" :error="errors.note?.[0] ?? null">
                <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
            </AppField>
            <div class="sm:col-span-2">
                <AppSwitch v-model="form.show_name" show-label :label="t('education_fees.donors.show_name')" />
                <p class="mt-1 text-[12px] text-muted">{{ t('education_fees.donors.show_name_help') }}</p>
            </div>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="fee-donor" :loading="saving" :disabled="!ready">{{ t('core.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
