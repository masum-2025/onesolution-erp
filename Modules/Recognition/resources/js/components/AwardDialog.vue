<script setup>
import { computed, ref, watch } from 'vue';
import { Award, X } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, DateInput, MoneyInput, TranslatedFields, newOpId, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { formatMoney } from '@/lib/format';
import { t } from '@/lib/i18n';
import { recognitionApi } from '../api';
import { useRecognitionSetup } from '../setup';
import { addPerson, fieldErrors, nameOf, recipientsBody } from '../lib';

/**
 * Give an award to one person or a team (a student or staff member found
 * by name or code, or anyone by a typed name), or change an award's words,
 * day and kind. Cash and the people never change afterwards (cancel and
 * give again). Cash above the approval amount waits for a second person.
 */
const props = defineProps({ open: Boolean, award: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = recognitionApi(currentOrganization().id);
const setup = useRecognitionSetup();
const editing = computed(() => !!props.award);

const blank = () => ({ award_type_id: '', title: {}, reason: '', awarded_on: '', gift: '', cash_minor: null });
const form = ref(blank());
const people = ref([]);
const kind = ref('other');
const search = ref('');
const typed = ref('');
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
    typed.value = '';
    found.value = [];
    people.value = [];
    kind.value = setup.recipientTypes.value[0] ?? 'other';
    form.value = props.award
        ? { award_type_id: props.award.award_type?.id ?? '', title: { ...props.award.title }, reason: props.award.reason ?? '', awarded_on: props.award.awarded_on, gift: props.award.gift ?? '', cash_minor: null }
        : { ...blank(), awarded_on: setup.today.value };
});
const kinds = computed(() => setup.recipientTypes.value.map((type) => ({ value: type, label: t(`recognition.recipient.${type}`) })));
watch(kind, () => {
    found.value = [];
    search.value = '';
});
watch(search, (value) => {
    clearTimeout(timer);
    if (kind.value === 'other' || value.trim().length < 2) {
        found.value = [];
        return;
    }
    timer = setTimeout(async () => {
        looking.value = true;
        try {
            found.value = (await api.people(kind.value, value.trim())).data;
        } catch (error) {
            toast.error(error.message);
        } finally {
            looking.value = false;
        }
    }, 300);
});
function pick(person) {
    people.value = addPerson(people.value, { ...person, type: kind.value });
    found.value = [];
    search.value = '';
}
function addTyped() {
    people.value = addPerson(people.value, { type: 'other', name: typed.value });
    typed.value = '';
}
const remove = (index) => people.value.splice(index, 1);
const err = (key) => errors.value[key]?.[0] ?? null;
const waits = computed(() => (form.value.cash_minor ?? 0) > 0);

async function save() {
    errors.value = {};
    if (!editing.value && !people.value.length) {
        errors.value = { recipients: [t('recognition.give.pick_someone')] };
        return;
    }
    saving.value = true;
    const words = {
        award_type_id: form.value.award_type_id || null, title: form.value.title, reason: form.value.reason.trim() || null,
        awarded_on: form.value.awarded_on || undefined, gift: form.value.gift.trim() || null,
    };
    try {
        if (editing.value) {
            await api.update(props.award.id, { ...words, base_version: props.award.version });
            toast.success(t('recognition.give.changed'));
        } else {
            const rows = (await api.give({ ...words, cash_minor: form.value.cash_minor ?? 0, recipients: recipientsBody(people.value), op_id: opId })).data;
            const pending = rows.some((row) => row.status === 'pending');
            toast.success(t(pending ? 'recognition.give.given_waiting' : 'recognition.give.given', { n: rows.length }));
        }
        emit('saved');
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('recognition.conflict'));
            emit('conflict');
            return;
        }
        errors.value = fieldErrors(error) ?? {};
        if (!fieldErrors(error)) toast.error(error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :icon="Award" :title="t(editing ? 'recognition.give.edit_title' : 'recognition.give.title')" :description="t(editing ? 'recognition.give.edit_text' : 'recognition.give.text')" @close="emit('close')">
        <form id="recognition-award" class="space-y-4" @submit.prevent="save">
            <template v-if="!editing">
                <AppSegmented v-if="kinds.length > 1" v-model="kind" :options="kinds" :label="t('recognition.give.to_whom')" />
                <AppField v-if="kind === 'other'" v-slot="{ id }" :label="t('recognition.fields.name')" :hint="t('recognition.give.name_hint')" :error="err('recipients')">
                    <div class="flex gap-2">
                        <input :id="id" v-model="typed" class="field-input" maxlength="150" @keydown.enter.prevent="addTyped" />
                        <AppButton :disabled="!typed.trim()" @click="addTyped">{{ t('recognition.give.add') }}</AppButton>
                    </div>
                </AppField>
                <AppField v-else v-slot="{ id }" :label="t(`recognition.give.find_${kind}`)" :error="err('recipients')">
                    <div class="relative">
                        <input :id="id" v-model="search" type="search" class="field-input" autocomplete="off" :placeholder="t('recognition.give.find_hint')" />
                        <ul v-if="found.length" class="absolute inset-x-0 top-full z-10 mt-1 max-h-60 overflow-auto rounded-lg border border-line bg-surface shadow-lg">
                            <li v-for="person in found" :key="person.id">
                                <button type="button" class="flex w-full justify-between gap-2 px-3 py-2 text-start text-[13.5px] hover:bg-surface-2" @click="pick(person)">
                                    <span>{{ person.name }}</span><span class="text-muted tabular">{{ person.code }}</span>
                                </button>
                            </li>
                        </ul>
                        <p v-else-if="search.trim().length >= 2 && !looking" class="mt-1 text-[12.5px] text-muted">{{ t('recognition.give.nobody') }}</p>
                    </div>
                </AppField>
                <div v-if="people.length" class="flex flex-wrap gap-1.5">
                    <span v-for="(person, index) in people" :key="`${person.type}-${person.id ?? person.name}`" class="inline-flex items-center gap-1 rounded-full bg-surface-2 px-2.5 py-1 text-[12.5px]">
                        {{ person.name }} <span class="text-muted">· {{ t(`recognition.recipient.${person.type}`) }}</span>
                        <button type="button" class="text-muted hover:text-bad" :aria-label="t('recognition.give.remove', { name: person.name })" @click="remove(index)"><X class="size-3.5" /></button>
                    </span>
                </div>
                <p v-if="people.length > 1" class="text-[12.5px] text-muted">{{ t('recognition.give.team', { n: people.length }) }}</p>
            </template>
            <p v-else class="text-[13.5px] text-fg-2">{{ t('recognition.give.for', { name: award.recipient.name }) }}</p>

            <TranslatedFields v-model="form.title" :label="t('recognition.fields.title')" required :maxlength="150" :errors="errors" error-prefix="title" />
            <div class="grid gap-4 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('recognition.fields.type')" :error="err('award_type_id')" optional>
                    <select :id="id" v-model="form.award_type_id" class="field-input">
                        <option value="">{{ t('recognition.give.no_type') }}</option>
                        <option v-for="item in setup.types.value" :key="item.id" :value="item.id">{{ nameOf(item.name) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('recognition.fields.awarded_on')" :error="err('awarded_on')">
                    <DateInput :id="id" v-model="form.awarded_on" not-future required />
                </AppField>
            </div>
            <AppField v-slot="{ id }" :label="t('recognition.fields.reason')" :error="err('reason')" optional>
                <textarea :id="id" v-model="form.reason" class="field-input" rows="2" maxlength="1000" />
            </AppField>
            <div class="grid gap-4 sm:grid-cols-2">
                <AppField v-slot="{ id }" :label="t('recognition.fields.gift')" :hint="t('recognition.fields.gift_hint')" :error="err('gift')" optional>
                    <input :id="id" v-model="form.gift" class="field-input" maxlength="150" />
                </AppField>
                <AppField v-if="!editing" v-slot="{ id }" :label="t('recognition.fields.cash')" :hint="waits ? t('recognition.give.cash_hint') : ''" :error="err('cash_minor')" optional>
                    <MoneyInput :id="id" v-model="form.cash_minor" :currency="setup.currency.value" />
                </AppField>
                <p v-else-if="award.cash_minor" class="self-end text-[13px] text-muted">{{ t('recognition.give.cash_fixed', { amount: formatMoney({ amount: award.cash_minor, currency: award.currency }) }) }}</p>
            </div>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('recognition.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="recognition-award" variant="primary" :loading="saving">{{ t(editing ? 'recognition.actions.save' : 'recognition.give.give') }}</AppButton>
        </template>
    </AppDialog>
</template>
