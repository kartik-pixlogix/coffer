import { Head, Link, router } from '@inertiajs/react';
import {
    Ban,
    Check,
    Copy,
    Download,
    Link2,
    Mail,
    Pencil,
    ReceiptIndianRupee,
    Send,
    Trash2,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import { VoucherNo } from '@/components/finance/voucher-no';
import { PageHeader } from '@/components/shell/page-header';
import { AlertBanner } from '@/components/ui/alert-banner';
import { AmountInput } from '@/components/ui/amount-input';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DatePicker } from '@/components/ui/date-picker';
import { IconButton } from '@/components/ui/icon-button';
import { Modal } from '@/components/ui/modal';
import { Select } from '@/components/ui/select';
import { StatusPill } from '@/components/ui/status-pill';
import { TableWrap } from '@/components/ui/table-wrap';
import { TextInput } from '@/components/ui/text-input';
import {
    CURRENCY_SYMBOLS,
    foreignToPaise,
    formatCurrency,
    formatDate,
    formatInr,
    formatRate,
    parseRate,
} from '@/lib/format';
import {
    destroy as destroyInvoice,
    duplicate as duplicateInvoice,
    edit as editInvoice,
    index as invoicesIndex,
    issue as issueInvoice,
    paymentLink,
    pdf as invoicePdf,
    send as sendInvoice,
} from '@/routes/invoices';
import {
    pdf as creditNotePdf,
    store as storeCreditNote,
} from '@/routes/invoices/credit-notes';
import {
    destroy as destroyPayment,
    store as storePayment,
} from '@/routes/invoices/payments';
import {
    destroy as destroyWriteOff,
    store as storeWriteOff,
} from '@/routes/invoices/write-offs';
import { invoicing as invoicingSettings } from '@/routes/settings';
import type { InvoiceDetail } from '@/types/invoicing';
import type { TaxOptions } from '@/types/tax';

type Props = {
    invoice: InvoiceDetail;
    tax: TaxOptions;
    today: string;
    abilities: { manage: boolean; adjust: boolean };
};

type Modal = 'payment' | 'credit' | 'writeoff' | null;

/**
 * One invoice (D166, D169): its lines and totals, what has been received, credited and written
 * off, and the actions: issue, send, PDF, payment link, record a payment, credit note, write-off.
 */
export default function InvoiceShow({
    invoice,
    tax,
    today,
    abilities: can,
}: Props) {
    const [modal, setModal] = useState<Modal>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [removing, setRemoving] = useState<
        | { kind: 'payment' | 'writeoff'; id: number; label: string }
        | 'draft'
        | null
    >(null);
    const draft = invoice.status === 'draft';
    const foreign = invoice.currency !== 'INR';
    const money = (minor: number) => formatCurrency(minor, invoice.currency);
    // What is still owed, in the invoice's own currency (D173).
    const owed = foreign
        ? (invoice.foreignBalanceMinor ?? 0)
        : invoice.balancePaise;
    const documentTotal = foreign
        ? (invoice.foreignTotalMinor ?? 0)
        : invoice.totalPaise;
    const fx = invoice.payments.reduce((sum, p) => sum + p.fxPaise, 0);
    const interState =
        invoice.supply === 'inter' ||
        invoice.supply === 'import' ||
        invoice.igstPaise > 0;

    const post = (key: string, url: string) =>
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(key),
                onFinish: () => setBusy(null),
            },
        );

    return (
        <>
            <Head title={invoice.number ?? 'Draft invoice'} />
            <PageHeader
                kicker="Invoice"
                title={invoice.number ?? 'Draft invoice'}
                crumbs={[
                    { title: 'Invoices', href: invoicesIndex().url },
                    { title: invoice.number ?? 'Draft' },
                ]}
                actions={
                    <>
                        <a
                            className="cf-btn cf-btn--secondary cf-btn--lg"
                            href={invoicePdf(invoice.id).url}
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
                        {can.manage && draft && (
                            <>
                                <Link
                                    className="cf-btn cf-btn--secondary cf-btn--lg"
                                    href={editInvoice(invoice.id).url}
                                >
                                    <Pencil
                                        size={18}
                                        strokeWidth={1.5}
                                        aria-hidden="true"
                                    />
                                    Edit
                                </Link>
                                <Button
                                    variant="primary"
                                    size="lg"
                                    disc={Check}
                                    loading={busy === 'issue'}
                                    onClick={() =>
                                        post(
                                            'issue',
                                            issueInvoice(invoice.id).url,
                                        )
                                    }
                                >
                                    Issue invoice
                                </Button>
                            </>
                        )}
                        {can.manage && !draft && owed > 0 && (
                            <Button
                                variant="primary"
                                size="lg"
                                disc={Wallet}
                                onClick={() => setModal('payment')}
                            >
                                Record payment
                            </Button>
                        )}
                    </>
                }
            />

            <div className="iv-doc">
                <div className="iv-main">
                    <section
                        className="cf-card iv-card"
                        aria-labelledby="iv-sum"
                    >
                        <div className="cf-kv flex-wrap gap-2">
                            <h2 id="iv-sum" className="cf-dot-title t-title">
                                {invoice.client}
                            </h2>
                            <StatusPill tone={invoice.tone}>
                                {invoice.statusLabel}
                            </StatusPill>
                        </div>
                        <dl className="iv-facts">
                            <div>
                                <dt>Date</dt>
                                <dd>{formatDate(invoice.issueDate)}</dd>
                            </div>
                            <div>
                                <dt>Due</dt>
                                <dd>
                                    {formatDate(invoice.dueDate)}
                                    {invoice.daysOverdue > 0 && owed > 0 && (
                                        <span className="t-neg">
                                            {' '}
                                            · {invoice.daysOverdue} days overdue
                                        </span>
                                    )}
                                </dd>
                            </div>
                            <div>
                                <dt>Place of supply</dt>
                                <dd>{invoice.placeOfSupply}</dd>
                            </div>
                            {foreign && (
                                <div>
                                    <dt>Exchange rate</dt>
                                    <dd className="t-money-sm">
                                        ₹{invoice.exchangeRate ?? '—'} per{' '}
                                        {invoice.currency}
                                    </dd>
                                </div>
                            )}
                            {invoice.exportOption && (
                                <div>
                                    <dt>Export</dt>
                                    <dd>
                                        {invoice.exportOption === 'lut'
                                            ? `Under LUT${invoice.lutArn ? ` ${invoice.lutArn}` : ''}, without IGST`
                                            : 'With IGST, claimed back as a refund'}
                                    </dd>
                                </div>
                            )}
                            <div>
                                <dt>GSTIN</dt>
                                <dd className="sm-code">
                                    {invoice.clientDetail.gstin ?? '—'}
                                </dd>
                            </div>
                            <div>
                                <dt>Category</dt>
                                <dd>
                                    {invoice.category}
                                    {invoice.project
                                        ? ` · ${invoice.project}`
                                        : ''}
                                </dd>
                            </div>
                            <div>
                                <dt>Brought in by</dt>
                                <dd>{invoice.broughtInBy ?? 'Pooled'}</dd>
                            </div>
                        </dl>
                    </section>

                    <section className="cf-card iv-card" aria-labelledby="iv-l">
                        <h2 id="iv-l" className="cf-dot-title t-title">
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
                                            Taxable
                                        </th>
                                        {tax.registered && (
                                            <th scope="col" className="s3-num">
                                                GST
                                            </th>
                                        )}
                                        <th scope="col" className="s3-num">
                                            Amount
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {invoice.lines.map((l) => (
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
                                                {formatInr(l.taxablePaise)}
                                            </td>
                                            {tax.registered && (
                                                <td className="s3-num t-money-sm">
                                                    {l.rateBps / 100}%
                                                </td>
                                            )}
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
                                <div className="iv-total">
                                    <dt>Total ({invoice.currency})</dt>
                                    <dd className="t-money">
                                        {money(documentTotal)}
                                    </dd>
                                </div>
                            )}
                            <div>
                                <dt>
                                    Taxable value
                                    {foreign ? ' in rupees' : ''}
                                </dt>
                                <dd className="t-money-sm">
                                    {formatInr(invoice.subtotalPaise)}
                                </dd>
                            </div>
                            {interState
                                ? invoice.igstPaise > 0 && (
                                      <div>
                                          <dt>
                                              IGST
                                              {invoice.exportOption === 'igst'
                                                  ? ' (claimed back, not billed)'
                                                  : ''}
                                          </dt>
                                          <dd className="t-money-sm">
                                              {formatInr(invoice.igstPaise)}
                                          </dd>
                                      </div>
                                  )
                                : invoice.cgstPaise + invoice.sgstPaise > 0 && (
                                      <>
                                          <div>
                                              <dt>CGST</dt>
                                              <dd className="t-money-sm">
                                                  {formatInr(invoice.cgstPaise)}
                                              </dd>
                                          </div>
                                          <div>
                                              <dt>SGST</dt>
                                              <dd className="t-money-sm">
                                                  {formatInr(invoice.sgstPaise)}
                                              </dd>
                                          </div>
                                      </>
                                  )}
                            {!foreign && (
                                <div className="iv-total">
                                    <dt>
                                        {invoice.exportOption === 'igst'
                                            ? 'Client pays'
                                            : 'Total'}
                                    </dt>
                                    <dd className="t-money">
                                        {formatInr(
                                            invoice.exportOption === 'igst'
                                                ? invoice.payablePaise
                                                : invoice.totalPaise,
                                        )}
                                    </dd>
                                </div>
                            )}
                        </dl>
                        {(invoice.notes || invoice.terms) && (
                            <div className="iv-grid iv-grid--2">
                                {invoice.notes && (
                                    <div className="cf-inset">
                                        <p className="t-caption t-muted m-0">
                                            Notes
                                        </p>
                                        <p className="t-body iv-pre m-0">
                                            {invoice.notes}
                                        </p>
                                    </div>
                                )}
                                {invoice.terms && (
                                    <div className="cf-inset">
                                        <p className="t-caption t-muted m-0">
                                            Terms
                                        </p>
                                        <p className="t-body iv-pre m-0">
                                            {invoice.terms}
                                        </p>
                                    </div>
                                )}
                            </div>
                        )}
                    </section>

                    {!draft && (
                        <section
                            className="cf-card iv-card"
                            aria-labelledby="iv-h"
                        >
                            <h2 id="iv-h" className="cf-dot-title t-title">
                                Payments and adjustments
                            </h2>
                            {invoice.payments.length +
                                invoice.creditNotes.length +
                                invoice.writeOffs.length ===
                            0 ? (
                                <p className="t-body t-muted m-0">
                                    Nothing received yet.
                                </p>
                            ) : (
                                <TableWrap label="Payments and adjustments">
                                    <table className="s3-table iv-table">
                                        <thead>
                                            <tr>
                                                <th scope="col">Date</th>
                                                <th scope="col">What</th>
                                                <th
                                                    scope="col"
                                                    className="s3-num"
                                                >
                                                    Amount
                                                </th>
                                                <th scope="col">
                                                    <span className="cf-sr">
                                                        Actions
                                                    </span>
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {invoice.payments.map((p) => (
                                                <tr key={`p${p.id}`}>
                                                    <td>
                                                        {formatDate(
                                                            p.receivedOn,
                                                        )}
                                                        <VoucherNo
                                                            value={p.voucher}
                                                        />
                                                    </td>
                                                    <td>
                                                        {p.method} into{' '}
                                                        {p.account}
                                                        {p.reference
                                                            ? ` · ${p.reference}`
                                                            : ''}
                                                        {p.tdsPaise > 0 && (
                                                            <span className="t-caption t-muted">
                                                                {' '}
                                                                · plus{' '}
                                                                {formatInr(
                                                                    p.tdsPaise,
                                                                )}{' '}
                                                                TDS (
                                                                {p.tdsSection})
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="s3-num t-money-sm t-pos">
                                                        {foreign &&
                                                        p.foreignMinor !==
                                                            null ? (
                                                            <>
                                                                {money(
                                                                    p.foreignMinor,
                                                                )}
                                                                <span className="t-caption t-muted iv-block">
                                                                    {formatInr(
                                                                        p.amountPaise,
                                                                    )}{' '}
                                                                    at ₹{p.rate}
                                                                    {p.fxPaise !==
                                                                    0
                                                                        ? ` · ${p.fxPaise > 0 ? 'gain' : 'loss'} ${formatInr(Math.abs(p.fxPaise))}`
                                                                        : ''}
                                                                </span>
                                                            </>
                                                        ) : (
                                                            formatInr(
                                                                p.amountPaise +
                                                                    p.tdsPaise,
                                                            )
                                                        )}
                                                    </td>
                                                    <td>
                                                        {can.manage && (
                                                            <IconButton
                                                                icon={Trash2}
                                                                size="sm"
                                                                aria-label={`Delete the payment of ${formatInr(p.amountPaise)}`}
                                                                onClick={() =>
                                                                    setRemoving(
                                                                        {
                                                                            kind: 'payment',
                                                                            id: p.id,
                                                                            label: `${formatInr(p.amountPaise)} received on ${formatDate(p.receivedOn)}`,
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                            {invoice.creditNotes.map((n) => (
                                                <tr key={`c${n.id}`}>
                                                    <td>
                                                        {formatDate(n.issuedOn)}
                                                    </td>
                                                    <td>
                                                        Credit note{' '}
                                                        <a
                                                            className="cf-link t-money-sm"
                                                            href={
                                                                creditNotePdf({
                                                                    invoice:
                                                                        invoice.id,
                                                                    creditNote:
                                                                        n.id,
                                                                }).url
                                                            }
                                                            target="_blank"
                                                            rel="noopener"
                                                        >
                                                            {n.number}
                                                        </a>{' '}
                                                        · {n.reason}
                                                    </td>
                                                    <td className="s3-num t-money-sm">
                                                        {foreign &&
                                                        n.foreignTotalMinor !==
                                                            null
                                                            ? money(
                                                                  n.foreignTotalMinor,
                                                              )
                                                            : formatInr(
                                                                  n.totalPaise,
                                                              )}
                                                    </td>
                                                    <td />
                                                </tr>
                                            ))}
                                            {invoice.writeOffs.map((w) => (
                                                <tr key={`w${w.id}`}>
                                                    <td>
                                                        {formatDate(
                                                            w.writtenOffOn,
                                                        )}
                                                        <VoucherNo
                                                            value={w.voucher}
                                                        />
                                                    </td>
                                                    <td>
                                                        Written off · {w.reason}
                                                    </td>
                                                    <td className="s3-num t-money-sm t-neg">
                                                        {foreign &&
                                                        w.foreignMinor !== null
                                                            ? money(
                                                                  w.foreignMinor,
                                                              )
                                                            : formatInr(
                                                                  w.amountPaise,
                                                              )}
                                                    </td>
                                                    <td>
                                                        {can.adjust && (
                                                            <IconButton
                                                                icon={Trash2}
                                                                size="sm"
                                                                aria-label="Delete the write-off"
                                                                onClick={() =>
                                                                    setRemoving(
                                                                        {
                                                                            kind: 'writeoff',
                                                                            id: w.id,
                                                                            label: `${formatInr(w.amountPaise)} written off`,
                                                                        },
                                                                    )
                                                                }
                                                            />
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </TableWrap>
                            )}
                        </section>
                    )}
                </div>

                <aside className="iv-aside" aria-label="Invoice actions">
                    <section className="cf-card iv-card">
                        <p className="t-caption t-muted m-0">
                            {draft
                                ? 'Total'
                                : owed > 0
                                  ? 'Still owed'
                                  : owed < 0
                                    ? 'Client in credit'
                                    : 'Settled'}
                        </p>
                        <p className="t-heading t-money m-0">
                            {money(draft ? documentTotal : Math.abs(owed))}
                        </p>
                        {!draft && foreign && (
                            <dl className="iv-mini">
                                <div>
                                    <dt>Booked in rupees</dt>
                                    <dd className="t-money-sm">
                                        {formatInr(invoice.payablePaise)}
                                    </dd>
                                </div>
                                <div>
                                    <dt>Still on the books</dt>
                                    <dd className="t-money-sm">
                                        {formatInr(invoice.balancePaise)}
                                    </dd>
                                </div>
                                {fx !== 0 && (
                                    <div>
                                        <dt>
                                            Exchange {fx > 0 ? 'gain' : 'loss'}
                                        </dt>
                                        <dd
                                            className={`t-money-sm ${fx > 0 ? 't-pos' : 't-neg'}`}
                                        >
                                            {formatInr(Math.abs(fx))}
                                        </dd>
                                    </div>
                                )}
                            </dl>
                        )}
                        {!draft && !foreign && (
                            <dl className="iv-mini">
                                <div>
                                    <dt>Received</dt>
                                    <dd className="t-money-sm">
                                        {formatInr(invoice.receivedPaise)}
                                    </dd>
                                </div>
                                {invoice.tdsPaise > 0 && (
                                    <div>
                                        <dt>TDS held back</dt>
                                        <dd className="t-money-sm">
                                            {formatInr(invoice.tdsPaise)}
                                        </dd>
                                    </div>
                                )}
                                {invoice.creditedPaise > 0 && (
                                    <div>
                                        <dt>Credited</dt>
                                        <dd className="t-money-sm">
                                            {formatInr(invoice.creditedPaise)}
                                        </dd>
                                    </div>
                                )}
                                {invoice.writtenOffPaise > 0 && (
                                    <div>
                                        <dt>Written off</dt>
                                        <dd className="t-money-sm">
                                            {formatInr(invoice.writtenOffPaise)}
                                        </dd>
                                    </div>
                                )}
                            </dl>
                        )}
                    </section>

                    {can.manage && (
                        <section
                            className="cf-card iv-card iv-acts"
                            aria-label="Actions"
                        >
                            {!draft && (
                                <Button
                                    variant="secondary"
                                    icon={invoice.sent ? Mail : Send}
                                    loading={busy === 'send'}
                                    disabled={!invoice.clientDetail.email}
                                    onClick={() =>
                                        post(
                                            'send',
                                            sendInvoice(invoice.id).url,
                                        )
                                    }
                                >
                                    {invoice.sent
                                        ? 'Email again'
                                        : 'Email to client'}
                                </Button>
                            )}
                            {!draft && !invoice.clientDetail.email && (
                                <p className="t-caption t-muted m-0">
                                    Add the client’s billing email to send it.
                                </p>
                            )}
                            {!draft &&
                                !foreign &&
                                owed > 0 &&
                                (invoice.paymentLinkUrl ? (
                                    <div className="cf-inset">
                                        <p className="t-caption t-muted m-0">
                                            Payment link
                                        </p>
                                        <a
                                            className="cf-link t-body"
                                            href={invoice.paymentLinkUrl}
                                            target="_blank"
                                            rel="noopener"
                                        >
                                            {invoice.paymentLinkUrl}
                                        </a>
                                    </div>
                                ) : invoice.razorpayReady ? (
                                    <Button
                                        variant="secondary"
                                        icon={Link2}
                                        loading={busy === 'link'}
                                        onClick={() =>
                                            post(
                                                'link',
                                                paymentLink(invoice.id).url,
                                            )
                                        }
                                    >
                                        Create payment link
                                    </Button>
                                ) : (
                                    <p className="t-caption t-muted m-0">
                                        <Link
                                            className="cf-link"
                                            href={invoicingSettings().url}
                                        >
                                            Add Razorpay keys
                                        </Link>{' '}
                                        to send a payment link.
                                    </p>
                                ))}
                            <Button
                                variant="secondary"
                                icon={Copy}
                                loading={busy === 'dup'}
                                onClick={() =>
                                    post(
                                        'dup',
                                        duplicateInvoice(invoice.id).url,
                                    )
                                }
                            >
                                Duplicate
                            </Button>
                            {can.adjust && !draft && owed > 0 && (
                                <>
                                    <Button
                                        variant="secondary"
                                        icon={ReceiptIndianRupee}
                                        onClick={() => setModal('credit')}
                                    >
                                        Credit note
                                    </Button>
                                    <Button
                                        variant="ghost"
                                        icon={Ban}
                                        onClick={() => setModal('writeoff')}
                                    >
                                        Write off
                                    </Button>
                                </>
                            )}
                            {draft && (
                                <Button
                                    variant="ghost"
                                    icon={Trash2}
                                    onClick={() => setRemoving('draft')}
                                >
                                    Delete draft
                                </Button>
                            )}
                        </section>
                    )}

                    {owed < 0 && (
                        <AlertBanner variant="info" title="Paid more than owed">
                            The client paid {formatInr(-owed)} more than this
                            invoice. It stays as a credit on their account.
                        </AlertBanner>
                    )}
                </aside>
            </div>

            {modal === 'payment' && (
                <PaymentModal
                    invoice={invoice}
                    tax={tax}
                    today={today}
                    onClose={() => setModal(null)}
                />
            )}
            {modal === 'credit' && (
                <CreditModal
                    invoice={invoice}
                    today={today}
                    onClose={() => setModal(null)}
                />
            )}
            {modal === 'writeoff' && (
                <WriteOffModal
                    invoice={invoice}
                    today={today}
                    onClose={() => setModal(null)}
                />
            )}

            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(o) => !o && setRemoving(null)}
                title={
                    removing === 'draft'
                        ? 'Delete this draft?'
                        : removing?.kind === 'payment'
                          ? 'Delete this payment?'
                          : 'Delete this write-off?'
                }
                description={
                    removing === 'draft'
                        ? 'It hasn’t been issued, so nothing was posted.'
                        : removing
                          ? `${removing.label}. Its entry is reversed in the books and the amount is owed again.`
                          : undefined
                }
                icon={Trash2}
                confirmLabel="Delete"
                onConfirm={() => {
                    if (removing === 'draft') {
                        router.delete(destroyInvoice(invoice.id).url);
                    } else if (removing) {
                        router.delete(
                            removing.kind === 'payment'
                                ? destroyPayment({
                                      invoice: invoice.id,
                                      payment: removing.id,
                                  }).url
                                : destroyWriteOff({
                                      invoice: invoice.id,
                                      writeOff: removing.id,
                                  }).url,
                            {
                                preserveScroll: true,
                                onFinish: () => setRemoving(null),
                            },
                        );
                    }
                }}
            />
        </>
    );
}

function useSubmit(onClose: () => void) {
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const submit = (url: string, data: Record<string, unknown>) =>
        router.post(url, data as never, {
            preserveScroll: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: onClose,
            onError: setErrors,
        });

    return { errors, saving, submit };
}

function PaymentModal({
    invoice,
    tax,
    today,
    onClose,
}: {
    invoice: InvoiceDetail;
    tax: TaxOptions;
    today: string;
    onClose: () => void;
}) {
    const foreign = invoice.currency !== 'INR';
    const accounts = invoice.accounts.filter(
        (a) => a.currency === 'INR' || a.currency === invoice.currency,
    );
    const [amount, setAmount] = useState<number | null>(
        foreign ? null : invoice.balancePaise,
    );
    const [foreignAmount, setForeignAmount] = useState<number | null>(
        invoice.foreignBalanceMinor,
    );
    const [rateText, setRateText] = useState(invoice.exchangeRate ?? '');
    const [tds, setTds] = useState<number | null>(null);
    const [section, setSection] = useState('');
    const [on, setOn] = useState(today);
    const [account, setAccount] = useState(accounts[0]?.value ?? '');
    const [method, setMethod] = useState('bank');
    const [reference, setReference] = useState('');
    const { errors, saving, submit } = useSubmit(onClose);
    const into = accounts.find((a) => a.value === account);
    // Into an account in the invoice's currency the rupees follow from the day's rate.
    const atRate = foreign && into?.currency === invoice.currency;
    const rate = parseRate(rateText);
    const rupees =
        atRate && rate !== null && foreignAmount !== null
            ? foreignToPaise(foreignAmount, rate)
            : amount;
    const symbol = CURRENCY_SYMBOLS[invoice.currency] ?? invoice.currency;

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title="Record payment"
            subtitle={`${foreign ? formatCurrency(invoice.foreignBalanceMinor ?? 0, invoice.currency) : formatInr(invoice.balancePaise)} owed on ${invoice.number}`}
            icon={Wallet}
            size="sm"
            footer={
                <>
                    <Button variant="secondary" size="lg" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        variant="primary"
                        size="lg"
                        disc={Check}
                        loading={saving}
                        onClick={() =>
                            submit(storePayment(invoice.id).url, {
                                received_on: on,
                                amount_paise: rupees ?? 0,
                                foreign_minor: foreign
                                    ? (foreignAmount ?? 0)
                                    : null,
                                tds_paise: tds ?? 0,
                                tds_section: (tds ?? 0) > 0 ? section : null,
                                money_account_id: account,
                                method,
                                reference: reference.trim() || null,
                            })
                        }
                    >
                        Record
                    </Button>
                </>
            }
        >
            {foreign && (
                <AmountInput
                    label={`Amount received (${invoice.currency})`}
                    prefix={symbol}
                    value={foreignAmount}
                    onValueChange={setForeignAmount}
                    error={errors.foreign_minor ?? errors.invoice}
                />
            )}
            {atRate ? (
                <TextInput
                    label={`Rate on the day, ₹ per ${invoice.currency}`}
                    value={rateText}
                    inputMode="decimal"
                    className="t-mono"
                    onChange={(e) => setRateText(e.target.value)}
                    error={errors.amount_paise}
                    help={
                        rupees !== null
                            ? `Books it at ${formatInr(rupees)}`
                            : undefined
                    }
                />
            ) : (
                <AmountInput
                    label={foreign ? 'Rupees credited' : 'Amount received'}
                    value={amount}
                    onValueChange={setAmount}
                    error={
                        errors.amount_paise ??
                        (foreign ? undefined : errors.invoice)
                    }
                    help={
                        foreign && amount && foreignAmount
                            ? `₹${formatRate(Math.round((amount * 1e6) / foreignAmount))} per ${invoice.currency}`
                            : undefined
                    }
                />
            )}
            {!foreign && (
                <div className="wiz-grid-2">
                    <AmountInput
                        label="TDS the client held back"
                        value={tds}
                        onValueChange={(v) => {
                            setTds(v);
                            if (v !== null && v > 0 && amount !== null) {
                                setAmount(
                                    Math.max(0, invoice.balancePaise - v),
                                );
                            }
                        }}
                        error={errors.tds_paise}
                        help="Optional"
                    />
                    <Select
                        label="TDS section"
                        value={section}
                        placeholder="Pick a section"
                        options={tax.tdsSections.map((s) => ({
                            value: s.value,
                            label: s.label,
                        }))}
                        onChange={(e) => setSection(e.target.value)}
                        error={errors.tds_section}
                        disabled={(tds ?? 0) === 0}
                    />
                </div>
            )}
            <DatePicker
                label="Received on"
                value={on}
                onValueChange={(d) => d && setOn(d)}
                error={errors.received_on}
            />
            <div className="wiz-grid-2">
                <Select
                    label="Into"
                    value={account}
                    options={accounts}
                    onChange={(e) => setAccount(e.target.value)}
                    error={errors.money_account_id}
                />
                <Select
                    label="How"
                    value={method}
                    options={[
                        { value: 'bank', label: 'Bank transfer' },
                        { value: 'upi', label: 'UPI' },
                        { value: 'cheque', label: 'Cheque' },
                        { value: 'cash', label: 'Cash' },
                    ]}
                    onChange={(e) => setMethod(e.target.value)}
                />
            </div>
            <TextInput
                label="Reference"
                value={reference}
                maxLength={64}
                placeholder="UTR or cheque number"
                onChange={(e) => setReference(e.target.value)}
                error={errors.reference}
            />
        </Modal>
    );
}

function CreditModal({
    invoice,
    today,
    onClose,
}: {
    invoice: InvoiceDetail;
    today: string;
    onClose: () => void;
}) {
    const [on, setOn] = useState(today);
    const [reason, setReason] = useState('');
    const [amounts, setAmounts] = useState<Record<number, number | null>>(
        Object.fromEntries(invoice.lines.map((l) => [l.id, null])),
    );
    const { errors, saving, submit } = useSubmit(onClose);
    const foreign = invoice.currency !== 'INR';
    const left = (l: InvoiceDetail['lines'][number]) =>
        foreign ? (l.creditableMinor ?? 0) : l.creditablePaise;
    const total = invoice.lines.reduce((s, l) => {
        const a = amounts[l.id] ?? 0;
        const rate =
            !foreign && l.taxablePaise > 0
                ? (l.cgstPaise + l.sgstPaise + l.igstPaise) / l.taxablePaise
                : 0;

        return s + a + Math.round(a * rate);
    }, 0);

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title="Credit note"
            subtitle={`Against ${invoice.number}. Reduces the income and GST it covers.`}
            icon={ReceiptIndianRupee}
            footer={
                <>
                    <Button variant="secondary" size="lg" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        variant="secondary"
                        size="lg"
                        onClick={() =>
                            setAmounts(
                                Object.fromEntries(
                                    invoice.lines.map((l) => [l.id, left(l)]),
                                ),
                            )
                        }
                    >
                        Credit everything left
                    </Button>
                    <Button
                        variant="primary"
                        size="lg"
                        disc={Check}
                        loading={saving}
                        onClick={() =>
                            submit(storeCreditNote(invoice.id).url, {
                                issued_on: on,
                                reason: reason.trim(),
                                lines: Object.fromEntries(
                                    Object.entries(amounts).map(([id, a]) => [
                                        id,
                                        a ?? 0,
                                    ]),
                                ),
                            })
                        }
                    >
                        Issue{' '}
                        {total > 0
                            ? formatCurrency(total, invoice.currency)
                            : 'credit note'}
                    </Button>
                </>
            }
        >
            <TextInput
                label="Reason"
                value={reason}
                maxLength={160}
                placeholder="Discount agreed, or invoice cancelled"
                onChange={(e) => setReason(e.target.value)}
                error={errors.reason}
            />
            <DatePicker
                label="Date"
                value={on}
                onValueChange={(d) => d && setOn(d)}
                error={errors.issued_on}
            />
            {errors.lines && (
                <p className="t-caption t-neg m-0" role="alert">
                    {errors.lines}
                </p>
            )}
            {invoice.lines.map((l) => (
                <AmountInput
                    key={l.id}
                    label={l.description}
                    prefix={
                        CURRENCY_SYMBOLS[invoice.currency] ?? invoice.currency
                    }
                    value={amounts[l.id] ?? null}
                    onValueChange={(v) =>
                        setAmounts((all) => ({ ...all, [l.id]: v }))
                    }
                    help={
                        foreign
                            ? `Up to ${formatCurrency(left(l), invoice.currency)}, at the invoice’s rate.`
                            : `Taxable value to credit, up to ${formatInr(l.creditablePaise)}. GST at ${l.rateBps / 100}% comes off with it.`
                    }
                    error={errors[`lines.${l.id}`]}
                />
            ))}
        </Modal>
    );
}

function WriteOffModal({
    invoice,
    today,
    onClose,
}: {
    invoice: InvoiceDetail;
    today: string;
    onClose: () => void;
}) {
    const foreign = invoice.currency !== 'INR';
    const [amount, setAmount] = useState<number | null>(
        foreign ? invoice.foreignBalanceMinor : invoice.balancePaise,
    );
    const [on, setOn] = useState(today);
    const [reason, setReason] = useState('');
    const { errors, saving, submit } = useSubmit(onClose);

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title="Write off as a bad debt"
            subtitle="Posts the amount to Bad debts. The GST on it stays paid: a write-off isn’t a credit note."
            icon={Ban}
            size="sm"
            footer={
                <>
                    <Button variant="secondary" size="lg" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        variant="primary"
                        size="lg"
                        disc={Check}
                        loading={saving}
                        onClick={() =>
                            submit(storeWriteOff(invoice.id).url, {
                                written_off_on: on,
                                amount_paise: amount ?? 0,
                                reason: reason.trim(),
                            })
                        }
                    >
                        Write off
                    </Button>
                </>
            }
        >
            <AmountInput
                label={foreign ? `Amount (${invoice.currency})` : 'Amount'}
                prefix={CURRENCY_SYMBOLS[invoice.currency] ?? invoice.currency}
                value={amount}
                onValueChange={setAmount}
                error={errors.amount_paise}
                help={
                    foreign
                        ? 'Written off at what it is carried at in the books.'
                        : undefined
                }
            />
            <DatePicker
                label="Date"
                value={on}
                onValueChange={(d) => d && setOn(d)}
                error={errors.written_off_on}
            />
            <TextInput
                label="Reason"
                value={reason}
                maxLength={160}
                placeholder="Client closed down"
                onChange={(e) => setReason(e.target.value)}
                error={errors.reason}
            />
        </Modal>
    );
}
