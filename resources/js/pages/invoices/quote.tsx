import { Head, Link, router } from '@inertiajs/react';
import {
    Download,
    FileText,
    Pencil,
    Send,
    ThumbsDown,
    ThumbsUp,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/shell/page-header';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { StatusPill } from '@/components/ui/status-pill';
import { TableWrap } from '@/components/ui/table-wrap';
import { formatCurrency, formatDate, formatInr } from '@/lib/format';
import { index as invoicesIndex, show as showInvoice } from '@/routes/invoices';
import {
    convert as convertQuote,
    destroy as destroyQuote,
    edit as editQuote,
    pdf as quotePdf,
    send as sendQuote,
    status as quoteStatus,
} from '@/routes/quotes';
import type { BillingLine, ClientRow, QuoteRow } from '@/types/invoicing';

type Props = {
    quote: QuoteRow & {
        placeOfSupply: string;
        subtotalPaise: number;
        cgstPaise: number;
        sgstPaise: number;
        igstPaise: number;
        notes: string | null;
        terms: string | null;
        lines: BillingLine[];
        exchangeRate: string | null;
        clientDetail: ClientRow;
        invoiceNumber: string | null;
        editable: boolean;
    };
    abilities: { manage: boolean };
};

/** A quote (D167): send it, mark it accepted or declined, and turn it into an invoice. */
export default function QuoteShow({ quote, abilities: can }: Props) {
    const [busy, setBusy] = useState<string | null>(null);
    const [removing, setRemoving] = useState(false);
    const post = (
        key: string,
        url: string,
        data: Record<string, string> = {},
    ) =>
        router.post(url, data, {
            preserveScroll: true,
            onStart: () => setBusy(key),
            onFinish: () => setBusy(null),
        });
    const gst = quote.cgstPaise + quote.sgstPaise + quote.igstPaise;
    const foreign = quote.currency !== 'INR';
    const money = (minor: number) => formatCurrency(minor, quote.currency);

    return (
        <>
            <Head title={`Quote ${quote.number}`} />
            <PageHeader
                kicker="Quote"
                title={quote.number}
                crumbs={[
                    { title: 'Invoices', href: invoicesIndex().url },
                    {
                        title: 'Quotes',
                        href: invoicesIndex({ query: { tab: 'quotes' } }).url,
                    },
                    { title: quote.number },
                ]}
                actions={
                    <>
                        <a
                            className="cf-btn cf-btn--secondary cf-btn--lg"
                            href={quotePdf(quote.id).url}
                            target="_blank"
                            rel="noopener"
                        >
                            <Download
                                size={18}
                                strokeWidth={1.5}
                                aria-hidden="true"
                            />
                            PDF
                        </a>
                        {can.manage && quote.editable && (
                            <Link
                                className="cf-btn cf-btn--secondary cf-btn--lg"
                                href={editQuote(quote.id).url}
                            >
                                <Pencil
                                    size={18}
                                    strokeWidth={1.5}
                                    aria-hidden="true"
                                />
                                Edit
                            </Link>
                        )}
                        {can.manage &&
                            quote.status !== 'converted' &&
                            quote.status !== 'declined' && (
                                <Button
                                    variant="primary"
                                    size="lg"
                                    disc={FileText}
                                    loading={busy === 'convert'}
                                    onClick={() =>
                                        post(
                                            'convert',
                                            convertQuote(quote.id).url,
                                        )
                                    }
                                >
                                    Turn into invoice
                                </Button>
                            )}
                    </>
                }
            />

            <div className="iv-doc">
                <div className="iv-main">
                    <section className="cf-card iv-card" aria-labelledby="q-h">
                        <div className="cf-kv flex-wrap gap-2">
                            <h2 id="q-h" className="cf-dot-title t-title">
                                {quote.client}
                            </h2>
                            <StatusPill tone={quote.tone}>
                                {quote.statusLabel}
                            </StatusPill>
                        </div>
                        <dl className="iv-facts">
                            <div>
                                <dt>Date</dt>
                                <dd>{formatDate(quote.issueDate)}</dd>
                            </div>
                            <div>
                                <dt>Valid until</dt>
                                <dd>
                                    {quote.validUntil
                                        ? formatDate(quote.validUntil)
                                        : '—'}
                                </dd>
                            </div>
                            <div>
                                <dt>Place of supply</dt>
                                <dd>{quote.placeOfSupply}</dd>
                            </div>
                            <div>
                                <dt>GSTIN</dt>
                                <dd className="sm-code">
                                    {quote.clientDetail.gstin ?? '—'}
                                </dd>
                            </div>
                        </dl>
                        {quote.invoiceId && (
                            <p className="t-body m-0">
                                Invoiced as{' '}
                                <Link
                                    className="cf-link"
                                    href={showInvoice(quote.invoiceId).url}
                                >
                                    {quote.invoiceNumber ?? 'a draft invoice'}
                                </Link>
                                .
                            </p>
                        )}
                    </section>
                    <section className="cf-card iv-card" aria-labelledby="q-l">
                        <h2 id="q-l" className="cf-dot-title t-title">
                            Lines
                        </h2>
                        <TableWrap label="Lines">
                            <table className="s3-table iv-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Description</th>
                                        <th scope="col">HSN/SAC</th>
                                        <th scope="col" className="s3-num">
                                            Qty
                                        </th>
                                        <th scope="col" className="s3-num">
                                            Price
                                        </th>
                                        <th scope="col" className="s3-num">
                                            GST
                                        </th>
                                        <th scope="col" className="s3-num">
                                            Amount
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {quote.lines.map((l) => (
                                        <tr key={l.id}>
                                            <td>{l.description}</td>
                                            <td className="sm-code">
                                                {l.hsnSac ?? '—'}
                                            </td>
                                            <td className="s3-num t-money-sm">
                                                {l.quantity}
                                                {l.unit ? ` ${l.unit}` : ''}
                                            </td>
                                            <td className="s3-num t-money-sm">
                                                {foreign
                                                    ? money(
                                                          l.foreignUnitMinor ??
                                                              0,
                                                      )
                                                    : formatInr(l.unitPaise)}
                                            </td>
                                            <td className="s3-num t-money-sm">
                                                {l.rateBps / 100}%
                                            </td>
                                            <td className="s3-num t-money-sm">
                                                {foreign
                                                    ? money(
                                                          l.foreignTaxableMinor ??
                                                              0,
                                                      )
                                                    : formatInr(
                                                          l.taxablePaise +
                                                              l.cgstPaise +
                                                              l.sgstPaise +
                                                              l.igstPaise,
                                                      )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </TableWrap>
                        <dl className="iv-totals">
                            {foreign && (
                                <>
                                    <div className="iv-total">
                                        <dt>Total ({quote.currency})</dt>
                                        <dd className="t-money">
                                            {money(
                                                quote.foreignTotalMinor ?? 0,
                                            )}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt>
                                            At ₹{quote.exchangeRate ?? '—'} per{' '}
                                            {quote.currency}
                                        </dt>
                                        <dd className="t-money-sm">
                                            {formatInr(quote.subtotalPaise)}
                                        </dd>
                                    </div>
                                </>
                            )}
                            <div>
                                <dt>Taxable value</dt>
                                <dd className="t-money-sm">
                                    {formatInr(quote.subtotalPaise)}
                                </dd>
                            </div>
                            {gst > 0 && (
                                <div>
                                    <dt>GST</dt>
                                    <dd className="t-money-sm">
                                        {formatInr(gst)}
                                    </dd>
                                </div>
                            )}
                            {!foreign && (
                                <div className="iv-total">
                                    <dt>Total</dt>
                                    <dd className="t-money">
                                        {formatInr(quote.totalPaise)}
                                    </dd>
                                </div>
                            )}
                        </dl>
                    </section>
                </div>
                {can.manage && quote.editable && (
                    <aside className="iv-aside" aria-label="Quote actions">
                        <section className="cf-card iv-card iv-acts">
                            <Button
                                variant="secondary"
                                icon={Send}
                                loading={busy === 'send'}
                                disabled={!quote.clientDetail.email}
                                onClick={() =>
                                    post('send', sendQuote(quote.id).url)
                                }
                            >
                                Email to client
                            </Button>
                            <Button
                                variant="secondary"
                                icon={ThumbsUp}
                                loading={busy === 'accepted'}
                                onClick={() =>
                                    post(
                                        'accepted',
                                        quoteStatus(quote.id).url,
                                        { status: 'accepted' },
                                    )
                                }
                            >
                                Mark accepted
                            </Button>
                            <Button
                                variant="secondary"
                                icon={ThumbsDown}
                                loading={busy === 'declined'}
                                onClick={() =>
                                    post(
                                        'declined',
                                        quoteStatus(quote.id).url,
                                        { status: 'declined' },
                                    )
                                }
                            >
                                Mark declined
                            </Button>
                            <Button
                                variant="ghost"
                                icon={Trash2}
                                onClick={() => setRemoving(true)}
                            >
                                Delete quote
                            </Button>
                        </section>
                    </aside>
                )}
            </div>

            <ConfirmDialog
                open={removing}
                onOpenChange={setRemoving}
                title="Delete this quote?"
                description={`${quote.number} to ${quote.client}. Nothing was posted.`}
                icon={Trash2}
                confirmLabel="Delete quote"
                onConfirm={() => router.delete(destroyQuote(quote.id).url)}
            />
        </>
    );
}
