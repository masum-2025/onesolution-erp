<script setup>
import { reactive, ref, watch } from 'vue';
import { DoorOpen } from 'lucide-vue-next';
import AppButton from '@/components/AppButton.vue';
import AppDialog from '@/components/AppDialog.vue';
import AppField from '@/components/AppField.vue';
import AppSwitch from '@/components/AppSwitch.vue';
import { toast } from '@/lib/toast';
import { t } from '@/lib/i18n';

/** Adding or changing a room: name, code, kind, seats, in use or not. */
const props = defineProps({ open: Boolean, api: { type: Object, required: true }, room: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved', 'conflict']);

const form = reactive({ name: '', code: '', kind: 'classroom', capacity: '', is_active: true });
const errors = ref({});
const busy = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    const room = props.room;
    Object.assign(form, { name: room?.name ?? '', code: room?.code ?? '', kind: room?.kind ?? 'classroom', capacity: room?.capacity ?? '', is_active: room?.is_active ?? true });
});

async function save() {
    errors.value = {};
    busy.value = true;
    const body = {
        name: form.name.trim(), code: form.code.trim() || null, kind: form.kind,
        capacity: form.capacity === '' || form.capacity === null ? null : Number(form.capacity), is_active: form.is_active,
        ...(props.room ? { base_version: props.room.version } : {}),
    };
    try {
        await props.api.saveRoom(body, props.room?.id ?? null);
        toast.success(t(props.room ? 'timetable.rooms.changed' : 'timetable.rooms.added'));
        emit('saved');
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('timetable.conflict'));
            emit('conflict');
        } else {
            errors.value = error.errors ?? {};
            if (!Object.keys(errors.value).length) toast.error(error.message);
        }
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" :icon="DoorOpen" :title="room ? t('timetable.rooms.edit_title') : t('timetable.rooms.new_title')" @close="emit('close')">
        <form class="space-y-4" novalidate @submit.prevent="save">
            <AppField v-slot="{ id }" :label="t('timetable.fields.name')" :error="errors.name?.[0]">
                <input :id="id" v-model="form.name" class="field-input" maxlength="60" required />
            </AppField>
            <div class="grid gap-3 sm:grid-cols-3">
                <AppField v-slot="{ id }" :label="t('timetable.rooms.code')" :error="errors.code?.[0]" optional>
                    <input :id="id" v-model="form.code" class="field-input" maxlength="20" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('timetable.rooms.kind')" :error="errors.kind?.[0]">
                    <select :id="id" v-model="form.kind" class="field-input">
                        <option v-for="kind in ['classroom', 'lab', 'hall', 'other']" :key="kind" :value="kind">{{ t(`timetable.rooms.kinds.${kind}`) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('timetable.rooms.capacity')" :error="errors.capacity?.[0]" optional>
                    <input :id="id" v-model="form.capacity" type="number" min="1" max="5000" class="field-input" />
                </AppField>
            </div>
            <AppSwitch v-model="form.is_active" :label="t('timetable.rooms.active')" show-label />
            <button type="submit" class="sr-only" tabindex="-1">{{ t('core.actions.save') }}</button>
        </form>
        <template #footer>
            <AppButton variant="ghost" @click="emit('close')">{{ t('core.actions.cancel') }}</AppButton>
            <AppButton variant="primary" :loading="busy" :disabled="!form.name.trim()" @click="save">{{ room ? t('timetable.rooms.save_change') : t('timetable.rooms.save_new') }}</AppButton>
        </template>
    </AppDialog>
</template>
