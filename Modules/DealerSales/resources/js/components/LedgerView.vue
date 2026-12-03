<script setup>
import { computed } from 'vue';
import { ScrollText } from 'lucide-vue-next';
import { AppBadge, DateInput } from '@/ui';
import { formatDate } from '@/lib/format';
import { t } from '@/lib/i18n';
import { collectionTone, money } from '../lib';

/**
 * A dealer's statement between two days: the books (opening, each invoice,
 * credit note and receipt with the running balance, closing), cheques still
 * in hand (not yet money), money cleared but on no invoice yet, and the
 * security deposit. Used on the dealer's account and in the portal; the
 * page loads the data and picks the days.
 */
const props = defineProps({
    data: { type: Object, default: null },
    loading: Boolean,
    error: { type: Object, default: null },
});
const from = defineModel('from', { type: String, default: '' });
const to = defineModel('to', { type: String, default: '' });
const currency = computed(() => props.data?.currency ?? null);
const books = computed(() => props.data?.books ?? null);
</script>

<template>
    <div>
        <div class="mb-4 flex flex-wrap items-end gap-3 print:hidden">
            <label class="text-[13px]">
                <span class="mb-1 block text-muted">{{ t('dealer_sales.ledger.from') }}</span>
                <DateInput v-model="from" not-future />
            </label>
            <label class="text-[13px]">
                <span class="mb-1 block text-muted">{{ t('dealer_sales.ledger.to') }}</span>
                <DateInput v-model="to" not-future />
            </label>
        </div>

        <p v-if="loading && !data" class="card px-5 py-4 text-[13px] text-muted">{{ t('dealer_sales.common.loading') }}</p>
        <p v-else-if="error" class="card px-5 py-4 text-[13px] text-bad">{{ error.message }}</p>
        <template v-else-if="data">
            <section class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.ledger.closing', { day: formatDate(data.to) }) }}</p><p class="text-[18px] font-semibold tabular-nums">{{ books ? money(books.closing_minor, currency) : '—' }}</p></div>
                <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.ledger.in_hand') }}</p><p class="text-[18px] font-semibold tabular-nums">{{ money(data.cheques_in_hand_minor, currency) }}</p></div>
                <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.collections.on_account') }}</p><p class="text-[18px] font-semibold tabular-nums">{{ money(data.on_account_minor, currency) }}</p></div>
                <div class="card p-4"><p class="text-[12.5px] text-muted">{{ t('dealer_sales.deposits.balance') }}</p><p class="text-[18px] font-semibold tabular-nums">{{ money(data.deposit_minor, currency) }}</p></div>
            </section>

            <section class="card mb-5 overflow-x-auto">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.ledger.books', { from: formatDate(data.from), to: formatDate(data.to) }) }}</h2>
                <div v-if="!books" class="px-5 py-6 text-center">
                    <ScrollText class="mx-auto mb-2 size-6 text-muted" aria-hidden="true" />
                    <p class="text-[13.5px] text-muted">{{ t('dealer_sales.ledger.no_books') }}</p>
                </div>
                <table v-else class="w-full text-[13.5px]">
                    <thead class="border-b border-line text-[12.5px] text-muted">
                        <tr>
                            <th class="px-4 py-2 text-start font-medium">{{ t('dealer_sales.ledger.date') }}</th>
                            <th class="px-3 py-2 text-start font-medium">{{ t('dealer_sales.ledger.entry') }}</th>
                            <th class="px-3 py-2 text-start font-medium">{{ t('dealer_sales.ledger.due') }}</th>
                            <th class="px-3 py-2 text-end font-medium">{{ t('dealer_sales.fields.amount') }}</th>
                            <th class="px-4 py-2 text-end font-medium">{{ t('dealer_sales.ledger.balance') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        <tr class="text-muted">
                            <td class="px-4 py-2" colspan="4">{{ t('dealer_sales.ledger.opening') }}</td>
                            <td class="px-4 py-2 text-end tabular-nums">{{ money(books.opening_minor, currency) }}</td>
                        </tr>
                        <tr v-for="row in books.rows" :key="`${row.kind}-${row.id}`">
                            <td class="whitespace-nowrap px-4 py-2">{{ formatDate(row.date) }}</td>
                            <td class="px-3 py-2">{{ t(`dealer_sales.ledger_kinds.${row.kind}`) }} <span class="font-mono text-[12px] text-muted" dir="ltr">{{ row.number }}</span></td>
                            <td class="whitespace-nowrap px-3 py-2 text-muted">{{ row.due_date ? formatDate(row.due_date) : '' }}</td>
                            <td class="px-3 py-2 text-end tabular-nums" :class="row.amount_minor < 0 ? 'text-ok' : ''">{{ money(row.amount_minor, currency) }}</td>
                            <td class="px-4 py-2 text-end font-medium tabular-nums">{{ money(row.balance_minor, currency) }}</td>
                        </tr>
                        <tr v-if="!books.rows.length"><td class="px-4 py-3 text-muted" colspan="5">{{ t('dealer_sales.ledger.nothing') }}</td></tr>
                    </tbody>
                    <tfoot class="border-t border-line font-semibold">
                        <tr>
                            <td class="px-4 py-2" colspan="4">{{ t('dealer_sales.ledger.closing_row') }}</td>
                            <td class="px-4 py-2 text-end tabular-nums">{{ money(books.closing_minor, currency) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </section>

            <section v-if="data.cheques_in_hand.length" class="card">
                <h2 class="border-b border-line px-5 py-3 text-[14.5px] font-semibold">{{ t('dealer_sales.ledger.in_hand') }}</h2>
                <p class="px-5 pt-3 text-[12.5px] text-muted">{{ t('dealer_sales.ledger.in_hand_hint') }}</p>
                <ul class="divide-y divide-line">
                    <li v-for="row in data.cheques_in_hand" :key="row.id" class="flex flex-wrap items-center gap-x-4 gap-y-1 px-5 py-3 text-[13.5px]">
                        <span class="min-w-0 flex-1">{{ row.bank_name }} · <span dir="ltr">#{{ row.cheque_no }}</span> · {{ formatDate(row.cheque_date) }}</span>
                        <span class="font-medium tabular-nums">{{ money(row.amount_minor, currency) }}</span>
                        <AppBadge :tone="collectionTone(row.status)" dot>{{ t(`dealer_sales.collection_status.${row.status}`) }}</AppBadge>
                    </li>
                </ul>
            </section>
        </template>
    </div>
</template>
