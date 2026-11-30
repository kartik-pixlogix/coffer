import { Head, Link, router } from '@inertiajs/react';
import { CheckCircle2, Download, TriangleAlert, Wallet } from 'lucide-react';
import { PageHeader } from '@/components/shell/page-header';
import { AlertBanner } from '@/components/ui/alert-banner';
import { DatePicker } from '@/components/ui/date-picker';
import { KpiTile } from '@/components/ui/kpi-tile';
import { TableWrap } from '@/components/ui/table-wrap';
import { formatCurrency, formatDate, formatInr } from '@/lib/format';
import { show as showInvoice } from '@/routes/invoices';
import {
    exportMethod as exportReceivables,
    index as receivablesIndex,
} from '@/routes/receivables';
import type { Aging, AgingBucket } from '@/types/invoicing';

type Props = {
    aging: Aging;
    buckets: Record<AgingBucket, string>;
    today: string;
};

const ORDER: AgingBucket[] = ['current', 'd30', 'd60', 'd90', 'older'];

/**
 * Receivables (D169): who owes what as on a date, aged by days past due, with the total tied to
 * the trade receivable accounts in the books.
 */
export default function Receivables({ aging, buckets, today }: Props) {
    const overdue = aging.total - aging.buckets.current;
    const tied = aging.total === aging.ledger;
    const max = Math.max(1, ...ORDER.map((b) => Math.max(0, aging.buckets[b])));

    return (
        <>
            <Head title="Receivables" />
            <PageHeader
                kicker="Finance"
                title="Receivables"
                crumbs={[{ title: 'Receivables' }]}
                actions={
                    <>
                        <DatePicker
                            aria-label="As on"
                            value={aging.asOf}
                            max={today}
                            onValueChange={(d) =>
                                d &&
                                router.get(
                                    receivablesIndex().url,
                                    d === today ? {} : { as_of: d },
                                    { preserveScroll: true, replace: true },
                                )
                            }
                        />
                        <a
                            className="cf-btn cf-btn--secondary cf-btn--lg"
                            href={
                                exportReceivables({
                                    query: { as_of: aging.asOf },
                                }).url
                            }
                            download
                        >
                            <Download
                                size={18}
                                strokeWidth={1.5}
                                aria-hidden="true"
                            />
                            Export
                        </a>
                    </>
                }
            />

            <section className="iv-kpis" aria-label="Receivables totals">
                <KpiTile
                    headingLevel="h2"
                    title="Owed to you"
                    icon={Wallet}
                    paise={aging.total}
                    caption={`As on ${formatDate(aging.asOf)}`}
                />
                <KpiTile
                    headingLevel="h2"
                    title="Overdue"
                    icon={TriangleAlert}
                    paise={overdue}
                    caption={`${aging.invoices.filter((i) => i.daysOverdue > 0).length} invoices past due`}
                />
                <KpiTile
                    headingLevel="h2"
                    title="Books agree"
                    icon={CheckCircle2}
                    value={tied ? 'Yes' : 'No'}
                    caption={
                        tied
                            ? 'Matches the trade receivable accounts'
                            : `Ledger shows ${formatInr(aging.ledger)}`
                    }
                />
            </section>

            {!tied && (
                <AlertBanner
                    variant="warn"
                    title="The aging doesn’t match the books"
                >
                    The trade receivable accounts show {formatInr(aging.ledger)}
                    ; the invoices add up to {formatInr(aging.total)}. Run the
                    ledger check, or ask support.
                </AlertBanner>
            )}

            <section className="cf-card iv-card" aria-labelledby="ag-h">
                <h2 id="ag-h" className="cf-dot-title t-title">
                    Aging
                </h2>
                <ul className="iv-aging">
                    {ORDER.map((b) => (
                        <li key={b}>
                            <span className="t-caption t-muted">
                                {buckets[b]}
                            </span>
                            <span className="iv-aging-bar" aria-hidden="true">
                                <span
                                    className={
                                        b === 'current'
                                            ? 'iv-aging-fill'
                                            : 'iv-aging-fill iv-aging-fill--late'
                                    }
                                    style={{
                                        width: `${(Math.max(0, aging.buckets[b]) / max) * 100}%`,
                                    }}
                                />
                            </span>
                            <span className="t-money-sm">
                                {formatInr(aging.buckets[b])}
                            </span>
                        </li>
                    ))}
                </ul>
            </section>

            <section className="cf-card iv-card" aria-labelledby="cl-h">
                <h2 id="cl-h" className="cf-dot-title t-title">
                    By client
                </h2>
                <TableWrap label="Receivables by client">
                    <table className="s3-table iv-table">
                        <thead>
                            <tr>
                                <th scope="col">Client</th>
                                {ORDER.map((b) => (
                                    <th key={b} scope="col" className="s3-num">
                                        {buckets[b]}
                                    </th>
                                ))}
                                <th scope="col" className="s3-num">
                                    Total
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {aging.clients.length === 0 && (
                                <tr>
                                    <td colSpan={7} className="t-muted">
                                        Nobody owes you anything as on this
                                        date.
                                    </td>
                                </tr>
                            )}
                            {aging.clients.map((c) => (
                                <tr key={c.id}>
                                    <th scope="row">{c.name}</th>
                                    {ORDER.map((b) => (
                                        <td
                                            key={b}
                                            className="s3-num t-money-sm"
                                        >
                                            {c.buckets[b] === 0
                                                ? '—'
                                                : formatInr(c.buckets[b])}
                                        </td>
                                    ))}
                                    <td className="s3-num t-money-sm font-medium">
                                        {formatInr(c.total)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                        {aging.clients.length > 0 && (
                            <tfoot>
                                <tr>
                                    <th scope="row">Total</th>
                                    {ORDER.map((b) => (
                                        <td
                                            key={b}
                                            className="s3-num t-money-sm"
                                        >
                                            {formatInr(aging.buckets[b])}
                                        </td>
                                    ))}
                                    <td className="s3-num t-money-sm font-medium">
                                        {formatInr(aging.total)}
                                    </td>
                                </tr>
                            </tfoot>
                        )}
                    </table>
                </TableWrap>
            </section>

            <section className="cf-card iv-card" aria-labelledby="in-h">
                <h2 id="in-h" className="cf-dot-title t-title">
                    Invoices owed
                </h2>
                <TableWrap label="Invoices owed">
                    <table className="s3-table iv-table">
                        <thead>
                            <tr>
                                <th scope="col">Invoice</th>
                                <th scope="col">Client</th>
                                <th scope="col">Due</th>
                                <th scope="col" className="s3-num">
                                    Days overdue
                                </th>
                                <th scope="col" className="s3-num">
                                    Total
                                </th>
                                <th scope="col" className="s3-num">
                                    Owed
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {aging.invoices.length === 0 && (
                                <tr>
                                    <td colSpan={6} className="t-muted">
                                        None.
                                    </td>
                                </tr>
                            )}
                            {aging.invoices.map((i) => (
                                <tr key={i.id}>
                                    <td>
                                        <Link
                                            className="cf-link t-money-sm"
                                            href={showInvoice(i.id).url}
                                        >
                                            {i.number}
                                        </Link>
                                    </td>
                                    <td>{i.client}</td>
                                    <td>{formatDate(i.dueDate)}</td>
                                    <td
                                        className={`s3-num t-money-sm ${i.daysOverdue > 0 ? 't-neg' : ''}`}
                                    >
                                        {i.daysOverdue > 0
                                            ? i.daysOverdue
                                            : '—'}
                                    </td>
                                    <td className="s3-num t-money-sm">
                                        {formatInr(i.total)}
                                    </td>
                                    <td className="s3-num t-money-sm font-medium">
                                        {formatInr(i.balance)}
                                        {i.foreignBalance !== null && (
                                            <span className="t-caption t-muted iv-block">
                                                {formatCurrency(
                                                    i.foreignBalance,
                                                    i.currency,
                                                )}
                                            </span>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </TableWrap>
            </section>
        </>
    );
}
