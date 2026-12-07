import { Head, router } from '@inertiajs/react';
import { CalendarCheck, Check, FileText, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/shell/page-header';
import { Button } from '@/components/ui/button';
import { Modal } from '@/components/ui/modal';
import { Select } from '@/components/ui/select';
import { StatusPill } from '@/components/ui/status-pill';
import { TableWrap } from '@/components/ui/table-wrap';
import { TextInput } from '@/components/ui/text-input';
import { formatDate } from '@/lib/format';
import { done as markDone, undo as markUndone } from '@/routes/compliance';
import { statement as partnerStatement } from '@/routes/partners';

type Item = {
    id: number;
    title: string;
    authority: string;
    period: string;
    dueOn: string;
    daysLeft: number;
    doneAt: string | null;
    doneBy: string | null;
    note: string | null;
};

type Option = { value: string; label: string };

type Props = {
    overdue: Item[];
    upcoming: Item[];
    done: Item[];
    entityType: string;
    partners: Option[];
    lastMonth: string;
    abilities: { manage: boolean };
};

const when = (i: Item) =>
    i.daysLeft < 0
        ? `${-i.daysLeft} ${i.daysLeft === -1 ? 'day' : 'days'} overdue`
        : i.daysLeft === 0
          ? 'Due today'
          : i.daysLeft === 1
            ? 'Due tomorrow'
            : `In ${i.daysLeft} days`;

/**
 * Compliance (D185–D187): what the company files and pays and when, from its GST registration,
 * TAN and kind of entity; each item marked done with a note. Partner statements for any month.
 */
export default function Compliance({
    overdue,
    upcoming,
    done,
    entityType,
    partners,
    lastMonth,
    abilities: can,
}: Props) {
    const [marking, setMarking] = useState<Item | null>(null);
    const [partner, setPartner] = useState(partners[0]?.value ?? '');
    const [month, setMonth] = useState(lastMonth);

    const table = (rows: Item[], label: string, isDone = false) => (
        <TableWrap label={label}>
            <table className="s3-table iv-table">
                <thead>
                    <tr>
                        <th scope="col">Due</th>
                        <th scope="col">Filing or payment</th>
                        <th scope="col">Period</th>
                        <th scope="col">{isDone ? 'Done' : 'Status'}</th>
                        <th scope="col">
                            <span className="cf-sr">Actions</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((i) => (
                        <tr key={i.id}>
                            <td>{formatDate(i.dueOn)}</td>
                            <td>
                                {i.title}
                                <span className="t-caption t-muted iv-block">
                                    {i.authority}
                                </span>
                            </td>
                            <td>{i.period}</td>
                            <td>
                                {isDone ? (
                                    <>
                                        <StatusPill tone="pos">Done</StatusPill>
                                        <span className="t-caption t-muted iv-block">
                                            {i.doneBy ?? ''}
                                            {i.doneAt
                                                ? ` · ${formatDate(i.doneAt.slice(0, 10))}`
                                                : ''}
                                            {i.note ? ` · ${i.note}` : ''}
                                        </span>
                                    </>
                                ) : (
                                    <StatusPill
                                        tone={
                                            i.daysLeft < 0
                                                ? 'neg'
                                                : i.daysLeft <= 7
                                                  ? 'warn'
                                                  : 'neutral'
                                        }
                                    >
                                        {when(i)}
                                    </StatusPill>
                                )}
                            </td>
                            <td className="iv-actions">
                                {can.manage &&
                                    (isDone ? (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            icon={Undo2}
                                            onClick={() =>
                                                router.post(
                                                    markUndone(i.id).url,
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            Not done
                                        </Button>
                                    ) : (
                                        <Button
                                            variant="secondary"
                                            size="sm"
                                            icon={Check}
                                            onClick={() => setMarking(i)}
                                        >
                                            Mark done
                                        </Button>
                                    ))}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </TableWrap>
    );

    return (
        <>
            <Head title="Compliance" />
            <PageHeader
                kicker="Statements"
                title="Compliance"
                crumbs={[{ title: 'Statements' }, { title: 'Compliance' }]}
            />

            <p className="t-caption t-muted m-0">
                From the GST registration, TAN and kind of entity ({entityType})
                in Settings › Tax. Statutory dates for FY 2026-27; extensions
                the government announces aren’t included, so check with your CA.
                Reminders go 7 days before, the day before, on the day and the
                day after.
            </p>

            {overdue.length > 0 && (
                <section className="cf-card iv-card" aria-labelledby="cp-od">
                    <h2 id="cp-od" className="cf-dot-title t-title">
                        Overdue
                    </h2>
                    {table(overdue, 'Overdue')}
                </section>
            )}

            <section className="cf-card iv-card" aria-labelledby="cp-up">
                <h2 id="cp-up" className="cf-dot-title t-title">
                    Coming up
                </h2>
                {upcoming.length === 0 ? (
                    <p className="t-body t-muted m-0">
                        Nothing due in the next six months.
                    </p>
                ) : (
                    table(upcoming, 'Coming up')
                )}
            </section>

            {done.length > 0 && (
                <section className="cf-card iv-card" aria-labelledby="cp-dn">
                    <h2 id="cp-dn" className="cf-dot-title t-title">
                        Done
                    </h2>
                    {table(done, 'Done', true)}
                </section>
            )}

            {partners.length > 0 && (
                <section className="cf-card iv-card" aria-labelledby="cp-ps">
                    <h2 id="cp-ps" className="cf-dot-title t-title">
                        Partner statements
                    </h2>
                    <p className="t-caption t-muted m-0">
                        Capital, drawings, loans, share of profit and settlement
                        position at a month’s end. Each partner with an email
                        gets last month’s on the 1st.
                    </p>
                    <div
                        className="iv-actions"
                        style={{ justifyContent: 'flex-start' }}
                    >
                        <Select
                            aria-label="Partner"
                            value={partner}
                            options={partners}
                            onChange={(e) => setPartner(e.target.value)}
                        />
                        <TextInput
                            aria-label="Month"
                            type="month"
                            value={month}
                            max={lastMonth}
                            onChange={(e) => setMonth(e.target.value)}
                        />
                        <a
                            className="cf-btn cf-btn--secondary"
                            href={
                                partnerStatement(Number(partner), {
                                    query: { month },
                                }).url
                            }
                            target="_blank"
                            rel="noopener"
                        >
                            <FileText
                                size={18}
                                strokeWidth={1.5}
                                aria-hidden="true"
                            />
                            Statement PDF
                        </a>
                    </div>
                </section>
            )}

            {marking && (
                <DoneModal item={marking} onClose={() => setMarking(null)} />
            )}
        </>
    );
}

function DoneModal({ item, onClose }: { item: Item; onClose: () => void }) {
    const [note, setNote] = useState('');
    const [saving, setSaving] = useState(false);

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title="Mark done"
            subtitle={`${item.title} · ${item.period}`}
            icon={CalendarCheck}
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
                                markDone(item.id).url,
                                { note: note.trim() || null },
                                {
                                    preserveScroll: true,
                                    onStart: () => setSaving(true),
                                    onFinish: () => setSaving(false),
                                    onSuccess: onClose,
                                },
                            )
                        }
                    >
                        Mark done
                    </Button>
                </>
            }
        >
            <TextInput
                label="Note"
                value={note}
                maxLength={200}
                placeholder="ARN, challan number or who filed it"
                onChange={(e) => setNote(e.target.value)}
                help="Optional"
            />
        </Modal>
    );
}
