<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { PenLine, Trash2, UserX } from 'lucide-vue-next';
import { AppBadge, AppButton, AppDialog, AppField, AppSwitch, DateInput, EmptyState, PageFrame, PhoneInput, confirmAction, toast } from '@/ui';
import { useResource } from '@/lib/useResource';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney, formatNumber, phoneText } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import { fineTone, loanState, loanTone, titleOf } from '../lib';
import FineActions from '../components/FineActions.vue';
import LoanActions from '../components/LoanActions.vue';

/**
 * One member: their card, the books they have and had, and their fines.
 * Who manages changes the card number, stops or renews the membership, and
 * (for "other" members) the name and contact; a student's or staff
 * member's name and phone live on their own record.
 */
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();
const route = useRoute();
const router = useRouter();
const view = useResource(() => api.member(route.params.id));
const member = computed(() => view.data.value?.data ?? null);
const owed = computed(() => (member.value?.fines ?? []).filter((fine) => fine.status === 'due').reduce((sum, fine) => sum + fine.amount_minor, 0));

const editing = ref(false);
const form = ref({});
const errors = ref({});
const saving = ref(false);
function edit() {
    const m = member.value;
    form.value = { card_no: m.card_no, is_active: m.is_active, expires_on: m.expires_on ?? '', name: m.name, phone: m.phone ?? '', email: m.email ?? '' };
    errors.value = {};
    editing.value = true;
}
async function save() {
    saving.value = true;
    errors.value = {};
    const body = { card_no: form.value.card_no.trim(), is_active: form.value.is_active, expires_on: form.value.expires_on || null, base_version: member.value.version };
    if (member.value.type === 'other') Object.assign(body, { name: form.value.name.trim(), phone: form.value.phone || null, email: form.value.email.trim() || null });
    try {
        await api.updateMember(member.value.id, body);
        toast.success(t('library.members.saved'));
        editing.value = false;
        view.reload();
    } catch (error) {
        if (error.code === 'version_conflict') {
            toast.error(t('library.conflict'));
            editing.value = false;
            view.reload();
        } else {
            errors.value = error.errors ?? {};
            if (!error.errors) toast.error(error.message);
        }
    } finally {
        saving.value = false;
    }
}
async function remove() {
    const yes = await confirmAction({ title: t('library.members.remove_title'), message: t('library.members.remove_text', { name: member.value.name }), confirmLabel: t('library.actions.remove'), danger: true });
    if (!yes) return;
    try {
        await api.removeMember(member.value.id, member.value.version);
        toast.success(t('library.members.removed'));
        router.push({ name: 'library-members' });
    } catch (error) {
        toast.error(error.message);
    }
}
const err = (key) => errors.value[key]?.[0] ?? null;
</script>

<template>
    <PageFrame guide="library.guide.member" :title="member?.name ?? ''" :description="member ? [t('library.fields.card_n', { card: member.card_no }), member.detail].filter(Boolean).join(' · ') : ''" width="lg" :resource="view" :not-found="{ icon: UserX, title: t('library.members.not_found') }">
        <template v-if="member && setup.can('manage')" #actions>
            <AppButton :icon="PenLine" @click="edit">{{ t('library.actions.edit') }}</AppButton>
            <AppButton variant="danger-soft" :icon="Trash2" @click="remove">{{ t('library.actions.remove') }}</AppButton>
        </template>

        <template v-if="member">
            <div class="mb-4 flex flex-wrap gap-1.5">
                <AppBadge>{{ t(`library.member_types.${member.type}`) }}</AppBadge>
                <AppBadge :tone="member.is_active ? 'ok' : 'neutral'">{{ t(member.is_active ? 'library.members.active' : 'library.members.stopped') }}</AppBadge>
                <AppBadge v-if="member.expires_on" tone="outline">{{ t('library.members.until', { date: formatDate(member.expires_on) }) }}</AppBadge>
                <AppBadge tone="brand">{{ t('library.desk.has_books', { n: formatNumber(member.open_loans) }) }}</AppBadge>
                <AppBadge v-if="owed" tone="warn">{{ t('library.desk.fines_due', { amount: formatMoney({ amount: owed, currency: member.fines.find((fine) => fine.status === 'due').currency }) }) }}</AppBadge>
                <AppBadge v-if="member.phone" tone="outline">{{ phoneText(member.phone) }}</AppBadge>
                <AppBadge v-if="member.email" tone="outline">{{ member.email }}</AppBadge>
            </div>

            <section class="card mb-4 p-4">
                <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('library.members.books') }}</h2>
                <EmptyState v-if="!member.loans.length" :title="t('library.members.no_books')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="loan in member.loans" :key="loan.id" class="flex flex-wrap items-start justify-between gap-2 py-2.5 text-[13px]">
                        <div class="min-w-0">
                            <p class="font-medium text-fg">{{ titleOf(loan.book?.title) }} <span class="text-muted tabular">· {{ loan.copy?.accession_no }}</span></p>
                            <p class="text-muted">{{ t('library.loans.line', { issued: formatDate(loan.issued_on), due: formatDate(loan.due_on) }) }}<template v-if="loan.returned_on"> · {{ t('library.loans.back_on', { date: formatDate(loan.returned_on) }) }}</template></p>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <AppBadge :tone="loanTone(loanState(loan))">{{ loanState(loan) === 'late' ? t('library.desk.days_late', { n: formatNumber(loan.days_late) }) : t(`library.loan_states.${loanState(loan)}`) }}</AppBadge>
                            <LoanActions :loan="loan" @changed="view.reload()" />
                        </div>
                    </li>
                </ul>
            </section>

            <section class="card p-4">
                <h2 class="mb-2 text-[15px] font-semibold text-fg">{{ t('library.fines.title') }}</h2>
                <EmptyState v-if="!member.fines.length" :title="t('library.members.no_fines')" />
                <ul v-else class="divide-y divide-line">
                    <li v-for="fine in member.fines" :key="fine.id" class="flex flex-wrap items-start justify-between gap-2 py-2.5 text-[13px]">
                        <div class="min-w-0">
                            <p class="font-medium text-fg">{{ formatMoney({ amount: fine.amount_minor, currency: fine.currency }) }} · {{ t(`library.fine_kinds.${fine.kind}`) }}</p>
                            <p class="text-muted">{{ titleOf(fine.book?.title) }}<template v-if="fine.bill_number"> · {{ t('library.fines.bill_no', { number: fine.bill_number }) }}</template><template v-if="fine.reason"> · {{ fine.reason }}</template></p>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <AppBadge :tone="fineTone(fine.status)">{{ t(`library.fine_status.${fine.status}`) }}</AppBadge>
                            <FineActions :fine="fine" :student="member.type === 'student'" @changed="view.reload()" />
                        </div>
                    </li>
                </ul>
            </section>
        </template>

        <AppDialog :open="editing" :title="t('library.members.edit_title')" @close="editing = false">
            <form id="library-member-edit" class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
                <AppField v-if="member?.type === 'other'" v-slot="{ id }" class="sm:col-span-2" :label="t('library.fields.name')" :error="err('name')">
                    <input :id="id" v-model="form.name" class="field-input" maxlength="150" required />
                </AppField>
                <AppField v-if="member?.type === 'other'" v-slot="{ id }" :label="t('library.fields.phone')" :error="err('phone')" optional>
                    <PhoneInput :id="id" v-model="form.phone" :invalid="!!err('phone')" />
                </AppField>
                <AppField v-if="member?.type === 'other'" v-slot="{ id }" :label="t('library.fields.email')" :error="err('email')" optional>
                    <input :id="id" v-model="form.email" type="email" class="field-input" maxlength="150" />
                </AppField>
                <AppField v-slot="{ id }" :label="t('library.fields.card_no')" :error="err('card_no')">
                    <input :id="id" v-model="form.card_no" class="field-input tabular" maxlength="30" required />
                </AppField>
                <AppField v-slot="{ id }" :label="t('library.fields.expires_on')" :hint="t('library.fields.expires_hint')" :error="err('expires_on')" optional>
                    <DateInput :id="id" v-model="form.expires_on" />
                </AppField>
                <div class="sm:col-span-2">
                    <AppSwitch v-model="form.is_active" show-label :label="t('library.members.active_switch')" />
                </div>
            </form>
            <template #footer>
                <AppButton @click="editing = false">{{ t('library.actions.cancel') }}</AppButton>
                <AppButton type="submit" form="library-member-edit" variant="primary" :loading="saving">{{ t('library.actions.save') }}</AppButton>
            </template>
        </AppDialog>
    </PageFrame>
</template>
