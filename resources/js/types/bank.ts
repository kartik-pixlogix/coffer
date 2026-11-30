/** Bank import and reconciliation (Phase 15, D176–D180): App\Http\Controllers\BankController. */

export type Option = { value: string; label: string };

export type BankOptions = {
    expenseCategories: Option[];
    incomeCategories: Option[];
    partners: Option[];
    accounts: Option[];
    pooled: boolean;
};

export type BankAccountRow = {
    id: number;
    name: string;
    bankLabel: string | null;
    bookPaise: number;
    statementPaise: number | null;
    unmatched: number;
    lastStatementTo: string | null;
    reconciledTo: string | null;
};

export type BankRule = {
    id: number;
    name: string;
    contains: string;
    direction: 'in' | 'out' | 'any';
    action: 'expense' | 'income' | 'ignore';
    categoryId: number | null;
    category: string | null;
    partnerId: number | null;
    moneyAccountId: number | null;
    active: boolean;
};

export type Suggestion = {
    kind: 'entry' | 'invoice' | 'transfer' | 'rule';
    id: number | null;
    label: string;
    detail: string | null;
};

export type BankLineRow = {
    id: number;
    date: string;
    narration: string;
    reference: string | null;
    amountPaise: number;
    balancePaise: number | null;
    status: 'unmatched' | 'matched' | 'ignored';
    voucher: string | null;
    memo: string | null;
    rule: string | null;
    suggestions: Suggestion[];
};

export type ReconciliationSummary = {
    asOf: string;
    statement: number | null;
    book: number;
    difference: number | null;
    unmatched: { count: number; in: number; out: number };
    unbooked: {
        id: number;
        date: string;
        voucher: string | null;
        memo: string | null;
        amount: number;
    }[];
    lockedTo: string | null;
};

export type StatementColumns = {
    date: number | null;
    valueDate: number | null;
    narration: number | null;
    reference: number | null;
    debit: number | null;
    credit: number | null;
    amount: number | null;
    drcr: number | null;
    balance: number | null;
};

export type ImportPreview = {
    counts: {
        rows: number;
        new: number;
        duplicates: number;
        errors: number;
        in: number;
        out: number;
    };
    from: string | null;
    to: string | null;
    closing: number | null;
    balanceBreak: number | null;
    order: string;
    errors: { row: number; message: string }[];
    lines: {
        row: number;
        date: string;
        narration: string;
        reference: string | null;
        amount: number;
        balance: number | null;
        duplicate: boolean;
    }[];
};
