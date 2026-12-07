import { Head, Link, router } from '@inertiajs/react';
import { Check, ListFilter, Pencil, Plus, Trash2, Upload } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/shell/page-header';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { FileDrop } from '@/components/ui/file-drop';
import { IconButton } from '@/components/ui/icon-button';
import { Modal } from '@/components/ui/modal';
import { Select } from '@/components/ui/select';
import { TableWrap } from '@/components/ui/table-wrap';
import { TextInput } from '@/components/ui/text-input';
import { Toggle } from '@/components/ui/toggle';
import { formatDate, formatInr } from '@/lib/format';
import { show as showAccount } from '@/routes/bank';
import {
    destroy as destroyImport,
    show as showImport,
    store as storeImport,
} from '@/routes/bank/imports';
import {
    destroy as destroyRule,
    store as storeRule,
    update as updateRule,
} from '@/routes/bank/rules';
import type { BankAccountRow, BankOptions, BankRule } from '@/types/bank';

type Props = {
    accounts: BankAccountRow[];
    rules: BankRule[];
    drafts: {
        id: number;
        fileName: string;
        account: string;
        createdAt: string | null;
    }[];
    options: BankOptions;
    abilities: { manage: boolean };
};

const ACTIONS = {
    expense: 'Expense',
    income: 'Income',
    ignore: 'Ignore',
} as const;

/**
 * Bank (D176–D180): each rupee account's book and statement balances, what's waiting to be
 * matched and how far it's reconciled; uploading a statement; and the matching rules.
 */
export default function BankIndex({
    accounts,
    rules,
    drafts,
    options,
    abilities: can,
}: Props) {
    const [account, setAccount] = useState(String(accounts[0]?.id ?? ''));
    const [file, setFile] = useState<File | null>(null);
    const [uploading, setUploading] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [editing, setEditing] = useState<BankRule | 'new' | null>(null);
    const [removing, setRemoving] = useState<BankRule | null>(null);

    const upload = () =>
        router.post(
            storeImport().url,
            { money_account_id: account, file },
            {
                forceFormData: true,
                onStart: () => setUploading(true),
                onFinish: () => setUploading(false),
                onError: setErrors,
            },
        );

    return (
        <>
            <Head title="Bank" />
            <PageHeader
                kicker="Finance"
                title="Bank"
                crumbs={[{ title: 'Bank' }]}
            />

            <div className="iv-kpis">
                {accounts.map((a) => (
                    <Link
                        key={a.id}
                        href={showAccount(a.id).url}
                        className="cf-card iv-card cf-hover"
                    >
                        <p className="t-caption t-muted m-0">
                            {a.name}
                            {a.bankLabel ? ` · ${a.bankLabel}` : ''}
                        </p>
                        <p className="t-heading t-money m-0">
                            {formatInr(a.bookPaise)}
                        </p>
                        <p className="t-caption m-0">
                            {a.statementPaise !== null
                                ? `Bank: ${formatInr(a.statementPaise)}`
                                : 'No statement yet'}
                        </p>
                        <p className="t-caption t-muted m-0">
                            {a.unmatched > 0
                                ? `${a.unmatched} to match`
                                : 'Nothing to match'}
                            {a.reconciledTo
                                ? ` · reconciled to ${formatDate(a.reconciledTo)}`
                                : ''}
                        </p>
                    </Link>
                ))}
            </div>

            {can.manage && (
                <section className="cf-card iv-card" aria-labelledby="bk-up">
                    <h2 id="bk-up" className="cf-dot-title t-title">
                        Import a statement
                    </h2>
                    <p className="t-caption t-muted m-0">
                        Download the statement from net banking as CSV or Excel
                        (.xlsx). HDFC, ICICI, Axis, Kotak and SBI columns are
                        recognised; for others you pick the columns. Lines
                        already imported are skipped.
                    </p>
                    <div className="iv-grid iv-grid--2">
                        <Select
                            label="Into"
                            value={account}
                            options={accounts.map((a) => ({
                                value: String(a.id),
                                label: a.name,
                            }))}
                            onChange={(e) => setAccount(e.target.value)}
                            error={errors.money_account_id}
                        />
                        <FileDrop
                            aria-label="Statement file"
                            variant="row"
                            title={file ? file.name : 'Choose a file'}
                            limits="CSV or XLSX, up to 5 MB"
                            accept=".csv,.xlsx,.txt"
                            maxSize={5 * 1024 * 1024}
                            onFiles={(files) => setFile(files[0] ?? null)}
                            error={errors.file}
                        />
                    </div>
                    <div className="iv-actions">
                        <Button
                            variant="primary"
                            icon={Upload}
                            loading={uploading}
                            disabled={file === null || account === ''}
                            onClick={upload}
                        >
                            Upload and check columns
                        </Button>
                    </div>
                    {drafts.length > 0 && (
                        <ul className="iv-list">
                            {drafts.map((d) => (
                                <li key={d.id} className="iv-actions">
                                    <Link
                                        className="cf-link"
                                        href={showImport(d.id).url}
                                    >
                                        {d.fileName} · {d.account} (not yet
                                        imported)
                                    </Link>
                                    <IconButton
                                        icon={Trash2}
                                        size="sm"
                                        aria-label={`Discard ${d.fileName}`}
                                        onClick={() =>
                                            router.delete(
                                                destroyImport(d.id).url,
                                            )
                                        }
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            )}

            <section className="cf-card iv-card" aria-labelledby="bk-rules">
                <div className="cf-kv">
                    <h2 id="bk-rules" className="cf-dot-title t-title">
                        Rules
                    </h2>
                    {can.manage && (
                        <Button
                            variant="secondary"
                            icon={Plus}
                            onClick={() => setEditing('new')}
                        >
                            Add rule
                        </Button>
                    )}
                </div>
                <p className="t-caption t-muted m-0">
                    When a new line’s narration contains the text, it is
                    suggested as that entry (or ignored). The first matching
                    rule wins.
                </p>
                {rules.length === 0 ? (
                    <p className="t-body m-0">
                        No rules yet. Try “AWS” → Expense · Software.
                    </p>
                ) : (
                    <TableWrap label="Rules">
                        <table className="s3-table iv-table">
                            <thead>
                                <tr>
                                    <th scope="col">Rule</th>
                                    <th scope="col">Narration contains</th>
                                    <th scope="col">Then</th>
                                    <th scope="col">
                                        <span className="cf-sr">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {rules.map((r) => (
                                    <tr
                                        key={r.id}
                                        className={r.active ? '' : 't-muted'}
                                    >
                                        <td>
                                            {r.name}
                                            {!r.active && (
                                                <span className="t-caption iv-block">
                                                    Off
                                                </span>
                                            )}
                                        </td>
                                        <td className="t-mono">
                                            {r.contains}
                                            <span className="t-caption t-muted iv-block">
                                                {r.direction === 'in'
                                                    ? 'Money in'
                                                    : r.direction === 'out'
                                                      ? 'Money out'
                                                      : 'Either way'}
                                            </span>
                                        </td>
                                        <td>
                                            {ACTIONS[r.action]}
                                            {r.category
                                                ? ` · ${r.category}`
                                                : ''}
                                        </td>
                                        <td className="iv-actions">
                                            {can.manage && (
                                                <>
                                                    <IconButton
                                                        icon={Pencil}
                                                        size="sm"
                                                        aria-label={`Edit rule ${r.name}`}
                                                        onClick={() =>
                                                            setEditing(r)
                                                        }
                                                    />
                                                    <IconButton
                                                        icon={Trash2}
                                                        size="sm"
                                                        aria-label={`Delete rule ${r.name}`}
                                                        onClick={() =>
                                                            setRemoving(r)
                                                        }
                                                    />
                                                </>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </TableWrap>
                )}
            </section>

            {editing !== null && (
                <RuleModal
                    rule={editing === 'new' ? null : editing}
                    options={options}
                    onClose={() => setEditing(null)}
                />
            )}
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(o) => !o && setRemoving(null)}
                title="Delete this rule?"
                description="Lines it already tagged keep their match."
                icon={Trash2}
                confirmLabel="Delete"
                onConfirm={() => {
                    if (removing) {
                        router.delete(destroyRule(removing.id).url, {
                            preserveScroll: true,
                        });
                    }

                    setRemoving(null);
                }}
            />
        </>
    );
}

function RuleModal({
    rule,
    options,
    onClose,
}: {
    rule: BankRule | null;
    options: BankOptions;
    onClose: () => void;
}) {
    const [name, setName] = useState(rule?.name ?? '');
    const [contains, setContains] = useState(rule?.contains ?? '');
    const [direction, setDirection] = useState<string>(
        rule?.direction ?? 'out',
    );
    const [action, setAction] = useState<string>(rule?.action ?? 'expense');
    const [category, setCategory] = useState(
        rule?.categoryId ? String(rule.categoryId) : '',
    );
    const [partner, setPartner] = useState(
        rule?.partnerId ? String(rule.partnerId) : '',
    );
    const [accountId, setAccountId] = useState(
        rule?.moneyAccountId ? String(rule.moneyAccountId) : '',
    );
    const [active, setActive] = useState(rule?.active ?? true);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const categories =
        action === 'income'
            ? options.incomeCategories
            : options.expenseCategories;

    const save = () => {
        const data = {
            name,
            contains,
            direction,
            action,
            category_id:
                action === 'ignore' || category === '' ? null : category,
            partner_id: partner === '' ? null : partner,
            money_account_id: accountId === '' ? null : accountId,
            active,
        };
        const visit = {
            preserveScroll: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: onClose,
            onError: setErrors,
        };

        if (rule) {
            router.put(updateRule(rule.id).url, data, visit);
        } else {
            router.post(storeRule().url, data, visit);
        }
    };

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title={rule ? 'Edit rule' : 'Add a rule'}
            icon={ListFilter}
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
                placeholder="AWS bills"
                onChange={(e) => setName(e.target.value)}
                error={errors.name}
            />
            <div className="wiz-grid-2">
                <TextInput
                    label="Narration contains"
                    value={contains}
                    maxLength={80}
                    placeholder="AWS"
                    onChange={(e) => setContains(e.target.value)}
                    error={errors.contains}
                />
                <Select
                    label="Money"
                    value={direction}
                    options={[
                        { value: 'out', label: 'Going out' },
                        { value: 'in', label: 'Coming in' },
                        { value: 'any', label: 'Either way' },
                    ]}
                    onChange={(e) => setDirection(e.target.value)}
                />
            </div>
            <div className="wiz-grid-2">
                <Select
                    label="Then"
                    value={action}
                    options={[
                        { value: 'expense', label: 'Suggest an expense' },
                        { value: 'income', label: 'Suggest income' },
                        { value: 'ignore', label: 'Ignore the line' },
                    ]}
                    onChange={(e) => {
                        setAction(e.target.value);
                        setCategory('');
                    }}
                    error={errors.action}
                />
                {action !== 'ignore' && (
                    <Select
                        label="Category"
                        value={category}
                        placeholder="Pick a category"
                        options={categories}
                        onChange={(e) => setCategory(e.target.value)}
                        error={errors.category_id}
                    />
                )}
            </div>
            {action === 'income' && !options.pooled && (
                <Select
                    label="Brought in by"
                    value={partner}
                    placeholder="Ask each time"
                    options={options.partners}
                    onChange={(e) => setPartner(e.target.value)}
                    error={errors.partner_id}
                />
            )}
            <Select
                label="On"
                value={accountId}
                placeholder="Every account"
                options={options.accounts}
                onChange={(e) => setAccountId(e.target.value)}
                error={errors.money_account_id}
            />
            <Toggle checked={active} onCheckedChange={setActive}>
                Rule is on
            </Toggle>
        </Modal>
    );
}
