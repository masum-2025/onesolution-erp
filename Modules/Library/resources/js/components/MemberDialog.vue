<script setup>
import { computed, ref, watch } from 'vue';
import { UserPlus } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSegmented, DateInput, PhoneInput, SkeletonRows, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import { titleOf } from '../lib';

/**
 * Add members. Students: pick the session and class, and every student of
 * it is ticked (who is a member already shows the card). Staff: the staff
 * of this branch (HR on). Other: one person by name, with a phone or mail
 * for reminders. Card numbers are given by the library unless typed.
 */
const props = defineProps({ open: Boolean });
const emit = defineEmits(['close', 'saved']);
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();

const types = computed(() => [
    ...(setup.on('education') ? [{ value: 'student', label: t('library.member_types.student') }] : []),
    ...(setup.on('hrm') ? [{ value: 'staff', label: t('library.member_types.staff') }] : []),
    { value: 'other', label: t('library.member_types.other') },
]);
const type = ref('other');
const sessionId = ref('');
const levelId = ref('');
const people = ref([]);
const picked = ref(new Set());
const loadingPeople = ref(false);
const peopleError = ref('');
const other = ref({ name: '', phone: '', email: '', card_no: '', expires_on: '' });
const errors = ref({});
const saving = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    type.value = types.value[0].value;
    sessionId.value = setup.sessions.value.find((session) => session.status === 'active')?.id ?? setup.sessions.value[0]?.id ?? '';
    levelId.value = '';
    people.value = [];
    picked.value = new Set();
    other.value = { name: '', phone: '', email: '', card_no: '', expires_on: '' };
    errors.value = {};
    if (type.value === 'staff') loadPeople();
});
watch(type, (value) => {
    people.value = [];
    picked.value = new Set();
    peopleError.value = '';
    if (value === 'staff') loadPeople();
});
watch([sessionId, levelId], () => {
    if (type.value === 'student' && sessionId.value && levelId.value) loadPeople();
});

async function loadPeople() {
    loadingPeople.value = true;
    peopleError.value = '';
    try {
        const query = type.value === 'student' ? { type: 'student', session_id: sessionId.value, level_id: levelId.value } : { type: 'staff' };
        people.value = (await api.candidates(query)).data;
        picked.value = new Set(people.value.filter((person) => !person.card_no).map((person) => person.id));
    } catch (error) {
        people.value = [];
        peopleError.value = error.message;
    } finally {
        loadingPeople.value = false;
    }
}

function toggle(id) {
    const next = new Set(picked.value);
    next.has(id) ? next.delete(id) : next.add(id);
    picked.value = next;
}
const newOnes = computed(() => people.value.filter((person) => !person.card_no));
const allPicked = computed(() => newOnes.value.length > 0 && newOnes.value.every((person) => picked.value.has(person.id)));
function toggleAll() {
    picked.value = allPicked.value ? new Set() : new Set(newOnes.value.map((person) => person.id));
}

const ready = computed(() => (type.value === 'other' ? other.value.name.trim().length > 0 : picked.value.size > 0));
const err = (key) => errors.value[key]?.[0] ?? null;

async function save() {
    saving.value = true;
    errors.value = {};
    const body = type.value === 'other'
        ? { type: 'other', name: other.value.name.trim(), phone: other.value.phone || null, email: other.value.email.trim() || null, card_no: other.value.card_no.trim() || null, expires_on: other.value.expires_on || null }
        : { type: type.value, person_ids: [...picked.value] };
    try {
        const answer = await api.createMembers(body);
        toast.success(answer.message ?? t('library.members.added'));
        emit('saved');
    } catch (error) {
        errors.value = error.errors ?? {};
        toast.error(error.errors ? t('library.check_form') : error.message);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="UserPlus" :title="t('library.members.new')" :description="t('library.members.dialog_text')" @close="emit('close')">
        <form id="library-member" class="space-y-4" @submit.prevent="ready && save()">
            <AppSegmented v-if="types.length > 1" v-model="type" block :label="t('library.members.type')" :options="types" />

            <template v-if="type === 'other'">
                <div class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('library.fields.name')" :error="err('name')">
                        <input :id="id" v-model="other.name" class="field-input" maxlength="150" required />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('library.fields.phone')" :hint="t('library.fields.phone_hint')" :error="err('phone')" optional>
                        <PhoneInput :id="id" v-model="other.phone" :invalid="!!err('phone')" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('library.fields.email')" :error="err('email')" optional>
                        <input :id="id" v-model="other.email" type="email" class="field-input" maxlength="150" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('library.fields.card_no')" :hint="t('library.fields.card_hint')" :error="err('card_no')" optional>
                        <input :id="id" v-model="other.card_no" class="field-input tabular" maxlength="30" />
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('library.fields.expires_on')" :hint="t('library.fields.expires_hint')" :error="err('expires_on')" optional>
                        <DateInput :id="id" v-model="other.expires_on" not-past />
                    </AppField>
                </div>
            </template>

            <template v-else>
                <div v-if="type === 'student'" class="grid gap-4 sm:grid-cols-2">
                    <AppField v-slot="{ id }" :label="t('library.fields.session')">
                        <select :id="id" v-model="sessionId" class="field-input" required>
                            <option v-for="session in setup.sessions.value" :key="session.id" :value="session.id">{{ titleOf(session.name) }}</option>
                        </select>
                    </AppField>
                    <AppField v-slot="{ id }" :label="t('library.fields.class')">
                        <select :id="id" v-model="levelId" class="field-input" required>
                            <option value="" disabled>{{ t('library.fields.pick') }}</option>
                            <option v-for="level in setup.levels.value" :key="level.id" :value="level.id">{{ titleOf(level.name) }}</option>
                        </select>
                    </AppField>
                </div>
                <SkeletonRows v-if="loadingPeople" :rows="4" />
                <p v-else-if="peopleError" class="rounded-xl bg-warn-soft px-4 py-3 text-[13px] text-warn">{{ peopleError }}</p>
                <p v-else-if="type === 'student' && !levelId" class="text-[13px] text-muted">{{ t('library.members.pick_class') }}</p>
                <p v-else-if="!people.length" class="text-[13px] text-muted">{{ t('library.members.nobody') }}</p>
                <div v-else class="rounded-xl border border-line">
                    <label class="flex items-center gap-2 border-b border-line px-3 py-2 text-[13px] font-medium">
                        <input type="checkbox" class="size-4" :checked="allPicked" :disabled="!newOnes.length" @change="toggleAll" />
                        {{ t('library.members.pick_all', { n: formatNumber(picked.size), of: formatNumber(newOnes.length) }) }}
                    </label>
                    <ul class="max-h-72 divide-y divide-line overflow-y-auto">
                        <li v-for="person in people" :key="person.id">
                            <label class="flex items-center gap-2 px-3 py-2 text-[13px]" :class="person.card_no ? 'text-muted' : ''">
                                <input type="checkbox" class="size-4" :checked="picked.has(person.id)" :disabled="!!person.card_no" @change="toggle(person.id)" />
                                <span class="min-w-0 flex-1 truncate">{{ person.name }} <span class="text-muted tabular">· {{ person.code }}</span></span>
                                <span v-if="person.card_no" class="text-[12px] tabular">{{ t('library.members.already', { card: person.card_no }) }}</span>
                            </label>
                        </li>
                    </ul>
                </div>
                <p v-if="err('person_ids')" class="text-[12.5px] text-bad" role="alert">{{ err('person_ids') }}</p>
            </template>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('library.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="library-member" variant="primary" :disabled="!ready" :loading="saving">
                {{ type === 'other' ? t('library.members.add_one') : t('library.members.add_n', { n: formatNumber(picked.size) }) }}
            </AppButton>
        </template>
    </AppDialog>
</template>
