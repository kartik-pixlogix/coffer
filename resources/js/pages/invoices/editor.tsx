import { Head, Link, router } from '@inertiajs/react';
import { Check, FileText, Plus, RefreshCw, Trash2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { PageHeader } from '@/components/shell/page-header';
import { AlertBanner } from '@/components/ui/alert-banner';
import { AmountInput } from '@/components/ui/amount-input';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { IconButton } from '@/components/ui/icon-button';
import { Select } from '@/components/ui/select';
import { TableWrap } from '@/components/ui/table-wrap';
import { Textarea } from '@/components/ui/textarea';
import { TextInput } from '@/components/ui/text-input';
import { Toggle } from '@/components/ui/toggle';
import {
    CURRENCY_SYMBOLS,
    formatCurrency,
    formatInr,
    formatRate,
    parseRate,
} from '@/lib/format';
import { jsonRequest } from '@/lib/json-request';
import {
    addDays,
    blankLine,
    priceLine,
    quantityMilli,
    totals,
} from '@/lib/invoice-math';
import type { DraftLine } from '@/lib/invoice-math';
import { index as clientsIndex } from '@/routes/clients';
import { show as exchangeRate } from '@/routes/exchange-rates';
import {
    index as invoicesIndex,
    show as showInvoice,
    store as storeInvoice,
    update as updateInvoice,
} from '@/routes/invoices';
import {
    show as showQuote,
    store as storeQuote,
    update as updateQuote,
} from '@/routes/quotes';
import {
    store as storeRecurring,
    update as updateRecurring,
} from '@/routes/recurring';
import type {
    DocumentKind,
    EditorDocument,
    EditorOptions,
} from '@/types/invoicing';

type Props = {
    kind: DocumentKind;
    document: EditorDocument | null;
    presetClientId: number | null;
    options: EditorOptions;
};

const TITLES: Record<DocumentKind, [string, string]> = {
    invoice: ['New invoice', 'Edit draft invoice'],
    quote: ['New quote', 'Edit quote'],
    recurring: ['New recurring invoice', 'Edit recurring invoice'],
};

const SUPPLY_NOTE = {
    intra: 'Same state: CGST + SGST',
    inter: 'Another state: IGST',
    import: 'Import',
    export: 'Export of services',
} as const;

/**
 * The invoice, quote and recurring-invoice editor (D166–D168). Lines are priced live for the
 * client's place of supply the way the server prices them on save; a draft invoice can be
 * saved, or saved and issued (which takes the next INV number and posts it).
 */
export default function InvoiceEditor({
    kind,
    document: doc,
    presetClientId,
    options,
}: Props) {
    const { tax, today } = options;
    const defaultRate = tax.registered ? 1800 : 0;
    const [clientId, setClientId] = useState<string>(
        String(doc?.clientId ?? presetClientId ?? ''),
    );
    const client = options.clients.find((c) => String(c.id) === clientId);
    const terms = client?.paymentTermsDays ?? options.paymentTermsDays;

    const [issueDate, setIssueDate] = useState(doc?.issueDate ?? today);
    const [dueDate, setDueDate] = useState(
        doc?.dueDate ?? addDays(today, terms),
    );
    const [dueTouched, setDueTouched] = useState(doc?.dueDate !== undefined);
    const [validUntil, setValidUntil] = useState<string | null>(
        doc?.validUntil ?? (kind === 'quote' ? addDays(today, 30) : null),
    );
    const [name, setName] = useState(doc?.name ?? 'Monthly retainer');
    const [frequency, setFrequency] = useState<string>(
        doc?.frequency ?? 'monthly',
    );
    const [nextIssueOn, setNextIssueOn] = useState(
        doc?.nextIssueOn ?? addDays(today, 1),
    );
    const [endsOn, setEndsOn] = useState<string | null>(doc?.endsOn ?? null);
    const [termsDays, setTermsDays] = useState<string>(
        doc?.paymentTermsDays != null ? String(doc.paymentTermsDays) : '',
    );
    const [autoSend, setAutoSend] = useState(doc?.autoSend ?? true);
    const [categoryId, setCategoryId] = useState<string>(
        String(doc?.categoryId ?? options.categories[0]?.value ?? ''),
    );
    const [broughtInBy, setBroughtInBy] = useState<string>(
        String(doc?.broughtInBy ?? options.partners[0]?.value ?? ''),
    );
    const [projectId, setProjectId] = useState<string>(
        doc?.projectId ? String(doc.projectId) : '',
    );
    const [notes, setNotes] = useState(doc?.notes ?? '');
    const [termsText, setTermsText] = useState(doc?.terms ?? '');
    const [lines, setLines] = useState<DraftLine[]>(
        doc && doc.lines.length > 0
            ? doc.lines.map((l) => ({
                  key: `l-${l.id}`,
                  description: l.description,
                  hsnSac: l.hsnSac ?? '',
                  unit: l.unit ?? '',
                  quantity: l.quantity,
                  unitPaise: l.foreignUnitMinor ?? l.unitPaise,
                  rateBps: l.rateBps,
              }))
            : [blankLine(defaultRate)],
    );
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState<'save' | 'issue' | null>(null);

    const supply = client?.supply ?? 'intra';
    const currency = client?.currency ?? doc?.currency ?? 'INR';
    const foreign = currency !== 'INR';
    const [rateText, setRateText] = useState<string>(
        doc?.exchangeRate ?? '',
    );
    const [rateNote, setRateNote] = useState<string | null>(null);
    const [fetching, setFetching] = useState(false);
    const shownRate =
        rateText === '' && foreign ? (options.rates[currency] ?? '') : rateText;
    const rateMicro = foreign ? parseRate(shownRate) : null;
    const lutOn = (date: string) =>
        options.luts.find((l) => l.validFrom <= date && l.validTo >= date);
    const lut = lutOn(issueDate);
    const [exportChoice, setExportChoice] = useState<string>(
        doc?.exportOption ?? '',
    );
    const exportOption =
        supply === 'export' && tax.registered
            ? exportChoice || (lut ? 'lut' : 'igst')
            : null;
    const exportIgst = exportOption === 'igst';
    const priced = useMemo(
        () =>
            lines.map((l) =>
                priceLine(
                    l,
                    supply,
                    tax.registered,
                    foreign ? (rateMicro ?? 0) : null,
                    exportIgst,
                ),
            ),
        [lines, supply, tax.registered, foreign, rateMicro, exportIgst],
    );
    const money = (minor: number) => formatCurrency(minor, currency);

    const fetchEcb = () => {
        setFetching(true);
        void jsonRequest<{ rate: string | null; date: string | null }>(
            exchangeRate({ query: { currency, date: issueDate } }).url,
        ).then((r) => {
            setFetching(false);

            if (r.ok && r.data.rate) {
                setRateText(r.data.rate);
                setRateNote(
                    `ECB rate for ${r.data.date ?? issueDate}. Check it against the RBI reference rate.`,
                );
            } else {
                setRateNote('The ECB rate couldn’t be fetched. Type the rate.');
            }
        });
    };
    const sum = totals(priced);
    const interState = supply === 'inter' || supply === 'import';

    const pickClient = (value: string) => {
        setClientId(value);
        const next = options.clients.find((c) => String(c.id) === value);

        if (next && !dueTouched) {
            setDueDate(addDays(issueDate, next.paymentTermsDays));
        }
    };

    const pickIssueDate = (value: string) => {
        setIssueDate(value);

        if (!dueTouched) {
            setDueDate(addDays(value, terms));
        }
    };

    const change = (key: string, patch: Partial<DraftLine>) =>
        setLines((all) =>
            all.map((l) => (l.key === key ? { ...l, ...patch } : l)),
        );

    const submit = (issue: boolean) => {
        const payload = {
            client_id: clientId,
            category_id: categoryId || null,
            brought_in_by: broughtInBy || null,
            project_id: projectId || null,
            notes: notes.trim() || null,
            terms: termsText.trim() || null,
            exchange_rate: foreign ? shownRate : null,
            export_option: exportOption,
            lines: lines.map((l) => ({
                description: l.description,
                hsn_sac: l.hsnSac,
                unit: l.unit,
                quantity: l.quantity,
                unit_paise: l.unitPaise ?? -1,
                rate_bps: l.rateBps,
            })),
            ...(kind === 'invoice'
                ? { issue_date: issueDate, due_date: dueDate, issue }
                : kind === 'quote'
                  ? { issue_date: issueDate, valid_until: validUntil }
                  : {
                        name,
                        frequency,
                        next_issue_on: nextIssueOn,
                        ends_on: endsOn,
                        payment_terms_days: termsDays === '' ? null : termsDays,
                        auto_send: autoSend,
                        active: doc?.active ?? true,
                    }),
        };
        const url =
            kind === 'invoice'
                ? doc
                    ? updateInvoice(doc.id).url
                    : storeInvoice().url
                : kind === 'quote'
                  ? doc
                      ? updateQuote(doc.id).url
                      : storeQuote().url
                  : doc
                    ? updateRecurring(doc.id).url
                    : storeRecurring().url;
        const visit = {
            preserveScroll: true,
            onStart: () => setSaving(issue ? 'issue' : 'save'),
            onFinish: () => setSaving(null),
            onError: (e: Record<string, string>) => setErrors(e),
        };

        if (doc) {
            router.put(url, payload, visit);
        } else {
            router.post(url, payload, visit);
        }
    };

    const back =
        kind === 'invoice' && doc
            ? showInvoice(doc.id).url
            : kind === 'quote' && doc
              ? showQuote(doc.id).url
              : invoicesIndex({
                    query:
                        kind === 'invoice'
                            ? {}
                            : {
                                  tab:
                                      kind === 'quote' ? 'quotes' : 'recurring',
                              },
                }).url;
    const title = TITLES[kind][doc ? 1 : 0];

    return (
        <>
            <Head title={title} />
            <PageHeader
                kicker="Invoicing"
                title={doc?.number ? `${title} ${doc.number}` : title}
                crumbs={[
                    { title: 'Invoices', href: invoicesIndex().url },
                    { title },
                ]}
            />

            {options.clients.length === 0 && (
                <AlertBanner
                    variant="info"
                    title="Add a client first"
                    action={
                        <Link
                            className="cf-btn cf-btn--secondary"
                            href={clientsIndex().url}
                        >
                            Clients
                        </Link>
                    }
                >
                    Invoices go to a client: their GSTIN or state decides the
                    tax.
                </AlertBanner>
            )}

            <section className="cf-card iv-card" aria-labelledby="iv-who">
                <h2 id="iv-who" className="cf-dot-title t-title">
                    {kind === 'recurring' ? 'Retainer' : 'Details'}
                </h2>
                <div className="iv-grid">
                    {kind === 'recurring' && (
                        <TextInput
                            label="Name"
                            value={name}
                            maxLength={120}
                            onChange={(e) => setName(e.target.value)}
                            error={errors.name}
                        />
                    )}
                    <Select
                        label="Client"
                        value={clientId}
                        placeholder="Pick a client"
                        options={options.clients
                            .filter(
                                (c) =>
                                    kind !== 'recurring' ||
                                    c.currency === 'INR' ||
                                    String(c.id) === clientId,
                            )
                            .map((c) => ({
                                value: String(c.id),
                                label: c.gstin
                                    ? `${c.name} · ${c.gstin}`
                                    : c.currency !== 'INR'
                                      ? `${c.name} · ${c.currency}`
                                      : c.name,
                            }))}
                        onChange={(e) => pickClient(e.target.value)}
                        error={errors.client_id}
                        help={client ? SUPPLY_NOTE[supply] : undefined}
                    />
                    {kind === 'invoice' && (
                        <>
                            <DatePicker
                                label="Invoice date"
                                value={issueDate}
                                onValueChange={(d) => d && pickIssueDate(d)}
                                error={errors.issue_date}
                            />
                            <DatePicker
                                label="Due date"
                                value={dueDate}
                                onValueChange={(d) => {
                                    if (d) {
                                        setDueDate(d);
                                        setDueTouched(true);
                                    }
                                }}
                                error={errors.due_date}
                                help={`${terms} days’ terms`}
                            />
                        </>
                    )}
                    {kind === 'quote' && (
                        <>
                            <DatePicker
                                label="Quote date"
                                value={issueDate}
                                onValueChange={(d) => d && setIssueDate(d)}
                                error={errors.issue_date}
                            />
                            <DatePicker
                                label="Valid until"
                                value={validUntil}
                                onValueChange={setValidUntil}
                                error={errors.valid_until}
                            />
                        </>
                    )}
                    {kind === 'recurring' && (
                        <>
                            <Select
                                label="How often"
                                value={frequency}
                                options={[
                                    { value: 'monthly', label: 'Every month' },
                                    {
                                        value: 'quarterly',
                                        label: 'Every quarter',
                                    },
                                ]}
                                onChange={(e) => setFrequency(e.target.value)}
                                error={errors.frequency}
                            />
                            <DatePicker
                                label="Next invoice on"
                                value={nextIssueOn}
                                onValueChange={(d) => d && setNextIssueOn(d)}
                                error={errors.next_issue_on}
                                help="A day from the 1st to the 28th"
                            />
                            <DatePicker
                                label="Ends on"
                                value={endsOn}
                                onValueChange={setEndsOn}
                                error={errors.ends_on}
                                help="Optional"
                            />
                            <TextInput
                                label="Payment terms (days)"
                                value={termsDays}
                                inputMode="numeric"
                                placeholder={String(terms)}
                                onChange={(e) =>
                                    setTermsDays(
                                        e.target.value.replace(/\D/g, ''),
                                    )
                                }
                                error={errors.payment_terms_days}
                            />
                        </>
                    )}
                    <Select
                        label="Income category"
                        value={categoryId}
                        placeholder={
                            kind === 'quote'
                                ? 'Decide when invoicing'
                                : undefined
                        }
                        options={options.categories}
                        onChange={(e) => setCategoryId(e.target.value)}
                        error={errors.category_id}
                    />
                    <Select
                        label="Brought in by"
                        value={broughtInBy}
                        placeholder={options.pooled ? 'Pooled' : undefined}
                        options={options.partners}
                        onChange={(e) => setBroughtInBy(e.target.value)}
                        error={errors.brought_in_by}
                    />
                    {options.projects.length > 0 && (
                        <Select
                            label="Project"
                            value={projectId}
                            placeholder="None"
                            options={options.projects}
                            onChange={(e) => setProjectId(e.target.value)}
                            error={errors.project_id}
                        />
                    )}
                    {foreign && kind !== 'recurring' && (
                        <TextInput
                            label={`Exchange rate, ₹ per ${currency}`}
                            value={shownRate}
                            inputMode="decimal"
                            className="t-mono"
                            placeholder="83.25"
                            onChange={(e) => {
                                setRateText(e.target.value);
                                setRateNote(null);
                            }}
                            error={
                                errors.exchange_rate ??
                                (shownRate !== '' && rateMicro === null
                                    ? 'Up to 6 decimals, like 83.25'
                                    : undefined)
                            }
                            help={
                                rateNote ??
                                'The RBI reference rate on the invoice date (GST Rule 34).'
                            }
                            labelAction={
                                <button
                                    type="button"
                                    className="cf-link t-caption"
                                    onClick={fetchEcb}
                                    disabled={fetching}
                                >
                                    <RefreshCw
                                        size={12}
                                        strokeWidth={1.5}
                                        aria-hidden="true"
                                    />{' '}
                                    {fetching ? 'Fetching…' : 'ECB rate'}
                                </button>
                            }
                        />
                    )}
                    {exportOption !== null && kind !== 'recurring' && (
                        <Select
                            label="Export"
                            value={exportOption}
                            options={[
                                {
                                    value: 'lut',
                                    label: lut
                                        ? `Under LUT ${lut.arn}, without IGST`
                                        : 'Under LUT, without IGST',
                                },
                                {
                                    value: 'igst',
                                    label: 'With IGST, claimed back as a refund',
                                },
                            ]}
                            onChange={(e) => setExportChoice(e.target.value)}
                            error={errors.export_option}
                            help={
                                lut
                                    ? 'Zero-rated: the LUT covers this date.'
                                    : 'No LUT on file for this date. Add it in Settings › Tax to export without IGST.'
                            }
                        />
                    )}
                </div>
                {kind === 'recurring' && (
                    <Toggle
                        checked={autoSend}
                        onCheckedChange={setAutoSend}
                        help={
                            client?.email
                                ? `Sent to ${client.email} as each invoice is raised.`
                                : 'Add the client’s billing email to send automatically.'
                        }
                    >
                        Email each invoice automatically
                    </Toggle>
                )}
            </section>

            <section className="cf-card iv-card" aria-labelledby="iv-lines">
                <h2 id="iv-lines" className="cf-dot-title t-title">
                    Lines
                </h2>
                {errors.lines && (
                    <p className="t-caption t-neg m-0" role="alert">
                        {errors.lines}
                    </p>
                )}
                <datalist id="iv-codes">
                    {tax.codes.map((c) => (
                        <option key={c.code} value={c.code}>
                            {c.label}
                        </option>
                    ))}
                </datalist>
                <TableWrap label="Invoice lines">
                    <table className="s3-table iv-lines">
                        <thead>
                            <tr>
                                <th scope="col">Description</th>
                                <th scope="col">HSN/SAC</th>
                                <th scope="col" className="s3-num">
                                    Qty
                                </th>
                                <th scope="col">Unit</th>
                                <th scope="col" className="s3-num">
                                    Price
                                </th>
                                {tax.registered && <th scope="col">GST</th>}
                                <th scope="col" className="s3-num">
                                    Amount
                                </th>
                                <th scope="col">
                                    <span className="cf-sr">Remove</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {lines.map((l, i) => (
                                <tr key={l.key}>
                                    <td>
                                        <TextInput
                                            size="sm"
                                            aria-label={`Line ${i + 1} description`}
                                            value={l.description}
                                            maxLength={255}
                                            onChange={(e) =>
                                                change(l.key, {
                                                    description: e.target.value,
                                                })
                                            }
                                            error={
                                                errors[`lines.${i}.description`]
                                            }
                                        />
                                    </td>
                                    <td className="iv-col-code">
                                        <TextInput
                                            size="sm"
                                            aria-label={`Line ${i + 1} HSN or SAC`}
                                            value={l.hsnSac}
                                            list="iv-codes"
                                            inputMode="numeric"
                                            maxLength={8}
                                            onChange={(e) =>
                                                change(l.key, {
                                                    hsnSac: e.target.value.replace(
                                                        /\D/g,
                                                        '',
                                                    ),
                                                })
                                            }
                                            error={errors[`lines.${i}.hsn_sac`]}
                                        />
                                    </td>
                                    <td className="iv-col-qty">
                                        <TextInput
                                            size="sm"
                                            aria-label={`Line ${i + 1} quantity`}
                                            value={l.quantity}
                                            inputMode="decimal"
                                            onChange={(e) =>
                                                change(l.key, {
                                                    quantity: e.target.value,
                                                })
                                            }
                                            error={
                                                quantityMilli(l.quantity) ===
                                                null
                                                    ? 'Up to 3 decimals'
                                                    : errors[
                                                          `lines.${i}.quantity`
                                                      ]
                                            }
                                        />
                                    </td>
                                    <td className="iv-col-unit">
                                        <TextInput
                                            size="sm"
                                            aria-label={`Line ${i + 1} unit`}
                                            value={l.unit}
                                            maxLength={8}
                                            placeholder="NOS"
                                            onChange={(e) =>
                                                change(l.key, {
                                                    unit: e.target.value.toUpperCase(),
                                                })
                                            }
                                            error={errors[`lines.${i}.unit`]}
                                        />
                                    </td>
                                    <td className="iv-col-price">
                                        <AmountInput
                                            size="sm"
                                            align="right"
                                            prefix={
                                                CURRENCY_SYMBOLS[currency] ??
                                                currency
                                            }
                                            aria-label={`Line ${i + 1} price`}
                                            value={l.unitPaise}
                                            onValueChange={(p) =>
                                                change(l.key, { unitPaise: p })
                                            }
                                            error={
                                                errors[`lines.${i}.unit_paise`]
                                            }
                                        />
                                    </td>
                                    {tax.registered && (
                                        <td className="iv-col-rate">
                                            <Select
                                                aria-label={`Line ${i + 1} GST rate`}
                                                value={String(l.rateBps)}
                                                options={tax.rates.map((r) => ({
                                                    value: String(r.value),
                                                    label: r.label,
                                                }))}
                                                onChange={(e) =>
                                                    change(l.key, {
                                                        rateBps: Number(
                                                            e.target.value,
                                                        ),
                                                    })
                                                }
                                                error={
                                                    errors[
                                                        `lines.${i}.rate_bps`
                                                    ]
                                                }
                                            />
                                        </td>
                                    )}
                                    <td className="s3-num t-money-sm">
                                        {foreign
                                            ? money(priced[i].foreign)
                                            : formatInr(
                                                  priced[i].taxable +
                                                      priced[i].cgst +
                                                      priced[i].sgst +
                                                      priced[i].igst,
                                              )}
                                    </td>
                                    <td>
                                        <IconButton
                                            icon={Trash2}
                                            size="sm"
                                            aria-label={`Remove line ${i + 1}`}
                                            disabled={lines.length === 1}
                                            onClick={() =>
                                                setLines((all) =>
                                                    all.filter(
                                                        (x) => x.key !== l.key,
                                                    ),
                                                )
                                            }
                                        />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </TableWrap>
                <div className="iv-under">
                    <Button
                        variant="secondary"
                        size="sm"
                        icon={Plus}
                        onClick={() =>
                            setLines((all) => [
                                ...all,
                                blankLine(all.at(-1)?.rateBps ?? defaultRate),
                            ])
                        }
                    >
                        Add line
                    </Button>
                    <dl className="iv-totals">
                        {foreign && (
                            <>
                                <div className="iv-total">
                                    <dt>Total ({currency})</dt>
                                    <dd className="t-money">
                                        {money(sum.foreign)}
                                    </dd>
                                </div>
                                <div>
                                    <dt>
                                        At ₹
                                        {rateMicro
                                            ? formatRate(rateMicro)
                                            : '—'}{' '}
                                        per {currency}
                                    </dt>
                                    <dd className="t-money-sm">
                                        {formatInr(sum.taxable)}
                                    </dd>
                                </div>
                            </>
                        )}
                        <div>
                            <dt>Taxable value</dt>
                            <dd className="t-money-sm">
                                {formatInr(sum.taxable)}
                            </dd>
                        </div>
                        {tax.registered && supply !== 'export' && (
                            <>
                                {interState ? (
                                    <div>
                                        <dt>IGST</dt>
                                        <dd className="t-money-sm">
                                            {formatInr(sum.igst)}
                                        </dd>
                                    </div>
                                ) : (
                                    <>
                                        <div>
                                            <dt>CGST</dt>
                                            <dd className="t-money-sm">
                                                {formatInr(sum.cgst)}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt>SGST</dt>
                                            <dd className="t-money-sm">
                                                {formatInr(sum.sgst)}
                                            </dd>
                                        </div>
                                    </>
                                )}
                            </>
                        )}
                        {exportIgst && (
                            <div>
                                <dt>IGST (claimed back, not billed)</dt>
                                <dd className="t-money-sm">
                                    {formatInr(sum.igst)}
                                </dd>
                            </div>
                        )}
                        {!foreign && (
                            <div className="iv-total">
                                <dt>{exportIgst ? 'Client pays' : 'Total'}</dt>
                                <dd className="t-money">
                                    {formatInr(
                                        exportIgst
                                            ? sum.total - sum.igst
                                            : sum.total,
                                    )}
                                </dd>
                            </div>
                        )}
                    </dl>
                </div>
            </section>

            <section className="cf-card iv-card" aria-labelledby="iv-notes">
                <h2 id="iv-notes" className="cf-dot-title t-title">
                    Printed on the {kind === 'quote' ? 'quote' : 'invoice'}
                </h2>
                <div className="iv-grid iv-grid--2">
                    <Textarea
                        label="Notes"
                        value={notes}
                        limit={2000}
                        rows={3}
                        placeholder="Thanks for your business."
                        onChange={(e) => setNotes(e.target.value)}
                        error={errors.notes}
                    />
                    <Textarea
                        label="Terms"
                        value={termsText}
                        limit={2000}
                        rows={3}
                        placeholder="Payment within the due date. Interest at 18% a year after."
                        onChange={(e) => setTermsText(e.target.value)}
                        error={errors.terms}
                    />
                </div>
            </section>

            <div className="iv-actions">
                <Link className="cf-btn cf-btn--ghost cf-btn--lg" href={back}>
                    Cancel
                </Link>
                {kind === 'invoice' ? (
                    <>
                        <Button
                            variant="secondary"
                            size="lg"
                            icon={FileText}
                            loading={saving === 'save'}
                            disabled={saving !== null}
                            onClick={() => submit(false)}
                        >
                            Save draft
                        </Button>
                        <Button
                            variant="primary"
                            size="lg"
                            disc={Check}
                            loading={saving === 'issue'}
                            disabled={saving !== null}
                            onClick={() => submit(true)}
                        >
                            Save and issue
                        </Button>
                    </>
                ) : (
                    <Button
                        variant="primary"
                        size="lg"
                        disc={Check}
                        loading={saving !== null}
                        onClick={() => submit(false)}
                    >
                        {kind === 'quote' ? 'Save quote' : 'Save retainer'}
                    </Button>
                )}
            </div>
            {kind === 'invoice' && (
                <p className="t-caption t-muted iv-foot m-0">
                    Issuing takes the next number in the INV series and posts it
                    to the books. An issued invoice can’t be edited; a credit
                    note corrects it.
                </p>
            )}
        </>
    );
}
