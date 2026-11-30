import type { TaxOptions } from '@/types/tax';

/** Invoicing (Phase 13, D165–D170): App\Services\Invoicing\InvoicePresenter's shapes. */

export type Option = { value: string; label: string };

export type ClientKind = 'registered' | 'unregistered' | 'foreign';

export type ClientRow = {
    id: number;
    name: string;
    legalName: string | null;
    kind: ClientKind;
    kindLabel: string;
    gstin: string | null;
    stateCode: string | null;
    stateName: string | null;
    country: string | null;
    billingAddress: string | null;
    contactName: string | null;
    email: string | null;
    ccEmails: string | null;
    phone: string | null;
    paymentTermsDays: number | null;
    notes: string | null;
    currency: string;
    archived: boolean;
    outstandingPaise: number;
};

export type Tone = 'neutral' | 'pos' | 'warn' | 'neg' | 'info';

export type InvoiceStatus =
    | 'draft'
    | 'issued'
    | 'overdue'
    | 'part_paid'
    | 'paid'
    | 'credited'
    | 'written_off';

export type InvoiceRow = {
    id: number;
    number: string | null;
    client: string;
    clientId: number;
    issueDate: string;
    dueDate: string;
    totalPaise: number;
    balancePaise: number;
    /** INR, or the currency the invoice is billed in (D173). */
    currency: string;
    foreignTotalMinor: number | null;
    foreignBalanceMinor: number | null;
    status: InvoiceStatus;
    statusLabel: string;
    tone: Tone;
    daysOverdue: number;
    sent: boolean;
    recurring: boolean;
};

export type QuoteRow = {
    id: number;
    number: string;
    client: string;
    clientId: number;
    issueDate: string;
    validUntil: string | null;
    totalPaise: number;
    currency: string;
    foreignTotalMinor: number | null;
    status: 'draft' | 'sent' | 'accepted' | 'declined' | 'converted';
    statusLabel: string;
    tone: Tone;
    invoiceId: number | null;
};

export type RecurringRow = {
    id: number;
    name: string;
    client: string;
    clientId: number;
    frequency: 'monthly' | 'quarterly';
    frequencyLabel: string;
    nextIssueOn: string;
    endsOn: string | null;
    lastIssuedOn: string | null;
    totalPaise: number;
    autoSend: boolean;
    active: boolean;
};

export type BillingLine = {
    id: number;
    description: string;
    hsnSac: string | null;
    unit: string | null;
    quantity: string;
    unitPaise: number;
    /** The price in the document's currency, for a foreign-currency document. */
    foreignUnitMinor: number | null;
    foreignTaxableMinor: number | null;
    rateBps: number;
    taxablePaise: number;
    cgstPaise: number;
    sgstPaise: number;
    igstPaise: number;
};

export type Supply = 'intra' | 'inter' | 'import' | 'export';

export type EditorClient = {
    id: number;
    name: string;
    kind: ClientKind;
    gstin: string | null;
    placeOfSupply: string | null;
    supply: Supply;
    paymentTermsDays: number;
    email: string | null;
    currency: string;
};

export type EditorOptions = {
    clients: EditorClient[];
    categories: Option[];
    partners: Option[];
    projects: Option[];
    tax: TaxOptions;
    pooled: boolean;
    paymentTermsDays: number;
    today: string;
    /** The last rate used per foreign currency, as "83.25" (D171). */
    rates: Record<string, string | null>;
    currencies: Option[];
    /** Letters of undertaking on file (D174). */
    luts: { arn: string; validFrom: string; validTo: string }[];
};

export type DocumentKind = 'invoice' | 'quote' | 'recurring';

/** A document opened in the editor. */
export type EditorDocument = {
    id: number;
    clientId: number;
    categoryId: number | null;
    projectId: number | null;
    broughtInBy: number | null;
    notes: string | null;
    terms: string | null;
    lines: BillingLine[];
    currency: string;
    exchangeRate: string | null;
    exportOption: 'lut' | 'igst' | null;
    number?: string | null;
    issueDate?: string;
    dueDate?: string;
    validUntil?: string | null;
    name?: string;
    frequency?: 'monthly' | 'quarterly';
    nextIssueOn?: string;
    endsOn?: string | null;
    paymentTermsDays?: number | null;
    autoSend?: boolean;
    active?: boolean;
};

export type InvoiceDetail = InvoiceRow & {
    supply: Supply;
    exchangeRate: string | null;
    exportOption: 'lut' | 'igst' | null;
    lutArn: string | null;
    payablePaise: number;
    settledPaise: number;
    placeOfSupply: string;
    category: string;
    project: string | null;
    broughtInBy: string | null;
    notes: string | null;
    terms: string | null;
    subtotalPaise: number;
    cgstPaise: number;
    sgstPaise: number;
    igstPaise: number;
    receivedPaise: number;
    tdsPaise: number;
    creditedPaise: number;
    writtenOffPaise: number;
    lines: (BillingLine & {
        creditablePaise: number;
        creditableMinor: number | null;
    })[];
    clientDetail: ClientRow;
    paymentLinkUrl: string | null;
    sentAt: string | null;
    remindersSent: number;
    quoteId: number | null;
    payments: {
        id: number;
        receivedOn: string;
        amountPaise: number;
        tdsPaise: number;
        tdsSection: string | null;
        method: string;
        reference: string | null;
        account: string;
        voucher: string | null;
        gateway: boolean;
        foreignMinor: number | null;
        rate: string | null;
        fxPaise: number;
    }[];
    creditNotes: {
        id: number;
        number: string;
        issuedOn: string;
        reason: string;
        totalPaise: number;
        foreignTotalMinor: number | null;
    }[];
    writeOffs: {
        id: number;
        writtenOffOn: string;
        amountPaise: number;
        foreignMinor: number | null;
        reason: string;
        voucher: string | null;
    }[];
    accounts: (Option & { currency: string })[];
    razorpayReady: boolean;
};

export type AgingBucket = 'current' | 'd30' | 'd60' | 'd90' | 'older';

export type Aging = {
    asOf: string;
    buckets: Record<AgingBucket, number>;
    total: number;
    ledger: number;
    clients: {
        id: number;
        name: string;
        buckets: Record<AgingBucket, number>;
        total: number;
        oldest: number;
    }[];
    invoices: {
        id: number;
        number: string;
        client: string;
        clientId: number;
        issueDate: string;
        dueDate: string;
        total: number;
        balance: number;
        currency: string;
        foreignBalance: number | null;
        daysOverdue: number;
        bucket: AgingBucket;
    }[];
};
