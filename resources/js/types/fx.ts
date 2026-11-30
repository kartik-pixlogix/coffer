/** Settings › Money accounts (D172, D175): App\Http\Controllers\Settings\MoneyAccountsController. */

export type Option = { value: string; label: string };

export type MoneyAccountRow = {
    id: number;
    name: string;
    kind: 'company' | 'side' | 'bank' | 'cash';
    currency: string;
    bankLabel: string | null;
    sideId: number | null;
    side: string | null;
    archived: boolean;
    builtIn: boolean;
    /** What the books carry it at, in paise. */
    balancePaise: number;
    /** What it holds in its own currency (minor units); null for a rupee account. */
    foreignMinor: number | null;
    hasEntries: boolean;
};

export type ConversionRow = {
    id: number;
    convertedOn: string;
    from: string;
    to: string;
    foreign: string;
    amountPaise: number;
    fxPaise: number;
    rate: string;
    reference: string | null;
    voucher: string | null;
};

export type RevaluationRow = {
    invoiceId: number | null;
    moneyAccountId: number | null;
    label: string;
    currency: string;
    foreign: number;
    carrying: number;
    rate: number | null;
    restated: number | null;
    adjustment: number;
};

export type Revaluation = {
    yearEnd: string;
    open: boolean;
    done: boolean;
    rows: RevaluationRow[];
    suggested: Record<string, string | null>;
    history: {
        id: number;
        revaluedOn: string;
        reversedOn: string;
        netPaise: number;
        canUndo: boolean;
    }[];
};
