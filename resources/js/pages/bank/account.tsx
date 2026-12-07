import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Ban,
    Check,
    Ellipsis,
    Lock,
    Receipt,
    Undo2,
    Wallet,
    Wand2,
} from 'lucide-react';
import { useState } from 'react';
import { VoucherNo } from '@/components/finance/voucher-no';
import { PageHeader } from '@/components/shell/page-header';
import { AmountInput } from '@/components/ui/amount-input';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { DropdownMenu } from '@/components/ui/dropdown-menu';
import { IconButton } from '@/components/ui/icon-button';
import { Modal } from '@/components/ui/modal';
import { Select } from '@/components/ui/select';
import { StatusPill } from '@/components/ui/status-pill';
import { TableWrap } from '@/components/ui/table-wrap';
import { TextInput } from '@/components/ui/text-input';
import { formatDate, formatInr } from '@/lib/format';
import {
    applyRules,
    index as bankIndex,
    reconcile as reconcileRoute,
    show as showAccount,
} from '@/routes/bank';
import { update as actOnLine } from '@/routes/bank/lines';
import { destroy as undoReconciliation } from '@/routes/bank/reconciliations';
import type {
    BankLineRow,
    BankOptions,
    Option,
    ReconciliationSummary,
    Suggestion,
} from '@/types/bank';

type Paginated<T> = {
    data: T[];
    prev_page_url: string | null;
    next_page_url: string | null;
    from: number | null;
    to: number | null;
    total: number;
};

type Props = {
    account: { id: number; name: string; bankLabel: string | null };
    filter: 'unmatched' | 'matched' | 'ignored' | 'all';
    lines: Paginated<BankLineRow>;
    counts: Record<string, number>;
    summary: ReconciliationSummary;
    reconciliations: {
        id: number;
        reconciledTo: string;
        statementPaise: number;
    }[];
    statements: {
        id: number;
        fileName: string;
        bank: string;
        from: string | null;
        to: string | null;
        lines: number;
        duplicates: number;
    }[];
    transferAccounts: Option[];
    options: BankOptions;
    today: string;
    abilities: { manage: boolean };
};

type Dialog = {
    kind: 'expense' | 'income' | 'transfer';
    line: BankLineRow;
} | null;

const FILTERS = [
    ['unmatched', 'To match'],
    ['matched', 'Matched'],
    ['ignored', 'Ignored'],
    ['all', 'All'],
] as const;

const TONE = { unmatched: 'warn', matched: 'pos', ignored: 'neutral' } as const;
const LABEL = {
    unmatched: 'To match',
    matched: 'Matched',
    ignored: 'Ignored',
} as const;

/**
 * One account's statement lines (D177) and its reconciliation (D179): match each line to an
 * entry or turn it into one, then mark the account reconciled once the balances agree.
 */
export default function BankAccount(props: Props) {
    const { account, filter, lines, counts, abilities: can } = props;
    const [dialog, setDialog] = useState<Dialog>(null);
    const [busy, setBusy] = useState<number | null>(null);

    const act = (line: BankLineRow, data: Record<string, unknown>) =>
        router.post(actOnLine(line.id).url, data as never, {
            preserveScroll: true,
            onStart: () => setBusy(line.id),
            onFinish: () => setBusy(null),
        });

    const accept = (line: BankLineRow, s: Suggestion) => {
        if (s.kind === 'entry') {
            act(line, { action: 'match', entry_id: s.id });
        } else if (s.kind === 'invoice') {
            act(line, { action: 'receipt', invoice_id: s.id });
        } else if (s.kind === 'transfer') {
            act(line, { action: 'transfer', money_account_id: s.id });
        } else {
            setDialog({
                kind: line.amountPaise < 0 ? 'expense' : 'income',
                line,
            });
        }
    };

    return (
        <>
            <Head title={`${account.name} · Bank`} />
            <PageHeader
                kicker="Bank"
                title={account.name}
                crumbs={[
                    { title: 'Bank', href: bankIndex().url },
                    { title: account.name },
                ]}
                actions={
                    can.manage && (
                        <Button
                            variant="secondary"
                            size="lg"
                            icon={Wand2}
                            onClick={() =>
                                router.post(
                                    applyRules(account.id).url,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            Apply rules
                        </Button>
                    )
                }
            />

            <div className="iv-doc">
                <div className="iv-main">
                    <section className="cf-card iv-card" aria-labelledby="bl-h">
                        <div className="cf-kv flex-wrap gap-2">
                            <h2 id="bl-h" className="cf-dot-title t-title">
                                Statement lines
                            </h2>
                            <nav className="iv-actions" aria-label="Show">
                                {FILTERS.map(([key, label]) => (
                                    <Link
                                        key={key}
                                        href={
                                            showAccount(account.id, {
                                                query:
                                                    key === 'unmatched'
                                                        ? {}
                                                        : { status: key },
                                            }).url
                                        }
                                        className={`cf-btn cf-btn--sm ${filter === key ? 'cf-btn--primary' : 'cf-btn--ghost'}`}
                                        aria-current={
                                            filter === key ? 'page' : undefined
                                        }
                                        preserveScroll
                                    >
                                        {label}
                                        {key !== 'all' && counts[key]
                                            ? ` (${counts[key]})`
                                            : ''}
                                    </Link>
                                ))}
                            </nav>
                        </div>
                        {lines.data.length === 0 ? (
                            <p className="t-body t-muted m-0">
                                {filter === 'unmatched'
                                    ? 'Everything imported is matched.'
                                    : 'Nothing here.'}
                            </p>
                        ) : (
                            <TableWrap label="Statement lines">
                                <table className="s3-table iv-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Date</th>
                                            <th scope="col">Narration</th>
                                            <th scope="col" className="s3-num">
                                                Amount
                                            </th>
                                            <th scope="col">Match</th>
                                            <th scope="col">
                                                <span className="cf-sr">
                                                    Actions
                                                </span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {lines.data.map((l) => (
                                            <tr key={l.id}>
                                                <td>{formatDate(l.date)}</td>
                                                <td>
                                                    {l.narration}
                                                    {l.reference && (
                                                        <span className="t-caption t-muted iv-block">
                                                            {l.reference}
                                                        </span>
                                                    )}
                                                </td>
                                                <td
                                                    className={`s3-num t-money-sm ${l.amountPaise < 0 ? 't-neg' : 't-pos'}`}
                                                >
                                                    {formatInr(l.amountPaise, {
                                                        signed: true,
                                                    })}
                                                </td>
                                                <td>
                                                    {l.status ===
                                                    'unmatched' ? (
                                                        l.suggestions.length >
                                                        0 ? (
                                                            <div className="iv-acts">
                                                                {l.suggestions.map(
                                                                    (s) => (
                                                                        <Button
                                                                            key={`${s.kind}-${s.id}`}
                                                                            variant="secondary"
                                                                            size="sm"
                                                                            disabled={
                                                                                !can.manage ||
                                                                                busy ===
                                                                                    l.id
                                                                            }
                                                                            onClick={() =>
                                                                                accept(
                                                                                    l,
                                                                                    s,
                                                                                )
                                                                            }
                                                                        >
                                                                            {
                                                                                s.label
                                                                            }
                                                                            {s.detail && (
                                                                                <span className="t-caption t-muted">
                                                                                    {' '}
                                                                                    ·{' '}
                                                                                    {
                                                                                        s.detail
                                                                                    }
                                                                                </span>
                                                                            )}
                                                                        </Button>
                                                                    ),
                                                                )}
                                                            </div>
                                                        ) : (
                                                            <StatusPill tone="warn">
                                                                {
                                                                    LABEL.unmatched
                                                                }
                                                            </StatusPill>
                                                        )
                                                    ) : (
                                                        <>
                                                            <StatusPill
                                                                tone={
                                                                    TONE[
                                                                        l.status
                                                                    ]
                                                                }
                                                            >
                                                                {
                                                                    LABEL[
                                                                        l.status
                                                                    ]
                                                                }
                                                            </StatusPill>
                                                            {l.voucher && (
                                                                <VoucherNo
                                                                    value={
                                                                        l.voucher
                                                                    }
                                                                />
                                                            )}
                                                            {l.rule && (
                                                                <span className="t-caption t-muted iv-block">
                                                                    Rule{' '}
                                                                    {l.rule}
                                                                </span>
                                                            )}
                                                        </>
                                                    )}
                                                </td>
                                                <td>
                                                    {can.manage && (
                                                        <DropdownMenu
                                                            aria-label={`Actions for the line of ${formatDate(l.date)}`}
                                                            align="end"
                                                            trigger={
                                                                <IconButton
                                                                    icon={
                                                                        Ellipsis
                                                                    }
                                                                    size="sm"
                                                                    aria-label={`More actions for the line of ${formatDate(l.date)}`}
                                                                />
                                                            }
                                                            entries={
                                                                l.status ===
                                                                'unmatched'
                                                                    ? [
                                                                          l.amountPaise <
                                                                          0
                                                                              ? {
                                                                                    label: 'Record as an expense',
                                                                                    icon: Receipt,
                                                                                    onSelect:
                                                                                        () =>
                                                                                            setDialog(
                                                                                                {
                                                                                                    kind: 'expense',
                                                                                                    line: l,
                                                                                                },
                                                                                            ),
                                                                                }
                                                                              : {
                                                                                    label: 'Record as income',
                                                                                    icon: Wallet,
                                                                                    onSelect:
                                                                                        () =>
                                                                                            setDialog(
                                                                                                {
                                                                                                    kind: 'income',
                                                                                                    line: l,
                                                                                                },
                                                                                            ),
                                                                                },
                                                                          {
                                                                              label: 'Transfer between accounts',
                                                                              icon: ArrowLeftRight,
                                                                              disabled:
                                                                                  props
                                                                                      .transferAccounts
                                                                                      .length ===
                                                                                  0,
                                                                              onSelect:
                                                                                  () =>
                                                                                      setDialog(
                                                                                          {
                                                                                              kind: 'transfer',
                                                                                              line: l,
                                                                                          },
                                                                                      ),
                                                                          },
                                                                          {
                                                                              label: 'Ignore',
                                                                              icon: Ban,
                                                                              onSelect:
                                                                                  () =>
                                                                                      act(
                                                                                          l,
                                                                                          {
                                                                                              action: 'ignore',
                                                                                          },
                                                                                      ),
                                                                          },
                                                                      ]
                                                                    : [
                                                                          {
                                                                              label: 'Unmatch',
                                                                              icon: Undo2,
                                                                              onSelect:
                                                                                  () =>
                                                                                      act(
                                                                                          l,
                                                                                          {
                                                                                              action: 'unmatch',
                                                                                          },
                                                                                      ),
                                                                          },
                                                                      ]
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
                        {(lines.prev_page_url || lines.next_page_url) && (
                            <div className="iv-actions">
                                <span className="t-caption t-muted">
                                    {lines.from}–{lines.to} of {lines.total}
                                </span>
                                {lines.prev_page_url && (
                                    <Link
                                        className="cf-btn cf-btn--ghost cf-btn--sm"
                                        href={lines.prev_page_url}
                                        preserveScroll
                                    >
                                        Newer
                                    </Link>
                                )}
                                {lines.next_page_url && (
                                    <Link
                                        className="cf-btn cf-btn--ghost cf-btn--sm"
                                        href={lines.next_page_url}
                                        preserveScroll
                                    >
                                        Older
                                    </Link>
                                )}
                            </div>
                        )}
                    </section>

                    {props.statements.length > 0 && (
                        <section
                            className="cf-card iv-card"
                            aria-labelledby="bs-h"
                        >
                            <h2 id="bs-h" className="cf-dot-title t-title">
                                Imported statements
                            </h2>
                            <ul className="iv-list">
                                {props.statements.map((s) => (
                                    <li key={s.id} className="iv-actions">
                                        <span>
                                            {s.fileName}
                                            <span className="t-caption t-muted">
                                                {' '}
                                                · {s.bank}
                                                {s.from && s.to
                                                    ? ` · ${formatDate(s.from)} to ${formatDate(s.to)}`
                                                    : ''}
                                            </span>
                                        </span>
                                        <span className="t-caption t-muted">
                                            {s.lines} lines
                                            {s.duplicates > 0
                                                ? `, ${s.duplicates} already in`
                                                : ''}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                </div>

                <aside className="iv-aside" aria-label="Reconciliation">
                    <ReconcilePanel {...props} />
                </aside>
            </div>

            {dialog?.kind === 'expense' || dialog?.kind === 'income' ? (
                <EntryModal
                    kind={dialog.kind}
                    line={dialog.line}
                    options={props.options}
                    onClose={() => setDialog(null)}
                />
            ) : null}
            {dialog?.kind === 'transfer' && (
                <TransferModal
                    line={dialog.line}
                    accounts={props.transferAccounts}
                    onClose={() => setDialog(null)}
                />
            )}
        </>
    );
}

function ReconcilePanel({
    account,
    summary,
    reconciliations,
    today,
    abilities: can,
}: Props) {
    const [asOf, setAsOf] = useState(summary.asOf);
    const [statement, setStatement] = useState<number | null>(
        summary.statement,
    );
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const difference = statement === null ? null : statement - summary.book;

    return (
        <section className="cf-card iv-card">
            <h2 className="cf-dot-title t-title">Reconcile</h2>
            <DatePicker
                label="As on"
                value={asOf}
                max={today}
                onValueChange={(d) => {
                    if (!d) {
                        return;
                    }

                    setAsOf(d);
                    router.get(
                        showAccount(account.id, { query: { as_of: d } }).url,
                        {},
                        {
                            preserveScroll: true,
                            preserveState: true,
                            only: ['summary'],
                            onSuccess: () => setStatement(null),
                        },
                    );
                }}
            />
            <AmountInput
                label="Bank balance"
                value={statement ?? summary.statement}
                onValueChange={setStatement}
                help={
                    summary.statement !== null
                        ? 'From the statement; change it if the bank shows otherwise.'
                        : 'Type the balance the bank shows on this date.'
                }
                error={errors.statement_paise}
            />
            <dl className="iv-mini">
                <div>
                    <dt>Books</dt>
                    <dd className="t-money-sm">{formatInr(summary.book)}</dd>
                </div>
                <div>
                    <dt>Difference</dt>
                    <dd
                        className={`t-money-sm ${difference === 0 ? 't-pos' : difference !== null ? 't-neg' : ''}`}
                    >
                        {difference === null
                            ? '—'
                            : formatInr(difference, { signed: true })}
                    </dd>
                </div>
                <div>
                    <dt>Lines to match</dt>
                    <dd>{summary.unmatched.count}</dd>
                </div>
                <div>
                    <dt>Entries not on the statement</dt>
                    <dd>{summary.unbooked.length}</dd>
                </div>
            </dl>
            {summary.unbooked.length > 0 && (
                <ul className="iv-list">
                    {summary.unbooked.slice(0, 8).map((e) => (
                        <li key={e.id} className="iv-actions">
                            <span className="t-caption">
                                {formatDate(e.date)} · {e.voucher ?? 'Entry'}
                                {e.memo ? ` · ${e.memo}` : ''}
                            </span>
                            <span className="t-caption t-money-sm">
                                {formatInr(e.amount, { signed: true })}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {errors.reconciled_to && (
                <p className="cf-field__error m-0" role="alert">
                    {errors.reconciled_to}
                </p>
            )}
            {can.manage && (
                <Button
                    variant="primary"
                    icon={Lock}
                    loading={saving}
                    disabled={difference !== 0}
                    onClick={() =>
                        router.post(
                            reconcileRoute(account.id).url,
                            {
                                reconciled_to: summary.asOf,
                                statement_paise:
                                    statement ?? summary.statement ?? 0,
                            },
                            {
                                preserveScroll: true,
                                onStart: () => setSaving(true),
                                onFinish: () => setSaving(false),
                                onError: setErrors,
                                onSuccess: () => setErrors({}),
                            },
                        )
                    }
                >
                    Mark reconciled to {formatDate(summary.asOf)}
                </Button>
            )}
            <p className="t-caption t-muted m-0">
                Reconciling locks this account up to that date: nothing on it
                can be added, changed or reversed then or earlier until the
                reconciliation is undone.
            </p>
            {reconciliations.length > 0 && (
                <ul className="iv-list">
                    {reconciliations.map((r, i) => (
                        <li key={r.id} className="iv-actions">
                            <span className="t-caption">
                                Reconciled to {formatDate(r.reconciledTo)} at{' '}
                                {formatInr(r.statementPaise)}
                            </span>
                            {can.manage && i === 0 && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    icon={Undo2}
                                    onClick={() =>
                                        router.delete(
                                            undoReconciliation(r.id).url,
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Undo
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function EntryModal({
    kind,
    line,
    options,
    onClose,
}: {
    kind: 'expense' | 'income';
    line: BankLineRow;
    options: BankOptions;
    onClose: () => void;
}) {
    const categories =
        kind === 'expense'
            ? options.expenseCategories
            : options.incomeCategories;
    const [category, setCategory] = useState(categories[0]?.value ?? '');
    const [partner, setPartner] = useState(options.partners[0]?.value ?? '');
    const [text, setText] = useState(line.narration.slice(0, 160));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title={
                kind === 'expense' ? 'Record as an expense' : 'Record as income'
            }
            subtitle={`${formatInr(Math.abs(line.amountPaise))} on ${formatDate(line.date)}`}
            icon={kind === 'expense' ? Receipt : Wallet}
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
                            router.post(
                                actOnLine(line.id).url,
                                {
                                    action: kind,
                                    category_id: category,
                                    brought_in_by:
                                        kind === 'income' && !options.pooled
                                            ? partner
                                            : null,
                                    description: text,
                                },
                                {
                                    preserveScroll: true,
                                    onStart: () => setSaving(true),
                                    onFinish: () => setSaving(false),
                                    onSuccess: onClose,
                                    onError: setErrors,
                                },
                            )
                        }
                    >
                        Record
                    </Button>
                </>
            }
        >
            <Select
                label="Category"
                value={category}
                options={categories}
                onChange={(e) => setCategory(e.target.value)}
                error={errors.category_id}
            />
            {kind === 'income' && !options.pooled && (
                <Select
                    label="Brought in by"
                    value={partner}
                    options={options.partners}
                    onChange={(e) => setPartner(e.target.value)}
                    error={errors.brought_in_by}
                />
            )}
            <TextInput
                label={kind === 'expense' ? 'Description' : 'From'}
                value={text}
                maxLength={160}
                onChange={(e) => setText(e.target.value)}
                error={errors.description ?? errors.line}
            />
            <p className="t-caption t-muted m-0">
                {kind === 'expense'
                    ? 'Posted as an approved expense paid from this account.'
                    : 'Posted as income received into this account.'}
            </p>
        </Modal>
    );
}

function TransferModal({
    line,
    accounts,
    onClose,
}: {
    line: BankLineRow;
    accounts: Option[];
    onClose: () => void;
}) {
    const [other, setOther] = useState(accounts[0]?.value ?? '');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title="Transfer between accounts"
            subtitle={`${formatInr(Math.abs(line.amountPaise))} ${line.amountPaise < 0 ? 'out to' : 'in from'} another account`}
            icon={ArrowLeftRight}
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
                            router.post(
                                actOnLine(line.id).url,
                                { action: 'transfer', money_account_id: other },
                                {
                                    preserveScroll: true,
                                    onStart: () => setSaving(true),
                                    onFinish: () => setSaving(false),
                                    onSuccess: onClose,
                                    onError: setErrors,
                                },
                            )
                        }
                    >
                        Record
                    </Button>
                </>
            }
        >
            <Select
                label={line.amountPaise < 0 ? 'To' : 'From'}
                value={other}
                options={accounts}
                onChange={(e) => setOther(e.target.value)}
                error={errors.money_account_id ?? errors.line}
                help="Accounts held by the same side. Money between sides is a settlement transfer."
            />
        </Modal>
    );
}
