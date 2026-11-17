<script setup>
import { ref, watch } from 'vue';
import { FileUp } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSwitch, TranslatedFields, toast } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { fileForm, libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import { titleOf } from '../lib';

/**
 * Add an e-book (a PDF or EPUB, with an optional cover) or change one.
 * With a class, the class's students read it in the portal; without one,
 * only staff see it here. A new file replaces the old one.
 */
const props = defineProps({ open: Boolean, ebook: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();

const blank = () => ({ title: {}, authors: '', edition: '', language: '', level_id: '', subject_id: '', is_active: true });
const form = ref(blank());
const chosen = ref({ file: null, cover: null });
const errors = ref({});
const saving = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    chosen.value = { file: null, cover: null };
    form.value = props.ebook
        ? { ...blank(), ...Object.fromEntries(Object.entries(props.ebook).filter(([key]) => key in blank()).map(([key, value]) => [key, value ?? ''])), title: { ...props.ebook.title } }
        : blank();
});

function pick(event, key, maxKb, message) {
    const picked = event.target.files?.[0] ?? null;
    if (picked && maxKb && picked.size > maxKb * 1024) {
        event.target.value = '';
        chosen.value[key] = null;
        toast.error(t(message, { max: formatNumber(maxKb) }));
        return;
    }
    chosen.value[key] = picked;
}

const err = (key) => errors.value[key]?.[0] ?? null;

async function save() {
    saving.value = true;
    errors.value = {};
    const fields = {
        title: form.value.title,
        authors: form.value.authors.trim() || null,
        edition: form.value.edition.trim() || null,
        language: form.value.language || null,
        level_id: form.value.level_id || null,
        subject_id: form.value.subject_id || null,
    };
    try {
        let saved;
        if (props.ebook) {
            saved = (await api.updateEbook(props.ebook.id, { ...fields, is_active: form.value.is_active, base_version: props.ebook.version })).data;
            if (chosen.value.file) saved = (await api.replaceEbookFile(saved.id, fileForm('file', chosen.value.file, { base_version: saved.version }))).data;
        } else {
            saved = (await api.createEbook(fileForm('file', chosen.value.file, fields))).data;
        }
        if (chosen.value.cover) await api.setEbookCover(saved.id, chosen.value.cover);
        toast.success(t(props.ebook ? 'library.ebooks.saved' : 'library.ebooks.added'));
        emit('saved');
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('library.conflict'));
            emit('conflict');
        } else {
            errors.value = error.errors ?? {};
            if (!error.errors) toast.error(error.message);
        }
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppDialog :open="open" size="lg" :icon="FileUp" :title="ebook ? t('library.ebooks.edit_title') : t('library.ebooks.new')" :description="t('library.ebooks.dialog_text')" @close="emit('close')">
        <form id="library-ebook" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <div class="sm:col-span-2">
                <TranslatedFields v-model="form.title" :label="t('library.fields.title')" required :maxlength="200" :errors="errors" error-prefix="title" autofocus />
            </div>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('library.fields.authors')" :error="err('authors')" optional>
                <input :id="id" v-model="form.authors" class="field-input" maxlength="255" />
            </AppField>
            <template v-if="setup.on('education')">
                <AppField v-slot="{ id }" :label="t('library.fields.class')" :hint="t('library.ebooks.class_hint')" :error="err('level_id')" optional>
                    <select :id="id" v-model="form.level_id" class="field-input">
                        <option value="">{{ t('library.ebooks.staff_only') }}</option>
                        <option v-for="level in setup.levels.value" :key="level.id" :value="level.id">{{ titleOf(level.name) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('library.fields.subject_pick')" :error="err('subject_id')" optional>
                    <select :id="id" v-model="form.subject_id" class="field-input">
                        <option value="">{{ t('library.fields.any') }}</option>
                        <option v-for="subject in setup.subjects.value" :key="subject.id" :value="subject.id">{{ titleOf(subject.name) }}</option>
                    </select>
                </AppField>
            </template>
            <AppField v-slot="{ id }" :label="t('library.fields.edition')" :error="err('edition')" optional>
                <input :id="id" v-model="form.edition" class="field-input" maxlength="50" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.fields.language')" :error="err('language')" optional>
                <select :id="id" v-model="form.language" class="field-input">
                    <option value="">{{ t('library.fields.any') }}</option>
                    <option v-for="code in ['bn', 'en', 'ar', 'ur', 'hi']" :key="code" :value="code">{{ t(`library.languages.${code}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="ebook ? t('library.ebooks.new_file') : t('library.ebooks.file')" :hint="t('library.ebooks.file_hint', { max: formatNumber(setup.rules.value.ebook_max_kb ?? 0) })" :error="err('file')" :optional="!!ebook">
                <input :id="id" type="file" accept="application/pdf,application/epub+zip,.pdf,.epub" class="field-input" :required="!ebook" @change="pick($event, 'file', setup.rules.value.ebook_max_kb, 'library.ebooks.file_too_big')" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.ebooks.cover')" :error="err('image')" optional>
                <input :id="id" type="file" accept="image/jpeg,image/png,image/webp" class="field-input" @change="pick($event, 'cover', setup.rules.value.image_max_kb, 'library.books.cover_too_big')" />
            </AppField>
            <div v-if="ebook" class="sm:col-span-2">
                <AppSwitch v-model="form.is_active" show-label :label="t('library.ebooks.active_switch')" />
            </div>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('library.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="library-ebook" variant="primary" :loading="saving">{{ t('library.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
