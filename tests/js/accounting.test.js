import { describe, expect, it } from 'vitest';
import {
    accountTree,
    amountText,
    autoAllocate,
    bpToPercent,
    documentTaxTotals,
    percentToBp,
    taxSplit,
    daysUntilDue,
    documentPayload,
    documentTotals,
    isCredit,
    lineAmount,
    quantityMilli,
    sideOf,
    statusKey,
    formLines,
    journalPayload,
    lineTotals,
    monthOf,
    csvPreview,
    guessBankColumns,
    matchTotal,
    openingForm,
    openingPayload,
    openingTotals,
    normalizeAmountText,
    parseAmount,
    postableAccounts,
    statusTone,
    todayIn,
} from '../../Modules/Accounting/resources/js/lib.js';
import { moduleRoutes } from './support/moduleRoutes.js';

describe('Accounting screens', () => {
    it('registers its screens with the app shell, each a lazy page', () => {
        const names = moduleRoutes.map((route) => route.name);
        expect(names).toEqual(
            expect.arrayContaining(['accounting', 'accounting-journal-new', 'accounting-journal', 'accounting-approvals', 'accounting-accounts', 'accounting-reports', 'accounting-setup']),
        );
        moduleRoutes
            .filter((route) => route.meta.module === 'accounting')
            .forEach((route) => {
                expect(typeof route.component).toBe('function');
                expect(route.meta.ns).toContain('accounting');
            });
        expect(moduleRoutes.find((route) => route.name === 'accounting-approvals').meta.module).toBe('accounting');
    });

    it('reads typed amounts exactly, in Bangla or English digits, with separators', () => {
        expect(normalizeAmountText('১,২৫০.৫০')).toBe('1250.50');
        expect(parseAmount('১,২৫০.৫০', 'BDT')).toBe(125050);
        expect(parseAmount('1 250.5', 'BDT')).toBe(125050);
        expect(parseAmount('৳500', 'BDT')).toBe(50000);
        expect(parseAmount('', 'BDT')).toBe(0);
        // 0.1 + 0.2 never drifts: text math, not floats.
        expect(parseAmount('0.1', 'BDT') + parseAmount('0.2', 'BDT')).toBe(30);
        expect(parseAmount('12.345', 'BDT')).toBeNull();
        expect(parseAmount('-5', 'BDT')).toBeNull();
        expect(parseAmount('abc', 'BDT')).toBeNull();
        // Currencies without minor units.
        expect(parseAmount('1500', 'JPY')).toBe(1500);
        expect(amountText(125050, 'BDT')).toBe('1250.50');
        expect(amountText(0, 'BDT')).toBe('');
    });

    it('adds up the lines and says when the entry can be sent', () => {
        // Money fields (MoneyInput): minor units, null when empty, <field>_bad while what is typed is not an amount.
        const lines = [
            { account_id: 'a', debit: 100000, credit: null },
            { account_id: 'b', debit: null, credit: 60000 },
        ];
        expect(lineTotals(lines)).toMatchObject({ debit: 100000, credit: 60000, difference: 40000, balanced: false });

        lines.push({ account_id: 'c', debit: null, credit: 40000 });
        expect(lineTotals(lines)).toMatchObject({ difference: 0, balanced: true, invalid: false });

        // Both sides on one line, or an unreadable amount, never balances.
        expect(lineTotals([...lines, { account_id: 'd', debit: 500, credit: 500 }]).balanced).toBe(false);
        expect(lineTotals([...lines, { account_id: 'd', debit: null, debit_bad: true, credit: null }])).toMatchObject({ balanced: false, invalid: true });
        expect(lineTotals([{ account_id: 'a', debit: 100, credit: null }, { account_id: '', debit: null, credit: 100 }]).balanced).toBe(false);
        expect(lineTotals([{ account_id: 'a', debit: 0, credit: null }, { account_id: 'b', debit: null, credit: 0 }]).balanced).toBe(false);
    });

    it('sends only filled lines, amounts in minor units, empty optional parts left out', () => {
        const body = journalPayload(
            {
                entry_date: '2026-10-15',
                narration: '  Rent  ',
                lines: [
                    { account_id: 'rent', debit: 2000000, credit: null, cost_centre_id: 'branch', memo: ' October ' },
                    { account_id: 'cash', debit: null, credit: 2000000, cost_centre_id: '', memo: '' },
                    { account_id: '', debit: null, credit: null, cost_centre_id: '', memo: '' },
                ],
            },
        );
        expect(body).toEqual({
            entry_date: '2026-10-15',
            narration: 'Rent',
            lines: [
                { account_id: 'rent', debit_minor: 2000000, cost_centre_id: 'branch', memo: 'October' },
                { account_id: 'cash', credit_minor: 2000000 },
            ],
        });
    });

    it('turns a saved journal back into form lines, the company itself as no cost centre', () => {
        const lines = formLines(
            { lines: [{ account_id: 'a', debit_minor: 150, credit_minor: 0, cost_centre_id: 'company', memo: null }, { account_id: 'b', debit_minor: 0, credit_minor: 150, cost_centre_id: 'branch', memo: 'x' }] },
            'company',
        );
        expect(lines).toEqual([
            { account_id: 'a', debit: 150, credit: null, cost_centre_id: '', memo: '' },
            { account_id: 'b', debit: null, credit: 150, cost_centre_id: 'branch', memo: 'x' },
        ]);
    });

    it('nests accounts in code order with their depth, and offers only active non-group accounts for lines', () => {
        const accounts = [
            { id: 'cash', code: '1110', parent_id: 'current', is_group: false, status: 'active' },
            { id: 'assets', code: '1000', parent_id: null, is_group: true, status: 'active' },
            { id: 'current', code: '1100', parent_id: 'assets', is_group: true, status: 'active' },
            { id: 'bank', code: '1120', parent_id: 'current', is_group: false, status: 'archived' },
            { id: 'orphan', code: '9999', parent_id: 'gone', is_group: false, status: 'active' },
        ];
        const { roots, flat } = accountTree(accounts);
        expect(flat.map((account) => [account.code, account.depth])).toEqual([
            ['1000', 0],
            ['1100', 1],
            ['1110', 2],
            ['1120', 2],
            ['9999', 0],
        ]);
        expect(roots[0].children[0].children.map((account) => account.id)).toEqual(['cash', 'bank']);
        expect(postableAccounts(accounts).map((account) => account.id)).toEqual(['cash', 'orphan']);
    });

    it('gives statuses a tone, and knows today and the month in the company timezone', () => {
        expect(statusTone('posted')).toBe('ok');
        expect(statusTone('pending_approval')).toBe('warn');
        expect(statusTone('rejected')).toBe('bad');
        expect(statusTone('other')).toBe('neutral');
        // 20:00 UTC on 14 October is already 15 October in Dhaka.
        expect(todayIn('Asia/Dhaka', new Date('2026-10-14T20:00:00Z'))).toBe('2026-10-15');
        expect(monthOf('2026-02-10')).toEqual({ from: '2026-02-01', to: '2026-02-28' });
        expect(monthOf('2028-02-10').to).toBe('2028-02-29');
    });
});

describe('Accounting receivables and payables screens', () => {
    it('registers the sales and purchases screens on their own addresses', () => {
        const routes = Object.fromEntries(moduleRoutes.map((route) => [route.name, route]));
        expect(routes['accounting-sales'].meta.side).toBe('sales');
        expect(routes['accounting-purchases'].meta.side).toBe('purchases');
        expect(routes['accounting-customers'].meta.role).toBe('customers');
        expect(routes['accounting-receipts'].meta.type).toBe('receipt');
        expect(routes['accounting-payments'].meta.type).toBe('payment');
    });

    it('reads quantities and works out line amounts like the server (integers, half up)', () => {
        expect(quantityMilli('1.5')).toBe(1500);
        expect(quantityMilli('১.২৫')).toBe(1250);
        expect(quantityMilli('2')).toBe(2000);
        expect(quantityMilli('1.2345')).toBeNull();
        expect(quantityMilli('-1')).toBeNull();
        expect(lineAmount(1500, 100000)).toBe(150000);
        expect(lineAmount(3000, 33333)).toBe(99999);
        // 0.333 x 1.50 = 0.4995 -> rounds half up to 0.50
        expect(lineAmount(333, 150)).toBe(50);
        expect(lineAmount(null, 100)).toBeNull();

        const totals = documentTotals([{ quantity: '1.5', price: 100000 }, { quantity: '3', price: 33333 }, { quantity: 'x', price: 100 }]);
        expect(totals).toEqual({ amounts: [150000, 99999, null], total: 249999, invalid: true });
        expect(documentTotals([{ quantity: '1', price: null }, { quantity: '1', price: null, price_bad: true }])).toEqual({ amounts: [0, null], total: 0, invalid: true });
    });

    it('sends a document with filled lines only, prices in minor units', () => {
        const body = documentPayload(
            {
                party_id: 'p', issue_date: '2026-10-15', due_date: '', reference: ' PO-7 ', notes: '',
                lines: [
                    { description: ' Desk ', quantity: '২', price: 150000, account_id: 'sales', cost_centre_id: 'branch' },
                    { description: '', quantity: '1', price: null, account_id: '', cost_centre_id: '' },
                ],
            },
        );
        expect(body).toEqual({
            party_id: 'p', issue_date: '2026-10-15', reference: 'PO-7', notes: null,
            lines: [{ description: 'Desk', quantity: '2', unit_price_minor: 150000, account_id: 'sales', cost_centre_id: 'branch' }],
        });
    });

    it('fills the oldest due documents first, as far as the money goes', () => {
        const documents = [
            { id: 'late', due_date: '2026-09-01', issue_date: '2026-08-01', balance_minor: 300 },
            { id: 'new', due_date: '2026-11-01', issue_date: '2026-10-01', balance_minor: 500 },
            { id: 'mid', due_date: '2026-10-01', issue_date: '2026-09-01', balance_minor: 400 },
        ];
        expect(autoAllocate(documents, 600)).toEqual({ late: 300, mid: 300 });
        expect(autoAllocate(documents, 5000)).toEqual({ late: 300, mid: 400, new: 500 });
        expect(autoAllocate(documents, 0)).toEqual({});
    });

    it('knows sides, credits, status words and how many days are left', () => {
        expect(sideOf('credit_note')).toBe('sales');
        expect(sideOf('vendor_credit')).toBe('purchases');
        expect(isCredit('bill')).toBe(false);
        expect(statusKey('credit_note', 'paid')).toBe('accounting.credit_statuses.paid');
        expect(statusKey('invoice', 'paid')).toBe('accounting.doc_statuses.paid');
        expect(statusKey('credit_note', 'void')).toBe('accounting.doc_statuses.void');
        expect(daysUntilDue('2026-10-20', '2026-10-15')).toBe(5);
        expect(daysUntilDue('2026-10-10', '2026-10-15')).toBe(-5);
        expect(daysUntilDue('2027-03-01', '2027-02-28')).toBe(1);
    });
});

describe('Accounting tax', () => {
    it('works out VAT like the server: on top, or inside prices, integers half up', () => {
        expect(taxSplit(100000, 1500, false)).toEqual({ net: 100000, tax: 15000 });
        expect(taxSplit(333, 1500, false)).toEqual({ net: 333, tax: 50 });
        expect(taxSplit(1000, 1500, true)).toEqual({ net: 870, tax: 130 });
        expect(taxSplit(115000, 1500, true)).toEqual({ net: 100000, tax: 15000 });
        expect(taxSplit(500, 0, true)).toEqual({ net: 500, tax: 0 });
        expect(taxSplit(null, 1500, false)).toEqual({ net: null, tax: null });
    });

    it('adds up net, VAT and total of the lines being written', () => {
        const codes = [{ id: 'vat15', rate_bp: 1500 }, { id: 'vat75', rate_bp: 750 }];
        const lines = [
            { quantity: '1', price: 100000, tax_code_id: 'vat15' },
            { quantity: '1', price: 33333, tax_code_id: 'vat75' },
            { quantity: '1', price: 5000, tax_code_id: '' },
        ];
        expect(documentTaxTotals(lines, codes, false)).toMatchObject({ net: 138333, tax: 17500, total: 155833, invalid: false });
        expect(documentTaxTotals([{ quantity: '1', price: 1000, tax_code_id: 'vat15' }], codes, true)).toMatchObject({ net: 870, tax: 130, total: 1000 });
    });

    it('reads rates as percentages and shows basis points back', () => {
        expect(percentToBp('7.5')).toBe(750);
        expect(percentToBp('১৫')).toBe(1500);
        expect(percentToBp('100')).toBe(10000);
        expect(percentToBp('100.01')).toBeNull();
        expect(percentToBp('7.555')).toBeNull();
        expect(bpToPercent(750)).toBe('7.5');
        expect(bpToPercent(1500)).toBe('15');
        expect(bpToPercent(5)).toBe('0.05');
    });
});

describe('Accounting opening balances and year end', () => {
    const form = {
        opening_date: '2026-07-01',
        accounts: [
            { account_id: 'cash', debit: 500000, credit: null },
            { account_id: 'capital', debit: null, credit: 400000 },
            { account_id: '', debit: null, credit: null },
        ],
        customers: [{ party_id: 'karim', reference: ' OLD-17 ', issue_date: '2026-05-10', due_date: '', amount: 150000 }],
        vendors: [{ party_id: 'paper', reference: '', issue_date: '2026-06-20', due_date: '2026-07-20', amount: 80050 }],
    };

    it('adds debits and credits, customers on the debit side and vendors on the credit side', () => {
        expect(openingTotals(form)).toEqual({ debit: 650000, credit: 480050, difference: 169950, invalid: false });
        expect(openingTotals({ ...form, vendors: [{ ...form.vendors[0], amount: null, amount_bad: true }] }).invalid).toBe(true);
    });

    it('sends filled lines only, accounts first, in minor units', () => {
        const body = openingPayload(form);
        expect(body.opening_date).toBe('2026-07-01');
        expect(body.lines).toEqual([
            { kind: 'account', account_id: 'cash', debit_minor: 500000 },
            { kind: 'account', account_id: 'capital', credit_minor: 400000 },
            { kind: 'customer', party_id: 'karim', amount_minor: 150000, issue_date: '2026-05-10', reference: 'OLD-17' },
            { kind: 'vendor', party_id: 'paper', amount_minor: 80050, issue_date: '2026-06-20', due_date: '2026-07-20', reference: null },
        ]);
    });

    it('turns saved opening balances back into form rows', () => {
        const rows = openingForm({
            opening_date: '2026-07-01',
            lines: [
                { kind: 'account', account_id: 'cash', debit_minor: 500000, credit_minor: 0 },
                { kind: 'vendor', party_id: 'paper', amount_minor: 80050, reference: null, issue_date: '2026-06-20', due_date: '2026-07-20' },
            ],
        });
        expect(rows.accounts).toEqual([{ account_id: 'cash', debit: 500000, credit: null }]);
        expect(rows.customers).toEqual([]);
        expect(rows.vendors[0]).toEqual({ party_id: 'paper', amount: 80050, reference: '', issue_date: '2026-06-20', due_date: '2026-07-20' });
    });

    it('registers the opening balances screen', () => {
        expect(moduleRoutes.find((route) => route.name === 'accounting-opening')?.meta.module).toBe('accounting');
    });
});

describe('Accounting bank matching', () => {
    it('reads the heading row and first lines of a statement, quotes and all', () => {
        const text = '\uFEFFDate;Narration;Withdrawal;Deposit\r\n03/10/2026;"Cash; deposit";;"1,500.00"\r\n\r\n06/10/2026;Rent "Oct";200.00;\r\n';
        expect(csvPreview(text)).toEqual({
            columns: ['Date', 'Narration', 'Withdrawal', 'Deposit'],
            rows: [['03/10/2026', 'Cash; deposit', '', '1,500.00'], ['06/10/2026', 'Rent Oct', '200.00', '']],
        });
        expect(csvPreview('')).toEqual({ columns: [], rows: [] });
    });

    it('guesses columns from English or Bangla headings', () => {
        expect(guessBankColumns(['Txn Date', 'Particulars', 'Cheque No', 'Withdrawal', 'Deposit', 'Balance'])).toEqual({
            date: 'Txn Date', description: 'Particulars', reference: 'Cheque No', amount: '', money_in: 'Deposit', money_out: 'Withdrawal',
        });
        expect(guessBankColumns(['তারিখ', 'বিবরণ', 'টাকা'])).toMatchObject({ date: 'তারিখ', description: 'বিবরণ', amount: 'টাকা' });
    });

    it('adds the book lines chosen and says when they are exactly the statement line', () => {
        const lines = [{ id: 'a', amount_minor: -20000 }, { id: 'b', amount_minor: -3000 }, { id: 'c', amount_minor: -17000 }];
        expect(matchTotal(lines, ['a'], -20000)).toEqual({ total: -20000, exact: true });
        expect(matchTotal(lines, ['b', 'c'], -20000)).toEqual({ total: -20000, exact: true });
        expect(matchTotal(lines, ['b'], -20000)).toEqual({ total: -3000, exact: false });
        expect(matchTotal(lines, [], 0)).toEqual({ total: 0, exact: false });
    });

    it('registers the bank matching screen', () => {
        expect(moduleRoutes.find((route) => route.name === 'accounting-bank')?.meta.module).toBe('accounting');
    });
});

describe('posting below a money account\'s floor', () => {
    it('asks for a reason on a warning and sends again with it; a cancel keeps the error', async () => {
        const { confirmingFloor } = await import('../../Modules/Accounting/resources/js/api.js');
        const { dialog, closeDialog } = await import('../../resources/js/lib/dialogs.js');
        const warning = Object.assign(new Error('1110 Cash in hand would be -500.00'), { code: 'below_floor_warning' });
        const sent = [];
        const send = async (extra) => {
            sent.push(extra);
            if (!extra.allow_negative) throw warning;
            return { data: { status: 'posted' } };
        };

        const posting = confirmingFloor(send);
        await Promise.resolve();
        await Promise.resolve();
        expect(dialog.open).toBe(true);
        expect(dialog.options.reason).toBe('required');
        expect(dialog.options.message).toBe(warning.message);
        closeDialog({ reason: 'Deposit comes tomorrow' });
        await expect(posting).resolves.toEqual({ data: { status: 'posted' } });
        expect(sent).toEqual([{}, { allow_negative: true, negative_reason: 'Deposit comes tomorrow' }]);

        const cancelled = confirmingFloor(send);
        await Promise.resolve();
        await Promise.resolve();
        closeDialog(null);
        await expect(cancelled).rejects.toBe(warning);
    });

    it('passes a block straight through without asking', async () => {
        const { confirmingFloor } = await import('../../Modules/Accounting/resources/js/api.js');
        const block = Object.assign(new Error('below'), { code: 'below_floor' });
        await expect(confirmingFloor(async () => { throw block; })).rejects.toBe(block);
    });
});
