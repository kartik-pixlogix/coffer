import { Head, router } from '@inertiajs/react';
import {
    Archive,
    ArchiveRestore,
    ArrowRightLeft,
    Check,
    Landmark,
    Pencil,
    Plus,
    Scale,
    Trash2,
    Undo2,
} from 'lucide-react';
import { useState } from 'react';
import { VoucherNo } from '@/components/finance/voucher-no';
import { SettingsShell } from '@/components/settings/settings-shell';
import { AmountInput } from '@/components/ui/amount-input';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DatePicker } from '@/components/ui/date-picker';
import { IconButton } from '@/components/ui/icon-button';
import { Modal } from '@/components/ui/modal';
import { Select } from '@/components/ui/select';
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
    archive as archiveAccount,
    convert as convertRoute,
    revalue as revalueRoute,
    store as storeAccount,
    update as updateAccount,
} from '@/routes/settings/money-accounts';
import { destroy as destroyConversion } from '@/routes/settings/money-accounts/conversions';
import { undo as undoRevaluation } from '@/routes/settings/money-accounts/revaluations';
import type {
    ConversionRow,
    MoneyAccountRow,
    Option,
    Revaluation,
} from '@/types/fx';

type Props = {
    accounts: MoneyAccountRow[];
    conversions: ConversionRow[];
    revaluation: Revaluation;
    options: { currencies: Option[]; sides: Option[]; jv: boolean };
    today: string;
};

const KIND_LABELS: Record<MoneyAccountRow['kind'], string> = {
    company: 'Company account',
    side: 'Side account',
    bank: 'Bank',
    cash: 'Cash',
};

function useSubmit(onDone: () => void) {
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const send = (
        method: 'post' | 'put',
        url: string,
        data: Record<string, unknown>,
    ) =>
        router[method](url, data as never, {
            preserveScroll: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: () => {
                setErrors({});
                onDone();
            },
            onError: setErrors,
        });

    return { errors, saving, send };
}

/**
 * Settings › Money accounts (D172, D175): bank and cash accounts in rupees or a foreign
 * currency, conversions of foreign currency to rupees, and the optional year-end
 * revaluation of foreign balances. No design board covers it (v2): Settings card layout.
 */
export default function MoneyAccounts({
    accounts,
    conversions,
    revaluation,
    options,
    today,
}: Props) {
    const [editing, setEditing] = useState<MoneyAccountRow | 'new' | null>(
        null,
    );
    const [converting, setConverting] = useState(false);
    const [removing, setRemoving] = useState<ConversionRow | null>(null);
    const [undoing, setUndoing] = useState<number | null>(null);
    const foreign = accounts.filter((a) => a.currency !== 'INR' && !a.archived);

    return (
        <SettingsShell
            tab="money-accounts"
            title="Money accounts"
            crumb="Money accounts"
            actions={
                <>
                    {foreign.length > 0 && (
                        <Button
                            variant="secondary"
                            size="lg"
                            icon={ArrowRightLeft}
                            onClick={() => setConverting(true)}
                        >
                            Convert to rupees
                        </Button>
                    )}
                    <Button
                        variant="primary"
                        size="lg"
                        icon={Plus}
                        onClick={() => setEditing('new')}
                    >
                        Add account
                    </Button>
                </>
            }
        >
            <Head title="Money accounts" />

            <section className="cf-card co-card" aria-labelledby="ma-h">
                <h2 id="ma-h" className="cf-dot-title t-title">
                    Accounts
                </h2>
                <p className="t-caption t-muted m-0">
                    Where money sits. A foreign-currency account (EEFC) keeps
                    its balance in that currency; the books carry it in rupees
                    at what it came in at.
                </p>
                <TableWrap label="Money accounts">
                    <table className="s3-table iv-table">
                        <thead>
                            <tr>
                                <th scope="col">Account</th>
                                <th scope="col">Kind</th>
                                <th scope="col">Currency</th>
                                <th scope="col" className="s3-num">
                                    Balance
                                </th>
                                <th scope="col">
                                    <span className="cf-sr">Actions</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {accounts.map((a) => (
                                <tr
                                    key={a.id}
                                    className={a.archived ? 't-muted' : ''}
                                >
                                    <td>
                                        <strong>{a.name}</strong>
                                        {a.bankLabel && (
                                            <span className="t-caption t-muted iv-block">
                                                {a.bankLabel}
                                            </span>
                                        )}
                                        {a.archived && (
                                            <span className="t-caption t-muted iv-block">
                                                Archived
                                            </span>
                                        )}
                                    </td>
                                    <td>
                                        {KIND_LABELS[a.kind]}
                                        {a.side && (
                                            <span className="t-caption t-muted iv-block">
                                                {a.side}
                                            </span>
                                        )}
                                    </td>
                                    <td className="t-mono">{a.currency}</td>
                                    <td className="s3-num t-money-sm">
                                        {a.foreignMinor !== null && (
                                            <span className="iv-block">
                                                {formatCurrency(
                                                    a.foreignMinor,
                                                    a.currency,
                                                )}
                                            </span>
                                        )}
                                        <span
                                            className={
                                                a.foreignMinor !== null
                                                    ? 't-caption t-muted'
                                                    : ''
                                            }
                                        >
                                            {formatInr(a.balancePaise)}
                                        </span>
                                    </td>
                                    <td className="iv-actions">
                                        <IconButton
                                            icon={Pencil}
                                            size="sm"
                                            aria-label={`Edit ${a.name}`}
                                            onClick={() => setEditing(a)}
                                        />
                                        {!a.builtIn && (
                                            <IconButton
                                                icon={
                                                    a.archived
                                                        ? ArchiveRestore
                                                        : Archive
                                                }
                                                size="sm"
                                                aria-label={`${a.archived ? 'Restore' : 'Archive'} ${a.name}`}
                                                onClick={() =>
                                                    router.patch(
                                                        archiveAccount(a.id)
                                                            .url,
                                                        {},
                                                        {
                                                            preserveScroll: true,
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
            </section>

            {conversions.length > 0 && (
                <section className="cf-card co-card" aria-labelledby="cv-h">
                    <h2 id="cv-h" className="cf-dot-title t-title">
                        Conversions
                    </h2>
                    <TableWrap label="Currency conversions">
                        <table className="s3-table iv-table">
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col">From → to</th>
                                    <th scope="col" className="s3-num">
                                        Converted
                                    </th>
                                    <th scope="col" className="s3-num">
                                        Received
                                    </th>
                                    <th scope="col" className="s3-num">
                                        Gain / loss
                                    </th>
                                    <th scope="col">
                                        <span className="cf-sr">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {conversions.map((c) => (
                                    <tr key={c.id}>
                                        <td>
                                            {formatDate(c.convertedOn)}
                                            <VoucherNo value={c.voucher} />
                                        </td>
                                        <td>
                                            {c.from} → {c.to}
                                            <span className="t-caption t-muted iv-block">
                                                at ₹{c.rate}
                                                {c.reference
                                                    ? ` · ${c.reference}`
                                                    : ''}
                                            </span>
                                        </td>
                                        <td className="s3-num t-money-sm">
                                            {c.foreign}
                                        </td>
                                        <td className="s3-num t-money-sm">
                                            {formatInr(c.amountPaise)}
                                        </td>
                                        <td
                                            className={`s3-num t-money-sm ${c.fxPaise < 0 ? 't-neg' : c.fxPaise > 0 ? 't-pos' : ''}`}
                                        >
                                            {formatInr(c.fxPaise, {
                                                signed: true,
                                            })}
                                        </td>
                                        <td className="iv-actions">
                                            <IconButton
                                                icon={Trash2}
                                                size="sm"
                                                aria-label={`Delete the conversion of ${c.foreign}`}
                                                onClick={() => setRemoving(c)}
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </TableWrap>
                </section>
            )}

            <RevaluationCard
                revaluation={revaluation}
                onUndo={(id) => setUndoing(id)}
            />

            {editing !== null && (
                <AccountModal
                    account={editing === 'new' ? null : editing}
                    options={options}
                    onClose={() => setEditing(null)}
                />
            )}
            {converting && (
                <ConvertModal
                    accounts={accounts.filter((a) => !a.archived)}
                    today={today}
                    onClose={() => setConverting(false)}
                />
            )}

            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(o) => !o && setRemoving(null)}
                title="Delete this conversion?"
                description="Its entry is reversed: the foreign currency is back in its account and the rupees come out."
                icon={Trash2}
                confirmLabel="Delete"
                onConfirm={() => {
                    if (removing) {
                        router.delete(destroyConversion(removing.id).url, {
                            preserveScroll: true,
                        });
                    }

                    setRemoving(null);
                }}
            />
            <ConfirmDialog
                open={undoing !== null}
                onOpenChange={(o) => !o && setUndoing(null)}
                title="Undo this revaluation?"
                description="Opposite entries are posted on the year end and the day after, so the foreign balances go back to what they were booked at."
                icon={Undo2}
                confirmLabel="Undo"
                onConfirm={() => {
                    if (undoing !== null) {
                        router.post(
                            undoRevaluation(undoing).url,
                            {},
                            { preserveScroll: true },
                        );
                    }

                    setUndoing(null);
                }}
            />
        </SettingsShell>
    );
}

function RevaluationCard({
    revaluation,
    onUndo,
}: {
    revaluation: Revaluation;
    onUndo: (id: number) => void;
}) {
    const currencies = [...new Set(revaluation.rows.map((r) => r.currency))];
    const [rates, setRates] = useState<Record<string, string>>(() =>
        Object.fromEntries(
            currencies.map((c) => [c, revaluation.suggested[c] ?? '']),
        ),
    );
    const { errors, saving, send } = useSubmit(() => undefined);

    const restated = (foreign: number, currency: string): number | null => {
        const rate = parseRate(rates[currency] ?? '');

        return rate === null ? null : foreignToPaise(foreign, rate);
    };
    const net = revaluation.rows.reduce((sum, r) => {
        const value = restated(r.foreign, r.currency);

        return value === null ? sum : sum + value - r.carrying;
    }, 0);

    if (
        revaluation.rows.length === 0 &&
        revaluation.history.length === 0 &&
        !revaluation.done
    ) {
        return null;
    }

    return (
        <section className="cf-card co-card" aria-labelledby="rv-h">
            <h2 id="rv-h" className="cf-dot-title t-title">
                Year-end revaluation
            </h2>
            <p className="t-caption t-muted m-0">
                Optional. Restates what is still open in a foreign currency on{' '}
                {formatDate(revaluation.yearEnd)} at the closing rate, and
                reverses it the next day, so receipts are still settled at what
                each invoice was booked at. Have your CA confirm the closing
                rates.
            </p>
            {revaluation.done ? (
                <p className="t-body m-0">
                    {formatDate(revaluation.yearEnd)} has been revalued.
                </p>
            ) : revaluation.rows.length === 0 ? (
                <p className="t-body m-0">
                    Nothing is open in a foreign currency on{' '}
                    {formatDate(revaluation.yearEnd)}.
                </p>
            ) : (
                <>
                    <div className="co-grid">
                        {currencies.map((c) => (
                            <TextInput
                                key={c}
                                label={`Closing rate, ₹ per ${c}`}
                                value={rates[c] ?? ''}
                                inputMode="decimal"
                                className="t-mono"
                                placeholder="84.25"
                                onChange={(e) =>
                                    setRates((r) => ({
                                        ...r,
                                        [c]: e.target.value,
                                    }))
                                }
                                error={errors[`rates.${c}`]}
                            />
                        ))}
                    </div>
                    <TableWrap label="Open foreign balances">
                        <table className="s3-table iv-table">
                            <thead>
                                <tr>
                                    <th scope="col">Invoice or account</th>
                                    <th scope="col" className="s3-num">
                                        Open
                                    </th>
                                    <th scope="col" className="s3-num">
                                        Booked at
                                    </th>
                                    <th scope="col" className="s3-num">
                                        At closing rate
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {revaluation.rows.map((r) => {
                                    const value = restated(
                                        r.foreign,
                                        r.currency,
                                    );

                                    return (
                                        <tr
                                            key={`${r.invoiceId ?? 'a'}-${r.moneyAccountId ?? 'i'}`}
                                        >
                                            <td>{r.label}</td>
                                            <td className="s3-num t-money-sm">
                                                {formatCurrency(
                                                    r.foreign,
                                                    r.currency,
                                                )}
                                            </td>
                                            <td className="s3-num t-money-sm">
                                                {formatInr(r.carrying)}
                                            </td>
                                            <td className="s3-num t-money-sm">
                                                {value === null
                                                    ? '—'
                                                    : formatInr(value)}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </TableWrap>
                    {errors.revalued_on && (
                        <p className="cf-field__error m-0" role="alert">
                            {errors.revalued_on}
                        </p>
                    )}
                    {errors.rates && (
                        <p className="cf-field__error m-0" role="alert">
                            {errors.rates}
                        </p>
                    )}
                    <div className="iv-actions">
                        <span className="t-body">
                            {net >= 0 ? 'Exchange gain ' : 'Exchange loss '}
                            <strong className="t-money-sm">
                                {formatInr(Math.abs(net))}
                            </strong>
                        </span>
                        <Button
                            variant="primary"
                            icon={Scale}
                            loading={saving}
                            disabled={!revaluation.open}
                            onClick={() =>
                                send('post', revalueRoute().url, {
                                    revalued_on: revaluation.yearEnd,
                                    rates,
                                })
                            }
                        >
                            Revalue
                        </Button>
                    </div>
                </>
            )}
            {revaluation.history.length > 0 && (
                <ul className="iv-list">
                    {revaluation.history.map((h) => (
                        <li key={h.id} className="iv-actions">
                            <span>
                                {formatDate(h.revaluedOn)} ·{' '}
                                {h.netPaise >= 0 ? 'gain' : 'loss'}{' '}
                                {formatInr(Math.abs(h.netPaise))}, reversed{' '}
                                {formatDate(h.reversedOn)}
                            </span>
                            {h.canUndo && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    icon={Undo2}
                                    onClick={() => onUndo(h.id)}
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

function AccountModal({
    account,
    options,
    onClose,
}: {
    account: MoneyAccountRow | null;
    options: Props['options'];
    onClose: () => void;
}) {
    const [name, setName] = useState(account?.name ?? '');
    const [kind, setKind] = useState<string>(account?.kind ?? 'bank');
    const [currency, setCurrency] = useState(account?.currency ?? 'INR');
    const [bankLabel, setBankLabel] = useState(account?.bankLabel ?? '');
    const [side, setSide] = useState(
        account?.sideId ? String(account.sideId) : '',
    );
    const { errors, saving, send } = useSubmit(onClose);
    const builtIn = account?.builtIn ?? false;
    const locked = builtIn || (account?.hasEntries ?? false);

    const save = () => {
        const data = {
            name,
            kind,
            currency,
            bank_label: bankLabel.trim() || null,
            side_id: side === '' ? null : Number(side),
        };

        if (account) {
            send('put', updateAccount(account.id).url, data);
        } else {
            send('post', storeAccount().url, data);
        }
    };

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title={account ? `Edit ${account.name}` : 'Add a money account'}
            icon={Landmark}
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
                        onClick={save}
                    >
                        Save
                    </Button>
                </>
            }
        >
            <TextInput
                label="Name"
                value={name}
                maxLength={80}
                placeholder="HDFC current account"
                onChange={(e) => setName(e.target.value)}
                error={errors.name}
            />
            {!builtIn && (
                <div className="wiz-grid-2">
                    <Select
                        label="Kind"
                        value={kind}
                        options={[
                            { value: 'bank', label: 'Bank' },
                            { value: 'cash', label: 'Cash' },
                        ]}
                        onChange={(e) => setKind(e.target.value)}
                        error={errors.kind}
                    />
                    <Select
                        label="Currency"
                        value={currency}
                        options={options.currencies}
                        onChange={(e) => setCurrency(e.target.value)}
                        error={errors.currency}
                        disabled={locked}
                        help={
                            locked
                                ? 'Fixed once the account has entries.'
                                : undefined
                        }
                    />
                </div>
            )}
            <TextInput
                label="Bank and account"
                value={bankLabel}
                maxLength={120}
                placeholder="HDFC ·· 4521"
                onChange={(e) => setBankLabel(e.target.value)}
                error={errors.bank_label}
                help="Optional. Stored encrypted."
            />
            {options.jv && !builtIn && (
                <Select
                    label="Held by"
                    value={side}
                    placeholder="The joint venture"
                    options={options.sides}
                    onChange={(e) => setSide(e.target.value)}
                    error={errors.side_id}
                    disabled={locked}
                    help="Money in a side’s account counts as that side holding it."
                />
            )}
            {currency !== 'INR' && !builtIn && (
                <p className="t-caption t-muted m-0">
                    Used for receipts against {currency} invoices and for
                    conversions to rupees. Expenses can’t be paid from it yet:
                    convert to a rupee account first.
                </p>
            )}
        </Modal>
    );
}

function ConvertModal({
    accounts,
    today,
    onClose,
}: {
    accounts: MoneyAccountRow[];
    today: string;
    onClose: () => void;
}) {
    const sources = accounts.filter((a) => a.currency !== 'INR');
    const [from, setFrom] = useState(String(sources[0]?.id ?? ''));
    const source = sources.find((a) => String(a.id) === from);
    const targets = accounts.filter(
        (a) => a.currency === 'INR' && a.sideId === (source?.sideId ?? null),
    );
    const [to, setTo] = useState(String(targets[0]?.id ?? ''));
    const [on, setOn] = useState(today);
    const [minor, setMinor] = useState<number | null>(null);
    const [paise, setPaise] = useState<number | null>(null);
    const [reference, setReference] = useState('');
    const { errors, saving, send } = useSubmit(onClose);
    const currency = source?.currency ?? 'USD';
    const rate =
        minor && paise ? formatRate(Math.round((paise * 1e6) / minor)) : null;

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title="Convert to rupees"
            subtitle="Foreign currency sold to the bank"
            icon={ArrowRightLeft}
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
                            send('post', convertRoute().url, {
                                from_account_id: from,
                                to_account_id: to,
                                converted_on: on,
                                foreign_minor: minor ?? 0,
                                amount_paise: paise ?? 0,
                                reference: reference.trim() || null,
                            })
                        }
                    >
                        Record
                    </Button>
                </>
            }
        >
            <div className="wiz-grid-2">
                <Select
                    label="From"
                    value={from}
                    options={sources.map((a) => ({
                        value: String(a.id),
                        label: `${a.name} (${a.currency})`,
                    }))}
                    onChange={(e) => {
                        setFrom(e.target.value);
                        setTo('');
                    }}
                    error={errors.from_account_id}
                    help={
                        source?.foreignMinor !== null &&
                        source?.foreignMinor !== undefined
                            ? `Holds ${formatCurrency(source.foreignMinor, currency)}`
                            : undefined
                    }
                />
                <Select
                    label="Into"
                    value={to}
                    placeholder="Pick a rupee account"
                    options={targets.map((a) => ({
                        value: String(a.id),
                        label: a.name,
                    }))}
                    onChange={(e) => setTo(e.target.value)}
                    error={errors.to_account_id}
                />
            </div>
            <div className="wiz-grid-2">
                <AmountInput
                    label="Converted"
                    prefix={CURRENCY_SYMBOLS[currency] ?? currency}
                    value={minor}
                    onValueChange={setMinor}
                    error={errors.foreign_minor}
                />
                <AmountInput
                    label="Rupees received"
                    value={paise}
                    onValueChange={setPaise}
                    error={errors.amount_paise}
                    help={rate ? `₹${rate} per ${currency}` : undefined}
                />
            </div>
            <DatePicker
                label="Converted on"
                value={on}
                max={today}
                onValueChange={(d) => d && setOn(d)}
                error={errors.converted_on}
            />
            <TextInput
                label="Reference"
                value={reference}
                maxLength={64}
                placeholder="Bank deal number"
                onChange={(e) => setReference(e.target.value)}
                error={errors.reference}
            />
        </Modal>
    );
}
