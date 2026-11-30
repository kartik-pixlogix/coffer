import { Head } from '@inertiajs/react';
import { Copy, Download, FileArchive, Share2 } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/shell/page-header';
import { Button } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Select } from '@/components/ui/select';
import { TextInput } from '@/components/ui/text-input';
import {
    download as downloadExport,
    pack as yearEndPack,
} from '@/routes/exports';

type Option = { value: string; label: string };

type Props = {
    years: Option[];
    currentYearId: number;
    defaults: { from: string; to: string };
    today: string;
    referral: { url: string; clients: number; discountPct: number } | null;
};

const FORMATS = [
    {
        key: 'tally',
        title: 'Tally',
        body: 'Ledgers and vouchers in Tally’s XML import format (TallyPrime and Tally.ERP 9).',
    },
    {
        key: 'zoho',
        title: 'Zoho Books',
        body: 'Manual journals as CSV, one row per line, grouped by voucher number.',
    },
    {
        key: 'journal',
        title: 'Journal (CSV)',
        body: 'Every voucher, one row per line, for Excel or any other software.',
    },
    {
        key: 'ledgers',
        title: 'Ledgers (Excel)',
        body: 'Every account with its opening, each line and the running balance.',
    },
] as const;

/**
 * Exports for the accountant (D182–D184): the books for Tally or Zoho Books for any dates, the
 * year-end pack as one ZIP, and, for an accountant, their referral link.
 */
export default function Exports({
    years,
    currentYearId,
    defaults,
    today,
    referral,
}: Props) {
    const [from, setFrom] = useState(defaults.from);
    const [to, setTo] = useState(defaults.to);
    const [year, setYear] = useState(String(currentYearId));
    const [copied, setCopied] = useState(false);

    return (
        <>
            <Head title="Exports" />
            <PageHeader
                kicker="Statements"
                title="Exports"
                crumbs={[{ title: 'Statements' }, { title: 'Exports' }]}
            />

            <section className="cf-card iv-card" aria-labelledby="ex-books">
                <h2 id="ex-books" className="cf-dot-title t-title">
                    Books for your accountant’s software
                </h2>
                <div className="iv-grid iv-grid--2">
                    <DatePicker
                        label="From"
                        value={from}
                        max={today}
                        onValueChange={(d) => d && setFrom(d)}
                    />
                    <DatePicker
                        label="To"
                        value={to}
                        max={today}
                        onValueChange={(d) => d && setTo(d)}
                    />
                </div>
                <div className="iv-kpis">
                    {FORMATS.map((f) => (
                        <div key={f.key} className="cf-inset">
                            <p className="t-body m-0">
                                <strong>{f.title}</strong>
                            </p>
                            <p className="t-caption t-muted m-0">{f.body}</p>
                            <a
                                className="cf-btn cf-btn--secondary cf-btn--sm"
                                href={
                                    downloadExport(f.key, {
                                        query: { from, to },
                                    }).url
                                }
                            >
                                <Download
                                    size={16}
                                    strokeWidth={1.5}
                                    aria-hidden="true"
                                />
                                Download
                            </a>
                        </div>
                    ))}
                </div>
                <p className="t-caption t-muted m-0">
                    Have your accountant check one month in their software
                    first. Each export is recorded in the audit trail.
                </p>
            </section>

            <section className="cf-card iv-card" aria-labelledby="ex-pack">
                <h2 id="ex-pack" className="cf-dot-title t-title">
                    Year-end pack
                </h2>
                <p className="t-caption t-muted m-0">
                    One ZIP: trial balance, Schedule III balance sheet, profit
                    and loss, every ledger, the journal, GST and TDS by month,
                    the audit trail and the Tally file.
                </p>
                <div
                    className="iv-actions"
                    style={{ justifyContent: 'flex-start' }}
                >
                    <Select
                        aria-label="Financial year"
                        value={year}
                        options={years}
                        onChange={(e) => setYear(e.target.value)}
                    />
                    <a
                        className="cf-btn cf-btn--primary"
                        href={yearEndPack(Number(year)).url}
                    >
                        <FileArchive
                            size={18}
                            strokeWidth={1.5}
                            aria-hidden="true"
                        />
                        Download pack
                    </a>
                </div>
            </section>

            {referral && (
                <section className="cf-card iv-card" aria-labelledby="ex-ref">
                    <h2 id="ex-ref" className="cf-dot-title t-title">
                        Refer a client
                    </h2>
                    <p className="t-caption t-muted m-0">
                        Clients who sign up through your link get{' '}
                        {referral.discountPct}% off their first plan.{' '}
                        {referral.clients > 0
                            ? `${referral.clients} ${referral.clients === 1 ? 'workspace has' : 'workspaces have'} joined through it.`
                            : ''}
                    </p>
                    <div
                        className="iv-actions"
                        style={{ justifyContent: 'flex-start' }}
                    >
                        <TextInput
                            aria-label="Your referral link"
                            value={referral.url}
                            readOnly
                            className="t-mono"
                        />
                        <Button
                            variant="secondary"
                            icon={copied ? Share2 : Copy}
                            onClick={() => {
                                void navigator.clipboard
                                    ?.writeText(referral.url)
                                    .then(() => setCopied(true));
                            }}
                        >
                            {copied ? 'Copied' : 'Copy link'}
                        </Button>
                    </div>
                </section>
            )}
        </>
    );
}
