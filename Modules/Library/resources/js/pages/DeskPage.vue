<script setup>
import { computed, ref } from 'vue';
import { BookCheck, BookUp, CloudOff, RotateCcw, UserRound, X } from 'lucide-vue-next';
import { AppBadge, AppButton, AppField, AppSegmented, AppSwitch, ErrorState, MoneyInput, PageFrame, SkeletonRows, newOpId } from '@/ui';
import { currentOrganization } from '@/lib/session';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { t } from '@/lib/i18n';
import { libraryApi } from '../api';
import { useLibrarySetup } from '../setup';
import { loanState, loanTone, sendOrKeep, signal, titleOf } from '../lib';
import ScanBox from '../components/ScanBox.vue';

/**
 * The lending desk, made for a phone or a scanner. Lend: scan the member's
 * card, then each book; the member stays chosen until "Next person". Take
 * back: scan each book (mark it damaged when it is). Without a network (and
 * Offline mode on) each scan is kept on the phone with the codes only and
 * sent later; the server checks limits and fines then.
 */
const api = libraryApi(currentOrganization().id);
const setup = useLibrarySetup();
const mode = ref('issue');
const busy = ref(false);
const message = ref(null); // { tone, text }
const member = ref(null); // lookup answer: { member, loans, fines } or { offline: true, code }
const done = ref([]); // this visit's steps, newest first
const damaged = ref(false);
const damageMinor = ref(null);
const scanBox = ref(null);

const dueFines = computed(() => (member.value?.fines ?? []).reduce((sum, fine) => sum + fine.amount_minor, 0));
const lateCount = computed(() => (member.value?.loans ?? []).filter((loan) => loan.days_late > 0).length);

function say(tone, text) {
    message.value = { tone, text };
    signal(tone === 'ok');
}

function changeMode(value) {
    mode.value = value;
    message.value = null;
    damaged.value = false;
    damageMinor.value = null;
}

function nextPerson() {
    member.value = null;
    done.value = [];
    message.value = null;
    scanBox.value?.focus();
}

async function scanned(code) {
    message.value = null;
    if (mode.value === 'return') return giveBack(code);
    if (!member.value) return findMember(code);
    return lend(code);
}

async function findMember(code) {
    busy.value = true;
    try {
        const found = (await api.lookup(code)).data;
        if (found.kind === 'member') {
            member.value = found;
            done.value = [];
            const blocked = !found.member.is_active;
            say(blocked ? 'bad' : 'ok', blocked ? t('library.desk.member_stopped') : t('library.desk.member_found', { name: found.member.name }));
        } else {
            say('warn', t('library.desk.scan_card_first', { title: titleOf(found.book?.title) }));
        }
    } catch (error) {
        if (error.code === 'network') {
            // No network: take the card as typed; the server checks it when the scans are sent.
            member.value = { offline: true, code, loans: [], fines: [] };
            say('warn', t('library.desk.offline_card', { code }));
        } else {
            say('bad', error.message);
        }
    } finally {
        busy.value = false;
    }
}

async function lend(code) {
    busy.value = true;
    const card = member.value.offline ? member.value.code : member.value.member.card_no;
    try {
        const sent = await sendOrKeep(() => api.issue({ copy: code, member: card, op_id: newOpId() }), { action: 'issue', copy: code, member: card });
        if (sent.sent) {
            const loan = sent.result.data;
            done.value.unshift({ id: loan.id, kind: 'issued', title: titleOf(loan.book?.title), copy: loan.copy?.accession_no, due: loan.due_on });
            member.value.loans = [...(member.value.loans ?? []), loan];
            say('ok', sent.result.message ?? t('library.desk.issued'));
        } else {
            done.value.unshift({ id: newOpId(), kind: 'kept', copy: code });
            say('warn', t('library.desk.kept'));
        }
    } catch (error) {
        say('bad', error.message);
    } finally {
        busy.value = false;
    }
}

async function giveBack(code) {
    busy.value = true;
    const body = { copy: code, condition: damaged.value ? 'damaged' : 'good' };
    try {
        const sent = await sendOrKeep(
            () => api.receive({ ...body, ...(damaged.value && damageMinor.value ? { damage_minor: damageMinor.value } : {}), op_id: newOpId() }),
            { action: 'return', ...body },
        );
        if (sent.sent) {
            const { loan, fines } = sent.result.data;
            const owed = fines.reduce((sum, fine) => sum + fine.amount_minor, 0);
            done.value.unshift({ id: loan.id, kind: 'returned', title: titleOf(loan.book?.title), copy: loan.copy?.accession_no, member: loan.member?.name, late: loan.days_late, owed, currency: fines[0]?.currency });
            say(owed > 0 ? 'warn' : 'ok', owed > 0 ? t('library.desk.returned_fine', { amount: formatMoney({ amount: owed, currency: fines[0].currency }) }) : t('library.desk.returned'));
        } else {
            done.value.unshift({ id: newOpId(), kind: 'kept', copy: code });
            say('warn', t('library.desk.kept'));
        }
        damaged.value = false;
        damageMinor.value = null;
    } catch (error) {
        say('bad', error.message);
    } finally {
        busy.value = false;
    }
}

const messageClass = { ok: 'bg-ok-soft text-ok', warn: 'bg-warn-soft text-warn', bad: 'bg-bad-soft text-bad' };
const scanLabel = computed(() => {
    if (mode.value === 'return') return t('library.desk.scan_book_back');
    return member.value ? t('library.desk.scan_book') : t('library.desk.scan_card');
});
</script>

<template>
    <PageFrame guide="library.guide.desk" :guide-settings="{ name: 'module-settings', params: { module: 'library' } }" :title="t('library.desk.title')" :description="t('library.desk.text')" width="md">
        <SkeletonRows v-if="setup.loading.value && !setup.data.value" :rows="3" />
        <ErrorState v-else-if="setup.error.value" :error="setup.error.value" @retry="setup.reload()" />
        <p v-else-if="!setup.can('desk')" class="card p-4 text-[13.5px] text-muted">{{ t('library.desk.no_access') }}</p>
        <div v-else class="space-y-4">
            <AppSegmented
                :model-value="mode"
                block
                :label="t('library.desk.title')"
                :options="[{ value: 'issue', label: t('library.desk.mode_issue') }, { value: 'return', label: t('library.desk.mode_return') }]"
                @update:model-value="changeMode"
            />

            <section class="card space-y-3 p-4">
                <div v-if="mode === 'issue' && member" class="flex items-start justify-between gap-3 rounded-xl bg-surface-2 p-3">
                    <div class="flex min-w-0 gap-3">
                        <UserRound class="mt-0.5 size-5 shrink-0 text-muted" aria-hidden="true" />
                        <div class="min-w-0">
                            <p v-if="member.offline" class="font-semibold text-fg"><CloudOff class="me-1 inline size-4" aria-hidden="true" />{{ t('library.desk.card_no', { code: member.code }) }}</p>
                            <template v-else>
                                <p class="font-semibold text-fg">{{ member.member.name }}</p>
                                <p class="text-[12.5px] text-muted">{{ [member.member.card_no, member.member.detail].filter(Boolean).join(' · ') }}</p>
                                <div class="mt-1.5 flex flex-wrap gap-1.5">
                                    <AppBadge :tone="member.member.is_active ? 'ok' : 'bad'">{{ t(member.member.is_active ? 'library.members.active' : 'library.members.stopped') }}</AppBadge>
                                    <AppBadge tone="outline">{{ t('library.desk.has_books', { n: formatNumber(member.loans.length) }) }}</AppBadge>
                                    <AppBadge v-if="lateCount" tone="bad">{{ t('library.desk.late_books', { n: formatNumber(lateCount) }) }}</AppBadge>
                                    <AppBadge v-if="dueFines" tone="warn">{{ t('library.desk.fines_due', { amount: formatMoney({ amount: dueFines, currency: member.fines[0].currency }) }) }}</AppBadge>
                                </div>
                            </template>
                        </div>
                    </div>
                    <AppButton size="sm" :icon="X" @click="nextPerson">{{ t('library.desk.next_person') }}</AppButton>
                </div>

                <ScanBox ref="scanBox" :label="scanLabel" :busy="busy" autofocus @code="scanned" />

                <div v-if="mode === 'return'" class="grid gap-3 sm:grid-cols-2">
                    <AppSwitch v-model="damaged" show-label :label="t('library.desk.came_damaged')" />
                    <AppField v-if="damaged" v-slot="{ id }" :label="t('library.desk.damage_charge')" :hint="t('library.desk.damage_hint')" optional>
                        <MoneyInput :id="id" v-model="damageMinor" :currency="setup.currency.value" />
                    </AppField>
                </div>

                <p v-if="message" class="rounded-xl px-4 py-3 text-[14px] font-medium" :class="messageClass[message.tone]" role="status" aria-live="polite">{{ message.text }}</p>
            </section>

            <section v-if="mode === 'issue' && member && !member.offline && member.loans.length" class="card p-4">
                <h2 class="mb-2 text-[14px] font-semibold text-fg">{{ t('library.desk.books_with_member') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="loan in member.loans" :key="loan.id" class="flex flex-wrap items-center justify-between gap-2 py-2 text-[13px]">
                        <span class="min-w-0">{{ titleOf(loan.book?.title) }} <span class="text-muted tabular">· {{ loan.copy?.accession_no }}</span></span>
                        <AppBadge :tone="loanTone(loanState(loan))">{{ t('library.desk.due_on', { date: formatDate(loan.due_on) }) }}</AppBadge>
                    </li>
                </ul>
            </section>

            <section v-if="done.length" class="card p-4">
                <h2 class="mb-2 text-[14px] font-semibold text-fg">{{ t('library.desk.just_done') }}</h2>
                <ul class="divide-y divide-line">
                    <li v-for="step in done" :key="step.id" class="flex items-start gap-2 py-2 text-[13px]">
                        <component :is="step.kind === 'issued' ? BookUp : step.kind === 'returned' ? BookCheck : CloudOff" class="mt-0.5 size-4 shrink-0 text-muted" aria-hidden="true" />
                        <div class="min-w-0 flex-1">
                            <p v-if="step.kind === 'kept'" class="text-warn">{{ t('library.desk.kept_line', { code: step.copy }) }}</p>
                            <template v-else>
                                <p class="text-fg">{{ step.title }} <span class="text-muted tabular">· {{ step.copy }}</span></p>
                                <p v-if="step.kind === 'issued'" class="text-muted">{{ t('library.desk.due_on', { date: formatDate(step.due) }) }}</p>
                                <p v-else class="text-muted">
                                    {{ step.member }}<template v-if="step.late"> · {{ t('library.desk.days_late', { n: formatNumber(step.late) }) }}</template>
                                    <template v-if="step.owed"> · <span class="text-warn">{{ formatMoney({ amount: step.owed, currency: step.currency }) }}</span></template>
                                </p>
                            </template>
                        </div>
                    </li>
                </ul>
                <AppButton v-if="mode === 'issue' && member" class="mt-3" size="sm" :icon="RotateCcw" @click="nextPerson">{{ t('library.desk.next_person') }}</AppButton>
            </section>
        </div>
    </PageFrame>
</template>
