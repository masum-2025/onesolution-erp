<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { LocateFixed, Store } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, PhoneInput, newOpId, toast } from '@/ui';
import { t } from '@/lib/i18n';
import { firstError, registrationLabel, treeOrder } from '../lib';

/**
 * A dealer added or changed: territory (only those the person looks after),
 * kind (tier), outlet channel, the dealer that serves it (for an outlet),
 * name, owner, phone, e-mail, address, class A/B/C, the company's
 * registration numbers, the shop's place (from the phone's location) and a
 * note. A new one carries an op_id, so sending it twice on a slow network
 * makes one dealer. Emits "saved" with the dealer.
 */
const props = defineProps({
    open: Boolean,
    api: { type: Object, required: true },
    look: { type: Object, default: null },
    dealer: { type: Object, default: null },
});
const emit = defineEmits(['close', 'saved']);

const ADDRESS = ['line1', 'line2', 'area', 'city', 'postcode'];
const form = reactive({
    territory_id: '', tier_id: '', channel_id: '', parent_dealer_id: '', name: '', owner_name: '', phone: '', email: '',
    address: {}, outlet_class: '', registration: {}, note: '', latitude_micro: null, longitude_micro: null,
});
const errors = ref({});
const saving = ref(false);
const locating = ref(false);
const servers = ref([]);
let opId = newOpId();

const editing = computed(() => !!props.dealer);
const territories = computed(() => treeOrder(props.look?.territories ?? []));
const tier = computed(() => (props.look?.tiers ?? []).find((row) => row.id === form.tier_id) ?? null);
const isOutlet = computed(() => tier.value?.kind === 'secondary');

watch(() => props.open, (open) => {
    if (!open) return;
    const row = props.dealer;
    Object.assign(form, {
        territory_id: row?.territory_id ?? (territories.value.length === 1 ? territories.value[0].id : ''),
        tier_id: row?.tier_id ?? (props.look?.tiers?.[0]?.id ?? ''), channel_id: row?.channel_id ?? '', parent_dealer_id: row?.parent_dealer_id ?? '',
        name: row?.name ?? '', owner_name: row?.owner_name ?? '', phone: row?.phone ?? '', email: row?.email ?? '',
        address: { ...(row?.address ?? {}) }, outlet_class: row?.outlet_class ?? '', registration: { ...(row?.registration ?? {}) }, note: row?.note ?? '',
        latitude_micro: row?.latitude_micro ?? null, longitude_micro: row?.longitude_micro ?? null,
    });
    errors.value = {};
    opId = newOpId();
});

// Dealers that can serve an outlet: open primary ones (first 100 by name).
watch(isOutlet, async (outlet) => {
    if (!outlet || servers.value.length) return;
    try {
        const { data } = await props.api.dealers({ per_page: 100 });
        servers.value = data.filter((row) => row.tier_kind === 'primary' && row.status !== 'closed' && row.id !== props.dealer?.id);
    } catch (error) {
        toast.error(error.message);
    }
}, { immediate: true });

function locate() {
    if (!navigator.geolocation) {
        toast.error(t('dealer_network.dealer.no_location'));
        return;
    }
    locating.value = true;
    navigator.geolocation.getCurrentPosition((position) => {
        form.latitude_micro = Math.round(position.coords.latitude * 1e6);
        form.longitude_micro = Math.round(position.coords.longitude * 1e6);
        locating.value = false;
    }, () => {
        locating.value = false;
        toast.error(t('dealer_network.dealer.no_location'));
    }, { enableHighAccuracy: true, timeout: 15000 });
}

const clean = (value) => (typeof value === 'string' ? value.trim() : value) || null;
async function save() {
    saving.value = true;
    errors.value = {};
    const address = Object.fromEntries(ADDRESS.map((key) => [key, clean(form.address[key])]).filter(([, value]) => value));
    const registration = Object.fromEntries((props.look?.registration_fields ?? []).map((key) => [key, clean(form.registration[key])]).filter(([, value]) => value));
    const body = {
        territory_id: form.territory_id, tier_id: form.tier_id, channel_id: form.channel_id || null,
        parent_dealer_id: isOutlet.value ? (form.parent_dealer_id || null) : null,
        name: form.name.trim(), owner_name: clean(form.owner_name), phone: clean(form.phone), email: clean(form.email),
        address: Object.keys(address).length ? address : null, outlet_class: form.outlet_class || null,
        registration: Object.keys(registration).length ? registration : null, note: clean(form.note),
        latitude_micro: form.latitude_micro, longitude_micro: form.longitude_micro,
    };
    try {
        const { data } = editing.value
            ? await props.api.updateDealer(props.dealer.id, { ...body, base_version: props.dealer.version })
            : await props.api.createDealer({ ...body, op_id: opId });
        toast.success(t('dealer_network.common.saved'));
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
    <AppDialog :open="open" :title="editing ? t('dealer_network.dealer.edit') : t('dealer_network.dealer.new')" :description="t('dealer_network.dealer.dialog_text')" :icon="Store" size="lg" @close="emit('close')">
        <form id="dealer-network-dealer" class="grid grid-cols-1 gap-4 sm:grid-cols-2" novalidate @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('dealer_network.fields.name')" :error="firstError(errors, 'name')" class="sm:col-span-2">
                <input :id="id" v-model="form.name" class="field-input" maxlength="150" autocomplete="organization" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_network.fields.territory')" :error="firstError(errors, 'territory_id')">
                <select :id="id" v-model="form.territory_id" class="field-input">
                    <option value="" disabled>{{ t('dealer_network.dealer.choose_territory') }}</option>
                    <option v-for="row in territories" :key="row.id" :value="row.id">{{ '— '.repeat(row.depth) }}{{ row.name }} ({{ row.code }})</option>
                </select>
                <p v-if="!territories.length" class="mt-1 text-[12.5px] text-muted">{{ t('dealer_network.dealer.no_territories') }}</p>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_network.fields.tier')" :error="firstError(errors, 'tier_id')">
                <select :id="id" v-model="form.tier_id" class="field-input">
                    <option v-for="row in look?.tiers ?? []" :key="row.id" :value="row.id">{{ row.name }}</option>
                </select>
            </AppField>
            <AppField v-if="isOutlet" v-slot="{ id }" :label="t('dealer_network.fields.parent_dealer')" :error="firstError(errors, 'parent_dealer_id')" :hint="t('dealer_network.dealer.parent_hint')" class="sm:col-span-2">
                <select :id="id" v-model="form.parent_dealer_id" class="field-input">
                    <option value="" disabled>{{ t('dealer_network.dealer.choose_parent') }}</option>
                    <option v-for="row in servers" :key="row.id" :value="row.id">{{ row.name }} · {{ row.number }}</option>
                </select>
            </AppField>
            <AppField v-if="(look?.channels ?? []).length" v-slot="{ id }" :label="t('dealer_network.fields.channel')" :error="firstError(errors, 'channel_id')" optional>
                <select :id="id" v-model="form.channel_id" class="field-input">
                    <option value="">{{ t('dealer_network.common.none') }}</option>
                    <option v-for="row in look.channels" :key="row.id" :value="row.id">{{ row.name }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_network.fields.outlet_class')" :error="firstError(errors, 'outlet_class')" :hint="t('dealer_network.dealer.class_hint')" optional>
                <select :id="id" v-model="form.outlet_class" class="field-input">
                    <option value="">{{ t('dealer_network.common.none') }}</option>
                    <option v-for="value in ['A', 'B', 'C']" :key="value" :value="value">{{ t(`dealer_network.classes.${value}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_network.fields.owner_name')" :error="firstError(errors, 'owner_name')" optional>
                <input :id="id" v-model="form.owner_name" class="field-input" maxlength="120" autocomplete="name" />
            </AppField>
            <AppField v-slot="{ id, describedby, invalid }" :label="t('dealer_network.fields.phone')" :error="firstError(errors, 'phone')" :hint="t('dealer_network.dealer.phone_hint')" optional>
                <PhoneInput :id="id" v-model="form.phone" :invalid="invalid" :describedby="describedby" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('dealer_network.fields.email')" :error="firstError(errors, 'email')" optional>
                <input :id="id" v-model="form.email" type="email" class="field-input" maxlength="150" dir="ltr" autocomplete="email" />
            </AppField>
            <fieldset class="grid grid-cols-1 gap-3 sm:col-span-2 sm:grid-cols-2">
                <legend class="mb-1 text-[13px] font-medium">{{ t('dealer_network.fields.address') }} <span class="font-normal text-muted">({{ t('dealer_network.common.optional') }})</span></legend>
                <AppField v-for="key in ADDRESS" :key="key" v-slot="{ id }" :label="t(`dealer_network.address.${key}`)" :error="firstError(errors, `address.${key}`)" :class="key === 'line1' ? 'sm:col-span-2' : ''">
                    <input :id="id" v-model="form.address[key]" class="field-input" maxlength="150" />
                </AppField>
            </fieldset>
            <fieldset v-if="(look?.registration_fields ?? []).length" class="grid grid-cols-1 gap-3 sm:col-span-2 sm:grid-cols-3">
                <legend class="mb-1 text-[13px] font-medium">{{ t('dealer_network.fields.registration') }} <span class="font-normal text-muted">({{ t('dealer_network.common.optional') }})</span></legend>
                <AppField v-for="key in look.registration_fields" :key="key" v-slot="{ id }" :label="registrationLabel(key)" :error="firstError(errors, `registration.${key}`, 'registration')">
                    <input :id="id" v-model="form.registration[key]" class="field-input" maxlength="60" dir="ltr" />
                </AppField>
            </fieldset>
            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                <AppButton variant="secondary" size="sm" :icon="LocateFixed" :loading="locating" @click="locate">{{ t('dealer_network.dealer.use_location') }}</AppButton>
                <span class="text-[12.5px] text-muted" dir="ltr">
                    <template v-if="form.latitude_micro !== null">{{ (form.latitude_micro / 1e6).toFixed(5) }}, {{ (form.longitude_micro / 1e6).toFixed(5) }}</template>
                    <template v-else>{{ t('dealer_network.dealer.no_place') }}</template>
                </span>
                <p v-if="firstError(errors, 'latitude_micro')" class="text-[12.5px] text-bad">{{ firstError(errors, 'latitude_micro') }}</p>
            </div>
            <AppField v-slot="{ id }" :label="t('dealer_network.fields.note')" :error="firstError(errors, 'note')" optional class="sm:col-span-2">
                <textarea :id="id" v-model="form.note" class="field-input" rows="2" maxlength="500" />
            </AppField>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('dealer_network.common.cancel') }}</AppButton>
            <AppButton variant="primary" type="submit" form="dealer-network-dealer" :loading="saving" :disabled="!form.name.trim() || !form.territory_id || !form.tier_id">{{ t('dealer_network.common.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
