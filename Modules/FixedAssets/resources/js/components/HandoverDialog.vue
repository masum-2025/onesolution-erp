<script setup>
import { computed, ref, watch } from 'vue';
import { UserRoundPlus } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, DateInput, newOpId, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { assetsApi } from '../api';
import { useAssetsSetup } from '../setup';
import { fieldErrors, sendOrKeep } from '../lib';

/**
 * Hand an asset to a person: a staff member (HR on) or a student (Education
 * on) found by name or code, or anyone else by a typed name; an optional
 * date to bring it back and the condition it leaves in. Without a network
 * (Offline mode on) it is kept on the phone and sent later.
 */
const props = defineProps({ open: Boolean, asset: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved']);
const api = assetsApi(currentOrganization().id);
const setup = useAssetsSetup();

const form = ref({ holder_type: 'other', holder_id: null, holder_name: '', due_on: '', condition: 'good', note: '' });
const search = ref('');
const found = ref([]);
const looking = ref(false);
const errors = ref({});
const saving = ref(false);
let opId = '';
let timer = null;

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    opId = newOpId();
    search.value = '';
    found.value = [];
    form.value = { holder_type: setup.holderTypes.value[0] ?? 'other', holder_id: null, holder_name: '', due_on: '', condition: props.asset?.condition ?? 'good', note: '' };
});
const types = computed(() => setup.holderTypes.value.map((type) => ({ value: type, label: t(`fixed_assets.holder.${type}`) })));
watch(() => form.value.holder_type, () => {
    form.value.holder_id = null;
    form.value.holder_name = '';
    found.value = [];
    search.value = '';
});
watch(search, (value) => {
    clearTimeout(timer);
    if (form.value.holder_type === 'other' || value.trim().length < 2) {
        found.value = [];
        return;
    }
    timer = setTimeout(async () => {
        looking.value = true;
        try {
            found.value = (await api.holders(form.value.holder_type, value.trim())).data;
        } catch (error) {
            toast.error(error.message);
        } finally {
            looking.value = false;
        }
    }, 300);
});
function pick(person) {
    form.value.holder_id = person.id;
    form.value.holder_name = person.name;
    found.value = [];
    search.value = person.name;
}
const err = (key) => errors.value[key]?.[0] ?? null;

async function save() {
    errors.value = {};
    if (form.value.holder_type !== 'other' && !form.value.holder_id) {
        errors.value = { holder_id: [t('fixed_assets.handover.pick_person')] };
        return;
    }
    saving.value = true;
    const data = {
        holder_type: form.value.holder_type, holder_id: form.value.holder_type === 'other' ? null : form.value.holder_id,
        holder_name: form.value.holder_type === 'other' ? form.value.holder_name.trim() : null,
        due_on: form.value.due_on || null, condition: form.value.condition,
    };
    try {
        const done = await sendOrKeep(
            () => api.assign(props.asset.id, { ...data, note: form.value.note.trim() || null, op_id: opId }),
            { action: 'assign', tag: props.asset.tag_no, ...data },
        );
        toast.success(done.sent ? t('fixed_assets.handover.given', { name: form.value.holder_name }) : t('fixed_assets.handover.kept'));
        emit('saved');
    } catch (error) {
        errors.value = fieldErrors(error) ?? {};
        if (!fieldErrors(error)) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :icon="UserRoundPlus" :title="t('fixed_assets.handover.title', { tag: asset?.tag_no ?? '' })" :description="t('fixed_assets.handover.text')" @close="emit('close')">
        <form id="fixed-asset-handover" class="space-y-4" @submit.prevent="save">
            <AppSegmented v-if="types.length > 1" v-model="form.holder_type" :options="types" :label="t('fixed_assets.handover.to_whom')" />
            <AppField v-if="form.holder_type === 'other'" v-slot="{ id }" :label="t('fixed_assets.fields.holder_name')" :hint="t('fixed_assets.fields.holder_name_hint')" :error="err('holder_name')">
                <input :id="id" v-model="form.holder_name" class="field-input" maxlength="150" required />
            </AppField>
            <AppField v-else v-slot="{ id }" :label="t(`fixed_assets.handover.find_${form.holder_type}`)" :error="err('holder_id')">
                <div class="relative">
                    <input :id="id" v-model="search" type="search" class="field-input" autocomplete="off" :placeholder="t('fixed_assets.handover.find_hint')" />
                    <ul v-if="found.length" class="absolute inset-x-0 top-full z-10 mt-1 max-h-60 overflow-auto rounded-lg border border-line bg-surface shadow-lg">
                        <li v-for="person in found" :key="person.id">
                            <button type="button" class="flex w-full justify-between gap-2 px-3 py-2 text-start text-[13.5px] hover:bg-surface-2" @click="pick(person)">
                                <span>{{ person.name }}</span><span class="text-muted tabular">{{ person.code }}</span>
                            </button>
                        </li>
                    </ul>
                    <p v-else-if="search.trim().length >= 2 && !looking && !form.holder_id" class="mt-1 text-[12.5px] text-muted">{{ t('fixed_assets.handover.nobody') }}</p>
                </div>
            </AppField>
            <div class="grid gap-4 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('fixed_assets.fields.due_on')" :hint="t('fixed_assets.fields.due_on_hint')" :error="err('due_on')" optional>
                    <DateInput :id="id" v-model="form.due_on" not-past />
                </AppField>
                <AppField v-slot="{ id }" :label="t('fixed_assets.fields.condition')" :error="err('condition')">
                    <select :id="id" v-model="form.condition" class="field-input">
                        <option v-for="value in ['good', 'fair', 'poor']" :key="value" :value="value">{{ t(`fixed_assets.condition.${value}`) }}</option>
                    </select>
                </AppField>
            </div>
            <AppField v-slot="{ id }" :label="t('fixed_assets.fields.note')" :error="err('note')" optional>
                <input :id="id" v-model="form.note" class="field-input" maxlength="300" />
            </AppField>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('fixed_assets.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="fixed-asset-handover" variant="primary" :loading="saving">{{ t('fixed_assets.handover.give') }}</AppButton>
        </template>
    </AppDialog>
</template>
