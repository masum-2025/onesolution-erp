<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { BookOpen, ImageMinus, ImagePlus, PenLine, Plus, Trash2 } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, EmptyState, PageFrame, confirmAction, toast, wholeNumber } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import { copyTone, titleOf } from '../lib';
import BookDialog from '../components/BookDialog.vue';

/**
 * One book: its details and cover, and each numbered copy (its register
 * number, barcode and state). Who manages adds copies, gives a copy a
 * barcode, marks it damaged, lost or withdrawn, and removes what was never
 * lent. A copy out on loan changes only at the desk.
 */
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();
const route = useRoute();
const router = useRouter();
const view = useResource(() => api.book(route.params.id));
const book = computed(() => view.data.value?.data ?? null);
const copies = computed(() => book.value?.copy_list ?? []);
const manage = computed(() => setup.can('manage'));

const editOpen = ref(false);
const busy = ref(null);

async function run(key, action, done) {
    busy.value = key;
    try {
        await action();
        if (done) toast.success(done);
        view.reload();
        return true;
    } catch (error) {
        toast.error(error.code === 'version_conflict' ? t('library.conflict') : error.errors?.image?.[0] ?? error.message);
        if (error.code === 'version_conflict') view.reload();
        return false;
    } finally {
        busy.value = null;
    }
}

const coverInput = ref(null);
function pickCover(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    const max = setup.rules.value.image_max_kb;
    if (max && file.size > max * 1024) return toast.error(t('library.books.cover_too_big', { max: formatNumber(max) }));
    run('cover', () => api.setCover(book.value.id, file), t('library.books.cover_saved'));
}
async function removeCover() {
    if (await confirmAction({ title: t('library.books.cover_remove'), message: t('library.books.cover_remove_text'), confirmLabel: t('library.actions.remove'), danger: true })) {
        run('cover', () => api.removeCover(book.value.id), t('library.books.cover_removed'));
    }
}
async function removeBook() {
    const yes = await confirmAction({ title: t('library.books.remove_title'), message: t('library.books.remove_text', { title: titleOf(book.value.title) }), confirmLabel: t('library.actions.remove'), danger: true });
    if (yes && await run('book', () => api.removeBook(book.value.id, book.value.version), t('library.books.removed'))) router.push({ name: 'library-books' });
}

// Adding copies: how many new numbers, or the register's own numbers.
const adding = ref(false);
const addForm = ref({ numbering: 'auto', copies: '1', text: '' });
const addErrors = ref({});
async function addCopies() {
    addErrors.value = {};
    const body = addForm.value.numbering === 'own'
        ? { accession_nos: addForm.value.text.split(/\r?\n/).map((line) => line.trim()).filter(Boolean) }
        : { copies: wholeNumber(addForm.value.copies) ?? 0 };
    busy.value = 'add';
    try {
        await api.addCopies(book.value.id, body);
        toast.success(t('library.copies.added'));
        adding.value = false;
        addForm.value = { numbering: 'auto', copies: '1', text: '' };
        view.reload();
    } catch (error) {
        addErrors.value = error.errors ?? {};
        if (!error.errors) toast.error(error.message);
    } finally {
        busy.value = null;
    }
}

// One copy's barcode, state and note.
const copy = ref(null);
const copyForm = ref({});
function editCopy(row) {
    copy.value = row;
    copyForm.value = { barcode: row.barcode ?? '', status: row.status, note: row.note ?? '' };
}
async function saveCopy() {
    const body = { barcode: copyForm.value.barcode.trim() || null, note: copyForm.value.note.trim() || null, base_version: copy.value.version };
    if (copy.value.status !== 'on_loan') body.status = copyForm.value.status;
    if (await run(`copy-${copy.value.id}`, () => api.updateCopy(copy.value.id, body), t('library.copies.saved'))) copy.value = null;
}
async function removeCopy(row) {
    const yes = await confirmAction({ title: t('library.copies.remove_title'), message: t('library.copies.remove_text', { number: row.accession_no }), confirmLabel: t('library.actions.remove'), danger: true });
    if (yes) run(`copy-${row.id}`, () => api.removeCopy(row.id, row.version), t('library.copies.removed'));
}
</script>

<template>
    <PageFrame guide="library.guide.book" :title="book ? titleOf(book.title) : t('library.books.title')" :description="book?.authors ?? ''" width="lg" :resource="view" :not-found="{ icon: BookOpen, title: t('library.books.not_found') }">
        <template v-if="book && manage" #actions>
            <AppButton :icon="PenLine" @click="editOpen = true">{{ t('library.actions.edit') }}</AppButton>
            <AppButton variant="danger-soft" :icon="Trash2" :loading="busy === 'book'" @click="removeBook">{{ t('library.actions.remove') }}</AppButton>
        </template>

        <template v-if="book">
            <section class="card mb-4 flex flex-wrap gap-4 p-4">
                <div class="shrink-0">
                    <img v-if="book.cover_url" :src="book.cover_url" alt="" class="h-40 w-28 rounded-lg object-cover" />
                    <div v-else class="grid h-40 w-28 place-items-center rounded-lg bg-surface-2 text-muted"><BookOpen class="size-8" aria-hidden="true" /></div>
                    <div v-if="manage" class="mt-2 flex gap-1">
                        <input ref="coverInput" type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" @change="pickCover" />
                        <AppButton size="sm" :icon="ImagePlus" :loading="busy === 'cover'" :aria-label="t('library.books.cover_set')" @click="coverInput.click()" />
                        <AppButton v-if="book.cover_url" size="sm" :icon="ImageMinus" :aria-label="t('library.books.cover_remove')" @click="removeCover" />
                    </div>
                </div>
                <dl class="grid min-w-0 flex-1 grid-cols-2 gap-x-4 gap-y-2 text-[13px] sm:grid-cols-3">
                    <div v-for="key in ['subject', 'shelf', 'publisher', 'edition', 'isbn']" :key="key">
                        <dt class="text-muted">{{ t(`library.fields.${key}`) }}</dt>
                        <dd class="text-fg">{{ book[key] || '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted">{{ t('library.fields.language') }}</dt>
                        <dd class="text-fg">{{ book.language ? t(`library.languages.${book.language}`) : '—' }}</dd>
                    </div>
                    <div>
                        <dt class="text-muted">{{ t('library.fields.price') }}</dt>
                        <dd class="text-fg">{{ book.price_minor !== null ? formatMoney({ amount: book.price_minor, currency: book.currency }) : '—' }}</dd>
                    </div>
                    <div class="col-span-2 flex flex-wrap items-end gap-1.5">
                        <AppBadge tone="ok">{{ t('library.books.in_n', { n: formatNumber(book.copies?.available ?? 0) }) }}</AppBadge>
                        <AppBadge tone="brand">{{ t('library.books.out_n', { n: formatNumber(book.copies?.on_loan ?? 0) }) }}</AppBadge>
                        <AppBadge v-if="!book.is_active">{{ t('library.books.inactive') }}</AppBadge>
                    </div>
                </dl>
            </section>

            <section class="card p-4">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-[15px] font-semibold text-fg">{{ t('library.copies.title', { n: formatNumber(copies.length) }) }}</h2>
                    <AppButton v-if="manage && !adding" size="sm" :icon="Plus" @click="adding = true">{{ t('library.copies.add') }}</AppButton>
                </div>

                <form v-if="adding" class="mb-4 space-y-3 rounded-xl border border-line p-3" @submit.prevent="addCopies">
                    <div class="flex flex-wrap gap-3 text-[13px]">
                        <label class="inline-flex items-center gap-2"><input v-model="addForm.numbering" type="radio" value="auto" class="size-4" />{{ t('library.copies.auto') }}</label>
                        <label class="inline-flex items-center gap-2"><input v-model="addForm.numbering" type="radio" value="own" class="size-4" />{{ t('library.copies.own') }}</label>
                    </div>
                    <AppField v-if="addForm.numbering === 'auto'" v-slot="{ id }" :label="t('library.copies.how_many')" :error="addErrors.copies?.[0]">
                        <input :id="id" v-model="addForm.copies" class="field-input tabular sm:max-w-40" inputmode="numeric" maxlength="3" />
                    </AppField>
                    <AppField v-else v-slot="{ id }" :label="t('library.copies.numbers')" :hint="t('library.copies.numbers_hint')" :error="addErrors.accession_nos?.[0] ?? addErrors['accession_nos.0']?.[0]">
                        <textarea :id="id" v-model="addForm.text" class="field-input tabular" rows="4" />
                    </AppField>
                    <div class="flex gap-2">
                        <AppButton type="submit" variant="primary" size="sm" :loading="busy === 'add'">{{ t('library.copies.add') }}</AppButton>
                        <AppButton size="sm" @click="adding = false">{{ t('library.actions.cancel') }}</AppButton>
                    </div>
                </form>

                <EmptyState v-if="!copies.length" :icon="BookOpen" :title="t('library.copies.empty_title')" :text="t('library.copies.empty_text')" />
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-[13px]">
                        <thead>
                            <tr class="text-start text-muted">
                                <th class="py-2 pe-3 text-start font-medium">{{ t('library.copies.number') }}</th>
                                <th class="py-2 pe-3 text-start font-medium">{{ t('library.copies.barcode') }}</th>
                                <th class="py-2 pe-3 text-start font-medium">{{ t('library.copies.state') }}</th>
                                <th class="py-2 pe-3 text-start font-medium">{{ t('library.copies.acquired') }}</th>
                                <th v-if="manage" class="py-2"><span class="sr-only">{{ t('library.actions.label') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line">
                            <tr v-for="row in copies" :key="row.id">
                                <td class="py-2 pe-3 font-medium tabular">{{ row.accession_no }}</td>
                                <td class="py-2 pe-3 tabular text-fg-2">{{ row.barcode || '—' }}</td>
                                <td class="py-2 pe-3">
                                    <AppBadge :tone="copyTone(row.status)">{{ t(`library.copy_status.${row.status}`) }}</AppBadge>
                                    <p v-if="row.note" class="mt-0.5 text-[12px] text-muted">{{ row.note }}</p>
                                </td>
                                <td class="py-2 pe-3 text-fg-2">{{ row.acquired_on ? formatDate(row.acquired_on) : '—' }}</td>
                                <td v-if="manage" class="py-2 text-end whitespace-nowrap">
                                    <AppButton size="sm" variant="ghost" :icon="PenLine" :aria-label="t('library.actions.edit')" @click="editCopy(row)" />
                                    <AppButton v-if="row.status !== 'on_loan'" size="sm" variant="ghost" :icon="Trash2" :loading="busy === `copy-${row.id}`" :aria-label="t('library.actions.remove')" @click="removeCopy(row)" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>

        <BookDialog :open="editOpen" :book="book" @close="editOpen = false" @saved="editOpen = false; view.reload()" @conflict="editOpen = false; view.reload()" />

        <AppDialog :open="!!copy" :title="t('library.copies.edit_title', { number: copy?.accession_no ?? '' })" @close="copy = null">
            <form v-if="copy" id="library-copy" class="space-y-4" @submit.prevent="saveCopy">
                <AppField v-slot="{ id }" :label="t('library.copies.barcode')" :hint="t('library.copies.barcode_hint')" optional>
                    <input :id="id" v-model="copyForm.barcode" class="field-input tabular" maxlength="50" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('library.copies.state')" :hint="copy.status === 'on_loan' ? t('library.copies.on_loan_hint') : ''">
                    <select :id="id" v-model="copyForm.status" class="field-input" :disabled="copy.status === 'on_loan'">
                        <option v-if="copy.status === 'on_loan'" value="on_loan">{{ t('library.copy_status.on_loan') }}</option>
                        <option v-for="status in ['available', 'damaged', 'lost', 'withdrawn']" :key="status" :value="status">{{ t(`library.copy_status.${status}`) }}</option>
                    </select>
                </AppField>
                <AppField v-slot="{ id }" :label="t('library.copies.note')" optional>
                    <input :id="id" v-model="copyForm.note" class="field-input" maxlength="255" />
                </AppField>
            </form>
            <template #footer>
                <AppButton @click="copy = null">{{ t('library.actions.cancel') }}</AppButton>
                <AppButton type="submit" form="library-copy" variant="primary" :loading="busy === `copy-${copy?.id}`">{{ t('library.actions.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
