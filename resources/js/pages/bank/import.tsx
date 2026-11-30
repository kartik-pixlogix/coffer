import { Head, router } from '@inertiajs/react';
import { Check, Columns3, Trash2, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/shell/page-header';
import { AlertBanner } from '@/components/ui/alert-banner';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/select';
import { TableWrap } from '@/components/ui/table-wrap';
import { formatDate, formatInr } from '@/lib/format';
import { index as bankIndex, show as showAccount } from '@/routes/bank';
import {
    commit as commitImport,
    destroy as discardImport,
    update as mapImport,
} from '@/routes/bank/imports';
import type { ImportPreview, StatementColumns } from '@/types/bank';

type Props = {
    statement: {
        id: number;
        fileName: string;
        bank: string;
        account: string;
        accountId: number;
    };
    detected: boolean;
    headerRow: number;
    header: string[];
    sample: string[][];
    columns: StatementColumns;
    problems: Record<string, string>;
    preview: ImportPreview | null;
};

const FIELDS: [keyof StatementColumns, string, string][] = [
    ['date', 'Date', 'Required'],
    ['narration', 'Narration', 'Required'],
    ['debit', 'Withdrawals', 'With deposits, or use one amount'],
    ['credit', 'Deposits', ''],
    ['amount', 'Amount', 'One column, money in and out'],
    ['drcr', 'Dr / Cr', 'With an amount column'],
    ['balance', 'Balance', 'Recommended: checks the amounts'],
    ['reference', 'Reference', 'Cheque or UTR'],
    ['valueDate', 'Value date', 'Optional'],
];

/**
 * Importing a statement (D176): check which row is the header and which column is which
 * (filled in when the bank's columns are recognised), see what will come in, then import.
 */
export default function BankImport({
    statement,
    detected,
    headerRow,
    header,
    sample,
    columns,
    problems,
    preview,
}: Props) {
    const [row, setRow] = useState(String(headerRow));
    const [map, setMap] = useState<Record<string, string>>(
        Object.fromEntries(
            FIELDS.map(([f]) => [
                f,
                columns[f] === null ? '' : String(columns[f]),
            ]),
        ),
    );
    const [saving, setSaving] = useState<'map' | 'import' | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const headerCells = sample[Number(row)] ?? header;
    const columnOptions = headerCells.map((cell, i) => ({
        value: String(i),
        label: cell === '' ? `Column ${i + 1}` : cell,
    }));
    const ready = Object.keys(problems).length === 0 && preview !== null;

    const saveMapping = () =>
        router.put(
            mapImport(statement.id).url,
            {
                header_row: Number(row),
                columns: Object.fromEntries(
                    Object.entries(map).map(([k, v]) => [
                        k,
                        v === '' ? null : Number(v),
                    ]),
                ),
            },
            {
                preserveScroll: true,
                onStart: () => setSaving('map'),
                onFinish: () => setSaving(null),
                onError: setErrors,
            },
        );

    return (
        <>
            <Head title={`Import ${statement.fileName}`} />
            <PageHeader
                kicker="Bank"
                title="Import a statement"
                crumbs={[
                    { title: 'Bank', href: bankIndex().url },
                    {
                        title: statement.account,
                        href: showAccount(statement.accountId).url,
                    },
                    { title: statement.fileName },
                ]}
                actions={
                    <>
                        <Button
                            variant="ghost"
                            size="lg"
                            icon={Trash2}
                            onClick={() =>
                                router.delete(discardImport(statement.id).url)
                            }
                        >
                            Discard
                        </Button>
                        <Button
                            variant="primary"
                            size="lg"
                            disc={Check}
                            loading={saving === 'import'}
                            disabled={
                                !ready ||
                                (preview?.counts.errors ?? 0) > 0 ||
                                (preview?.counts.new ?? 0) === 0
                            }
                            onClick={() =>
                                router.post(
                                    commitImport(statement.id).url,
                                    {},
                                    {
                                        onStart: () => setSaving('import'),
                                        onFinish: () => setSaving(null),
                                        onError: setErrors,
                                    },
                                )
                            }
                        >
                            Import {preview ? preview.counts.new : ''} lines
                        </Button>
                    </>
                }
            />

            {errors.statement && (
                <AlertBanner variant="neg" title="Can’t import yet">
                    {errors.statement}
                </AlertBanner>
            )}

            <section className="cf-card iv-card" aria-labelledby="im-map">
                <h2 id="im-map" className="cf-dot-title t-title">
                    Columns
                </h2>
                <p className="t-caption t-muted m-0">
                    {detected
                        ? `Recognised as ${statement.bank === 'Other' ? 'a bank statement' : statement.bank}. Check the columns below.`
                        : 'The columns weren’t recognised. Pick the header row and say which column is which.'}
                </p>
                <div className="iv-grid">
                    <Select
                        label="Header row"
                        value={row}
                        options={sample.map((cells, i) => ({
                            value: String(i),
                            label: `Row ${i + 1}: ${cells.filter(Boolean).slice(0, 3).join(' · ') || '(blank)'}`,
                        }))}
                        onChange={(e) => setRow(e.target.value)}
                        error={errors.header_row}
                    />
                    {FIELDS.map(([field, label, help]) => (
                        <Select
                            key={field}
                            label={label}
                            value={map[field]}
                            placeholder="Not in this file"
                            options={columnOptions}
                            onChange={(e) =>
                                setMap((m) => ({
                                    ...m,
                                    [field]: e.target.value,
                                }))
                            }
                            help={help || undefined}
                            error={problems[field]}
                        />
                    ))}
                </div>
                <div className="iv-actions">
                    <Button
                        variant="secondary"
                        icon={Columns3}
                        loading={saving === 'map'}
                        onClick={saveMapping}
                    >
                        Use these columns
                    </Button>
                </div>
            </section>

            {preview && (
                <section className="cf-card iv-card" aria-labelledby="im-pv">
                    <h2 id="im-pv" className="cf-dot-title t-title">
                        Preview
                    </h2>
                    <dl className="iv-facts">
                        <div>
                            <dt>Period</dt>
                            <dd>
                                {preview.from && preview.to
                                    ? `${formatDate(preview.from)} to ${formatDate(preview.to)}`
                                    : '—'}
                            </dd>
                        </div>
                        <div>
                            <dt>New lines</dt>
                            <dd>{preview.counts.new}</dd>
                        </div>
                        <div>
                            <dt>Already imported</dt>
                            <dd>{preview.counts.duplicates}</dd>
                        </div>
                        <div>
                            <dt>Money in · out</dt>
                            <dd className="t-money-sm">
                                {formatInr(preview.counts.in)} ·{' '}
                                {formatInr(preview.counts.out)}
                            </dd>
                        </div>
                        <div>
                            <dt>Closing balance</dt>
                            <dd className="t-money-sm">
                                {preview.closing === null
                                    ? '—'
                                    : formatInr(preview.closing)}
                            </dd>
                        </div>
                    </dl>
                    {preview.balanceBreak !== null && (
                        <AlertBanner
                            variant="warn"
                            icon={TriangleAlert}
                            title="The balances don’t add up"
                        >
                            From row {preview.balanceBreak}, the balance doesn’t
                            follow from the amounts. Check the withdrawal and
                            deposit columns aren’t swapped.
                        </AlertBanner>
                    )}
                    {preview.errors.length > 0 && (
                        <AlertBanner
                            variant="neg"
                            title={`${preview.counts.errors} rows can’t be read`}
                        >
                            {preview.errors
                                .slice(0, 5)
                                .map((e) => `Row ${e.row}: ${e.message}`)
                                .join(' ')}
                        </AlertBanner>
                    )}
                    <TableWrap label="Lines to import">
                        <table className="s3-table iv-table">
                            <thead>
                                <tr>
                                    <th scope="col">Date</th>
                                    <th scope="col">Narration</th>
                                    <th scope="col" className="s3-num">
                                        Amount
                                    </th>
                                    <th scope="col" className="s3-num">
                                        Balance
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {preview.lines.map((l) => (
                                    <tr
                                        key={l.row}
                                        className={l.duplicate ? 't-muted' : ''}
                                    >
                                        <td>{formatDate(l.date)}</td>
                                        <td>
                                            {l.narration}
                                            {l.duplicate && (
                                                <span className="t-caption iv-block">
                                                    Already imported
                                                </span>
                                            )}
                                        </td>
                                        <td
                                            className={`s3-num t-money-sm ${l.amount < 0 ? 't-neg' : 't-pos'}`}
                                        >
                                            {formatInr(l.amount, {
                                                signed: true,
                                            })}
                                        </td>
                                        <td className="s3-num t-money-sm">
                                            {l.balance === null
                                                ? '—'
                                                : formatInr(l.balance)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </TableWrap>
                    {preview.counts.new + preview.counts.duplicates >
                        preview.lines.length && (
                        <p className="t-caption t-muted m-0">
                            Showing the first {preview.lines.length} of{' '}
                            {preview.counts.new + preview.counts.duplicates}.
                        </p>
                    )}
                </section>
            )}
        </>
    );
}
