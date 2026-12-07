import { Head, Link, router } from '@inertiajs/react';
import {
    AlertTriangle,
    CalendarClock,
    FileText,
    Pause,
    Pencil,
    Play,
    Plus,
    Receipt,
    Repeat,
    Trash2,
    Users,
    Wallet,
} from 'lucide-react';
import { useState } from 'react';
import { cleanQuery } from '@/components/finance/fy-menu';
import { PageHeader } from '@/components/shell/page-header';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DataTable } from '@/components/ui/data-table';
import type { DataTableColumn } from '@/components/ui/data-table';
import { DropdownMenu } from '@/components/ui/dropdown-menu';
import { FilterChip, FilterChipGroup } from '@/components/ui/filter-chips';
import { IconButton } from '@/components/ui/icon-button';
import { KpiTile } from '@/components/ui/kpi-tile';
import { Pager, PaginationBar } from '@/components/ui/pagination';
import { SearchField } from '@/components/ui/search-field';
import { StatusPill } from '@/components/ui/status-pill';
import { LinkTab, LinkTabs } from '@/components/ui/tabs';
import { formatCurrency, formatDate, formatInr } from '@/lib/format';
import { index as clientsIndex } from '@/routes/clients';
import {
    create as createInvoice,
    index as invoicesIndex,
    show as showInvoice,
} from '@/routes/invoices';
import { create as createQuote, show as showQuote } from '@/routes/quotes';
import {
    create as createRecurring,
    destroy as destroyRecurring,
    edit as editRecurring,
    toggle as toggleRecurring,
} from '@/routes/recurring';
import type { Paginated } from '@/types/finance';
import type { InvoiceRow, QuoteRow, RecurringRow } from '@/types/invoicing';

type Tab = 'invoices' | 'quotes' | 'recurring';
type Filter = 'all' | 'draft' | 'unpaid' | 'overdue' | 'paid';

type Props = {
    tab: Tab;
    filter: Filter;
    search: string;
    kpis: {
        outstandingPaise: number;
        overduePaise: number;
        overdueCount: number;
        invoicedThisMonthPaise: number;
        drafts: number;
    };
    invoices: Paginated<InvoiceRow>;
    quotes: QuoteRow[];
    recurring: RecurringRow[];
    counts: { quotes: number; recurring: number; clients: number };
    abilities: { manage: boolean };
};

const FILTERS: { value: Filter; label: string }[] = [
    { value: 'all', label: 'All' },
    { value: 'draft', label: 'Drafts' },
    { value: 'unpaid', label: 'Unpaid' },
    { value: 'overdue', label: 'Overdue' },
    { value: 'paid', label: 'Paid' },
];

/**
 * Invoices (D166–D168): what's owed and overdue, the invoices with their status, and the
 * quotes and recurring invoices as tabs. No design board covers invoicing (v2); it uses
 * the Income page's look.
 */
export default function Invoices(props: Props) {
    const {
        tab,
        filter,
        search,
        kpis,
        invoices,
        quotes,
        recurring,
        counts,
        abilities: can,
    } = props;
    const [query, setQuery] = useState(search);
    const [removing, setRemoving] = useState<RecurringRow | null>(null);

    const visit = (next: Record<string, string | number | null | undefined>) =>
        router.get(
            invoicesIndex().url,
            cleanQuery({
                tab: tab === 'invoices' ? null : tab,
                status: filter === 'all' ? null : filter,
                q: search || null,
                ...next,
            }),
            { preserveState: true, preserveScroll: true, replace: true },
        );

    const invoiceColumns: DataTableColumn<InvoiceRow>[] = [
        {
            key: 'number',
            header: 'Invoice',
            width: 'minmax(160px,1fr)',
            cell: (r) => (
                <Link
                    href={showInvoice(r.id).url}
                    className="cf-link t-money-sm"
                >
                    {r.number ?? 'Draft'}
                </Link>
            ),
        },
        {
            key: 'client',
            header: 'Client',
            width: 'minmax(200px,2fr)',
            cell: (r) => (
                <span className="cf-stack">
                    <span className="t-label-strong">{r.client}</span>
                    {r.recurring && (
                        <span className="t-caption t-muted">Recurring</span>
                    )}
                </span>
            ),
        },
        {
            key: 'date',
            header: 'Date',
            width: '120px',
            cell: (r) => formatDate(r.issueDate),
        },
        {
            key: 'due',
            header: 'Due',
            width: '150px',
            cell: (r) => (
                <span className="cf-stack">
                    <span>{formatDate(r.dueDate)}</span>
                    {r.daysOverdue > 0 && r.balancePaise > 0 && (
                        <span className="t-caption t-neg">
                            {r.daysOverdue}{' '}
                            {r.daysOverdue === 1 ? 'day' : 'days'} overdue
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'total',
            header: 'Total',
            width: '130px',
            numeric: true,
            cell: (r) =>
                r.foreignTotalMinor !== null
                    ? formatCurrency(r.foreignTotalMinor, r.currency)
                    : formatInr(r.totalPaise),
        },
        {
            key: 'balance',
            header: 'Owed',
            width: '130px',
            numeric: true,
            className: (r) => (r.balancePaise > 0 ? 'font-medium' : 't-muted'),
            cell: (r) =>
                r.status === 'draft'
                    ? '—'
                    : r.foreignBalanceMinor !== null
                      ? formatCurrency(r.foreignBalanceMinor, r.currency)
                      : formatInr(r.balancePaise),
        },
        {
            key: 'status',
            header: 'Status',
            width: '170px',
            skeleton: 'pill',
            cell: (r) => (
                <StatusPill
                    tone={r.tone}
                    size="sm"
                    icon={r.status === 'overdue' ? AlertTriangle : undefined}
                >
                    {r.statusLabel}
                </StatusPill>
            ),
        },
    ];

    const quoteColumns: DataTableColumn<QuoteRow>[] = [
        {
            key: 'number',
            header: 'Quote',
            width: 'minmax(160px,1fr)',
            cell: (r) => (
                <Link href={showQuote(r.id).url} className="cf-link t-money-sm">
                    {r.number}
                </Link>
            ),
        },
        {
            key: 'client',
            header: 'Client',
            width: 'minmax(200px,2fr)',
            className: 't-label-strong',
            cell: (r) => r.client,
        },
        {
            key: 'date',
            header: 'Date',
            width: '120px',
            cell: (r) => formatDate(r.issueDate),
        },
        {
            key: 'valid',
            header: 'Valid until',
            width: '130px',
            cell: (r) => (r.validUntil ? formatDate(r.validUntil) : '—'),
        },
        {
            key: 'total',
            header: 'Total',
            width: '130px',
            numeric: true,
            cell: (r) =>
                r.foreignTotalMinor !== null
                    ? formatCurrency(r.foreignTotalMinor, r.currency)
                    : formatInr(r.totalPaise),
        },
        {
            key: 'status',
            header: 'Status',
            width: '140px',
            skeleton: 'pill',
            cell: (r) => (
                <StatusPill tone={r.tone} size="sm">
                    {r.statusLabel}
                </StatusPill>
            ),
        },
    ];

    const recurringColumns: DataTableColumn<RecurringRow>[] = [
        {
            key: 'name',
            header: 'Retainer',
            width: 'minmax(220px,2fr)',
            cell: (r) => (
                <span className="cf-stack">
                    <span className="t-label-strong">{r.name}</span>
                    <span className="t-caption t-muted">{r.client}</span>
                </span>
            ),
        },
        {
            key: 'frequency',
            header: 'How often',
            width: '140px',
            cell: (r) => r.frequencyLabel,
        },
        {
            key: 'next',
            header: 'Next invoice',
            width: '140px',
            cell: (r) => (r.active ? formatDate(r.nextIssueOn) : '—'),
        },
        {
            key: 'total',
            header: 'Each invoice',
            width: '130px',
            numeric: true,
            cell: (r) => formatInr(r.totalPaise),
        },
        {
            key: 'status',
            header: 'Status',
            width: '150px',
            skeleton: 'pill',
            cell: (r) => (
                <StatusPill
                    tone={r.active ? 'pos' : 'neutral'}
                    size="sm"
                    icon={r.active ? Repeat : Pause}
                >
                    {r.active
                        ? r.autoSend
                            ? 'Active · emailed'
                            : 'Active'
                        : 'Paused'}
                </StatusPill>
            ),
        },
    ];

    const newButton =
        tab === 'quotes' ? (
            <Link
                className="cf-btn cf-btn--primary cf-btn--lg"
                href={createQuote().url}
            >
                <Plus size={18} strokeWidth={1.5} aria-hidden="true" />
                New quote
            </Link>
        ) : tab === 'recurring' ? (
            <Link
                className="cf-btn cf-btn--primary cf-btn--lg"
                href={createRecurring().url}
            >
                <Plus size={18} strokeWidth={1.5} aria-hidden="true" />
                New recurring invoice
            </Link>
        ) : (
            <Link
                className="cf-btn cf-btn--primary cf-btn--lg"
                href={createInvoice().url}
            >
                <Plus size={18} strokeWidth={1.5} aria-hidden="true" />
                New invoice
            </Link>
        );

    return (
        <>
            <Head title="Invoices" />
            <PageHeader
                kicker="Finance"
                title="Invoices"
                crumbs={[{ title: 'Invoices' }]}
                actions={
                    <>
                        <Link
                            className="cf-btn cf-btn--secondary cf-btn--lg"
                            href={clientsIndex().url}
                        >
                            <Users
                                size={18}
                                strokeWidth={1.5}
                                aria-hidden="true"
                            />
                            Clients
                        </Link>
                        {can.manage && newButton}
                    </>
                }
            />

            <section className="iv-kpis" aria-label="Invoice totals">
                <KpiTile
                    headingLevel="h2"
                    title="Outstanding"
                    icon={Wallet}
                    paise={kpis.outstandingPaise}
                    caption="Owed on issued invoices"
                />
                <KpiTile
                    headingLevel="h2"
                    title="Overdue"
                    icon={AlertTriangle}
                    paise={kpis.overduePaise}
                    caption={`${kpis.overdueCount} ${kpis.overdueCount === 1 ? 'invoice' : 'invoices'} past due`}
                />
                <KpiTile
                    headingLevel="h2"
                    title="Invoiced this month"
                    icon={Receipt}
                    paise={kpis.invoicedThisMonthPaise}
                    caption={`${kpis.drafts} ${kpis.drafts === 1 ? 'draft' : 'drafts'} not yet issued`}
                />
            </section>

            <section
                className="cf-card flex min-w-0 flex-col gap-3"
                aria-label="Invoices, quotes and retainers"
            >
                <LinkTabs aria-label="Invoicing">
                    <LinkTab
                        href={invoicesIndex().url}
                        current={tab === 'invoices'}
                        preserveScroll
                    >
                        Invoices
                    </LinkTab>
                    <LinkTab
                        href={invoicesIndex({ query: { tab: 'quotes' } }).url}
                        current={tab === 'quotes'}
                        count={counts.quotes}
                        preserveScroll
                    >
                        Quotes
                    </LinkTab>
                    <LinkTab
                        href={
                            invoicesIndex({ query: { tab: 'recurring' } }).url
                        }
                        current={tab === 'recurring'}
                        count={counts.recurring}
                        preserveScroll
                    >
                        Recurring
                    </LinkTab>
                </LinkTabs>

                {tab !== 'recurring' && (
                    <div className="cf-kv flex-wrap gap-2">
                        {tab === 'invoices' ? (
                            <FilterChipGroup aria-label="Status">
                                {FILTERS.map((f) => (
                                    <FilterChip
                                        key={f.value}
                                        pressed={filter === f.value}
                                        onClick={() =>
                                            visit({
                                                status:
                                                    f.value === 'all'
                                                        ? null
                                                        : f.value,
                                                page: null,
                                            })
                                        }
                                    >
                                        {f.label}
                                    </FilterChip>
                                ))}
                            </FilterChipGroup>
                        ) : (
                            <span />
                        )}
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                visit({ q: query.trim() || null, page: null });
                            }}
                        >
                            <SearchField
                                aria-label="Search by number or client"
                                placeholder="Number or client"
                                value={query}
                                onValueChange={setQuery}
                            />
                        </form>
                    </div>
                )}

                {tab === 'invoices' && (
                    <>
                        <DataTable
                            aria-label="Invoices"
                            rows={invoices.data}
                            columns={invoiceColumns}
                            getRowId={(r) => String(r.id)}
                            minWidth={960}
                            empty={{
                                title:
                                    filter === 'all' && search === ''
                                        ? counts.clients === 0
                                            ? 'Add a client, then raise your first invoice'
                                            : 'No invoices yet'
                                        : 'No invoices match',
                                icon: FileText,
                                action:
                                    can.manage &&
                                    filter === 'all' &&
                                    search === '' ? (
                                        <Link
                                            className="cf-btn cf-btn--secondary cf-btn--sm"
                                            href={
                                                counts.clients === 0
                                                    ? clientsIndex().url
                                                    : createInvoice().url
                                            }
                                        >
                                            {counts.clients === 0
                                                ? 'Add a client'
                                                : 'New invoice'}
                                        </Link>
                                    ) : (
                                        <Button
                                            variant="secondary"
                                            size="sm"
                                            onClick={() => {
                                                setQuery('');
                                                visit({
                                                    status: null,
                                                    q: null,
                                                    page: null,
                                                });
                                            }}
                                        >
                                            Show all
                                        </Button>
                                    ),
                            }}
                        />
                        <PaginationBar
                            summary={`Showing ${invoices.data.length} of ${invoices.total} ${invoices.total === 1 ? 'invoice' : 'invoices'}`}
                        >
                            {invoices.last_page > 1 && (
                                <Pager
                                    page={invoices.current_page}
                                    pageCount={invoices.last_page}
                                    onPageChange={(page) => visit({ page })}
                                />
                            )}
                        </PaginationBar>
                    </>
                )}

                {tab === 'quotes' && (
                    <DataTable
                        aria-label="Quotes"
                        rows={quotes}
                        columns={quoteColumns}
                        getRowId={(r) => String(r.id)}
                        minWidth={820}
                        empty={{
                            title: search ? 'No quotes match' : 'No quotes yet',
                            icon: FileText,
                            action:
                                can.manage && !search ? (
                                    <Link
                                        className="cf-btn cf-btn--secondary cf-btn--sm"
                                        href={createQuote().url}
                                    >
                                        New quote
                                    </Link>
                                ) : undefined,
                        }}
                    />
                )}

                {tab === 'recurring' && (
                    <DataTable
                        aria-label="Recurring invoices"
                        rows={recurring}
                        columns={recurringColumns}
                        getRowId={(r) => String(r.id)}
                        minWidth={820}
                        actionsWidth="80px"
                        rowActions={
                            can.manage
                                ? (r) => (
                                      <span className="cf-rowacts">
                                          <DropdownMenu
                                              aria-label={`Actions for ${r.name}`}
                                              align="end"
                                              trigger={
                                                  <IconButton
                                                      icon={CalendarClock}
                                                      size="sm"
                                                      aria-label={`More actions for ${r.name}`}
                                                  />
                                              }
                                              entries={[
                                                  {
                                                      label: 'Edit',
                                                      icon: Pencil,
                                                      onSelect: () =>
                                                          router.visit(
                                                              editRecurring(
                                                                  r.id,
                                                              ).url,
                                                          ),
                                                  },
                                                  {
                                                      label: r.active
                                                          ? 'Pause'
                                                          : 'Resume',
                                                      icon: r.active
                                                          ? Pause
                                                          : Play,
                                                      onSelect: () =>
                                                          router.post(
                                                              toggleRecurring(
                                                                  r.id,
                                                              ).url,
                                                              {},
                                                              {
                                                                  preserveScroll: true,
                                                              },
                                                          ),
                                                  },
                                                  {
                                                      label: 'Delete',
                                                      icon: Trash2,
                                                      danger: true,
                                                      onSelect: () =>
                                                          setRemoving(r),
                                                  },
                                              ]}
                                          />
                                      </span>
                                  )
                                : undefined
                        }
                        empty={{
                            title: 'No recurring invoices',
                            icon: Repeat,
                            action: can.manage ? (
                                <Link
                                    className="cf-btn cf-btn--secondary cf-btn--sm"
                                    href={createRecurring().url}
                                >
                                    Set up a retainer
                                </Link>
                            ) : undefined,
                        }}
                    />
                )}
            </section>

            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(o) => !o && setRemoving(null)}
                title="Delete this recurring invoice?"
                description={
                    removing
                        ? `“${removing.name}” stops; invoices it already raised stay.`
                        : undefined
                }
                icon={Trash2}
                confirmLabel="Delete"
                onConfirm={() => {
                    if (removing) {
                        router.delete(destroyRecurring(removing.id).url, {
                            preserveScroll: true,
                            onFinish: () => setRemoving(null),
                        });
                    }
                }}
            />
        </>
    );
}
