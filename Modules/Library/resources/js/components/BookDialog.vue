<script setup>
import { computed, ref, watch } from 'vue';
import { BookPlus } from 'lucide-vue-next';
import { AppButton, AppDialog, AppField, AppSwitch, MoneyInput, TranslatedFields, toast, wholeNumber } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';

/**
 * Add a book (with its first copies: how many new numbers, or the
 * register's own numbers one per line) or change one. Titles in every
 * language the company writes in.
 */
const props = defineProps({ open: Boolean, book: { type: Object, default: null } });
const emit = defineEmits(['close', 'saved', 'conflict']);
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();

const blank = () => ({ title: {}, authors: '', isbn: '', publisher: '', edition: '', language: '', subject: '', shelf: '', price_minor: null, is_active: true, copies: '1', numbering: 'auto', accession_text: '' });
const form = ref(blank());
const errors = ref({});
const saving = ref(false);

watch(() => props.open, (open) => {
    if (!open) return;
    errors.value = {};
    form.value = props.book
        ? { ...blank(), ...Object.fromEntries(Object.entries(props.book).filter(([key]) => key in blank())), title: { ...props.book.title } }
        : blank();
});

const accessionNos = computed(() => form.value.accession_text.split(/\r?\n/).map((line) => line.trim()).filter(Boolean));
const err = (key) => errors.value[key]?.[0] ?? null;

async function save() {
    saving.value = true;
    errors.value = {};
    const fields = Object.fromEntries(['authors', 'isbn', 'publisher', 'edition', 'language', 'subject', 'shelf'].map((key) => [key, form.value[key]?.trim() || null]));
    const body = { title: form.value.title, ...fields, price_minor: form.value.price_minor };
    try {
        if (props.book) {
            await api.updateBook(props.book.id, { ...body, is_active: form.value.is_active, base_version: props.book.version });
            toast.success(t('library.books.saved'));
        } else {
            const first = form.value.numbering === 'own' ? { accession_nos: accessionNos.value } : { copies: wholeNumber(form.value.copies) ?? 0 };
            await api.createBook({ ...body, ...first });
            toast.success(t('library.books.added'));
        }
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
    <AppDialog :open="open" size="lg" :icon="BookPlus" :title="book ? t('library.books.edit_title') : t('library.books.new')" :description="t('library.books.dialog_text')" @close="emit('close')">
        <form id="library-book" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
            <div class="sm:col-span-2">
                <TranslatedFields v-model="form.title" :label="t('library.fields.title')" required :maxlength="200" :errors="errors" error-prefix="title" autofocus />
            </div>
            <AppField v-slot="{ id }" class="sm:col-span-2" :label="t('library.fields.authors')" :error="err('authors')" optional>
                <input :id="id" v-model="form.authors" class="field-input" maxlength="255" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.fields.subject')" :hint="t('library.fields.subject_hint')" :error="err('subject')" optional>
                <input :id="id" v-model="form.subject" class="field-input" maxlength="100" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.fields.shelf')" :hint="t('library.fields.shelf_hint')" :error="err('shelf')" optional>
                <input :id="id" v-model="form.shelf" class="field-input" maxlength="50" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.fields.publisher')" :error="err('publisher')" optional>
                <input :id="id" v-model="form.publisher" class="field-input" maxlength="150" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.fields.edition')" :error="err('edition')" optional>
                <input :id="id" v-model="form.edition" class="field-input" maxlength="50" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.fields.isbn')" :error="err('isbn')" optional>
                <input :id="id" v-model="form.isbn" class="field-input tabular" maxlength="20" inputmode="numeric" />
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.fields.language')" :error="err('language')" optional>
                <select :id="id" v-model="form.language" class="field-input">
                    <option value="">{{ t('library.fields.any') }}</option>
                    <option v-for="code in ['bn', 'en', 'ar', 'ur', 'hi']" :key="code" :value="code">{{ t(`library.languages.${code}`) }}</option>
                </select>
            </AppField>
            <AppField v-slot="{ id }" :label="t('library.fields.price')" :hint="t('library.fields.price_hint')" :error="err('price_minor')" optional>
                <MoneyInput :id="id" v-model="form.price_minor" :currency="setup.currency.value" />
            </AppField>
            <div v-if="book" class="flex items-end">
                <AppSwitch v-model="form.is_active" show-label :label="t('library.books.active_switch')" />
            </div>

            <fieldset v-if="!book" class="sm:col-span-2 space-y-3 rounded-xl border border-line p-3">
                <legend class="px-1 text-[13px] font-medium text-fg">{{ t('library.books.first_copies') }}</legend>
                <div class="flex flex-wrap gap-3 text-[13px]">
                    <label class="inline-flex items-center gap-2"><input v-model="form.numbering" type="radio" value="auto" class="size-4" />{{ t('library.copies.auto') }}</label>
                    <label class="inline-flex items-center gap-2"><input v-model="form.numbering" type="radio" value="own" class="size-4" />{{ t('library.copies.own') }}</label>
                </div>
                <AppField v-if="form.numbering === 'auto'" v-slot="{ id }" :label="t('library.copies.how_many')" :hint="t('library.copies.how_many_hint')" :error="err('copies')">
                    <input :id="id" v-model="form.copies" class="field-input tabular" inputmode="numeric" maxlength="3" />
                </AppField>
                <AppField v-else v-slot="{ id }" :label="t('library.copies.numbers')" :hint="t('library.copies.numbers_hint')" :error="err('accession_nos') ?? err('accession_nos.0')">
                    <textarea :id="id" v-model="form.accession_text" class="field-input tabular" rows="4" />
                </AppField>
            </fieldset>
        </form>
        <template #footer>
            <AppButton @click="emit('close')">{{ t('library.actions.cancel') }}</AppButton>
            <AppButton type="submit" form="library-book" variant="primary" :loading="saving">{{ t('library.actions.save') }}</AppButton>
        </template>
    </AppDialog>
</template>
