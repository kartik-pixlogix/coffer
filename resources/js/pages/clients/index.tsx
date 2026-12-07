import { Head, Link, router } from '@inertiajs/react';
import {
    Archive,
    ArchiveRestore,
    Check,
    Ellipsis,
    FilePlus,
    Pencil,
    Plus,
    Users,
} from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/shell/page-header';
import { Button } from '@/components/ui/button';
import { DataTable } from '@/components/ui/data-table';
import type { DataTableColumn } from '@/components/ui/data-table';
import { DropdownMenu } from '@/components/ui/dropdown-menu';
import { IconButton } from '@/components/ui/icon-button';
import { Modal } from '@/components/ui/modal';
import { Select } from '@/components/ui/select';
import { LinkTab, LinkTabs } from '@/components/ui/tabs';
import { Textarea } from '@/components/ui/textarea';
import { TextInput } from '@/components/ui/text-input';
import { CURRENCY_SYMBOLS, formatInr } from '@/lib/format';
import {
    destroy as destroyClient,
    index as clientsIndex,
    store as storeClient,
    update as updateClient,
} from '@/routes/clients';
import {
    create as createInvoice,
    index as invoicesIndex,
} from '@/routes/invoices';
import type { ClientKind, ClientRow, Option } from '@/types/invoicing';

type Props = {
    clients: ClientRow[];
    archived: boolean;
    archivedCount: number;
    states: Option[];
    abilities: { manage: boolean };
};

/**
 * Clients (D165): who the company invoices, with each one's GSTIN or state (which decides
 * CGST + SGST or IGST) and what they owe. A client with invoices is archived, not deleted.
 */
export default function Clients({
    clients,
    archived,
    archivedCount,
    states,
    abilities: can,
}: Props) {
    const [editing, setEditing] = useState<ClientRow | 'new' | null>(null);

    const columns: DataTableColumn<ClientRow>[] = [
        {
            key: 'name',
            header: 'Client',
            width: 'minmax(240px,2fr)',
            cell: (c) => (
                <span className="cf-stack">
                    <span className="t-label-strong">{c.name}</span>
                    {c.legalName && c.legalName !== c.name && (
                        <span className="t-caption t-muted">{c.legalName}</span>
                    )}
                </span>
            ),
        },
        {
            key: 'gst',
            header: 'GST',
            width: 'minmax(200px,1.4fr)',
            cell: (c) => (
                <span className="cf-stack">
                    <span className={c.gstin ? 'sm-code' : 't-body'}>
                        {c.gstin ?? c.kindLabel}
                    </span>
                    <span className="t-caption t-muted">
                        {c.kind === 'foreign' ? c.country : c.stateName}
                    </span>
                </span>
            ),
        },
        {
            key: 'contact',
            header: 'Billing contact',
            width: 'minmax(200px,1.4fr)',
            cell: (c) => (
                <span className="cf-stack">
                    <span className="t-body">{c.contactName ?? '—'}</span>
                    <span className="t-caption t-muted">
                        {c.email ?? 'No email'}
                    </span>
                </span>
            ),
        },
        {
            key: 'owed',
            header: 'Owes',
            width: '130px',
            numeric: true,
            className: (c) =>
                c.outstandingPaise > 0 ? 'font-medium' : 't-muted',
            cell: (c) => formatInr(c.outstandingPaise),
        },
    ];

    return (
        <>
            <Head title="Clients" />
            <PageHeader
                kicker="Invoicing"
                title="Clients"
                crumbs={[
                    { title: 'Invoices', href: invoicesIndex().url },
                    { title: 'Clients' },
                ]}
                actions={
                    can.manage && (
                        <Button
                            variant="primary"
                            size="lg"
                            disc={Plus}
                            onClick={() => setEditing('new')}
                        >
                            Add client
                        </Button>
                    )
                }
            />
            <section
                className="cf-card flex min-w-0 flex-col gap-3"
                aria-label="Clients"
            >
                <LinkTabs aria-label="Clients">
                    <LinkTab href={clientsIndex().url} current={!archived}>
                        Active
                    </LinkTab>
                    <LinkTab
                        href={clientsIndex({ query: { archived: 1 } }).url}
                        current={archived}
                        count={archivedCount}
                    >
                        Archived
                    </LinkTab>
                </LinkTabs>
                <DataTable
                    aria-label="Clients"
                    rows={clients}
                    columns={columns}
                    getRowId={(c) => String(c.id)}
                    minWidth={820}
                    actionsWidth="80px"
                    rowActions={
                        can.manage
                            ? (c) => (
                                  <span className="cf-rowacts">
                                      <DropdownMenu
                                          aria-label={`Actions for ${c.name}`}
                                          align="end"
                                          trigger={
                                              <IconButton
                                                  icon={Ellipsis}
                                                  size="sm"
                                                  aria-label={`More actions for ${c.name}`}
                                              />
                                          }
                                          entries={[
                                              {
                                                  label: 'Edit',
                                                  icon: Pencil,
                                                  onSelect: () => setEditing(c),
                                              },
                                              ...(!c.archived
                                                  ? [
                                                        {
                                                            label: 'New invoice',
                                                            icon: FilePlus,
                                                            onSelect: () =>
                                                                router.visit(
                                                                    createInvoice(
                                                                        {
                                                                            query: {
                                                                                client: c.id,
                                                                            },
                                                                        },
                                                                    ).url,
                                                                ),
                                                        },
                                                    ]
                                                  : []),
                                              c.archived
                                                  ? {
                                                        label: 'Restore',
                                                        icon: ArchiveRestore,
                                                        onSelect: () =>
                                                            router.delete(
                                                                destroyClient(
                                                                    c.id,
                                                                ).url,
                                                                {
                                                                    data: {
                                                                        restore: 1,
                                                                    },
                                                                    preserveScroll: true,
                                                                },
                                                            ),
                                                    }
                                                  : {
                                                        label: 'Archive',
                                                        icon: Archive,
                                                        onSelect: () =>
                                                            router.delete(
                                                                destroyClient(
                                                                    c.id,
                                                                ).url,
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            ),
                                                    },
                                          ]}
                                      />
                                  </span>
                              )
                            : undefined
                    }
                    empty={{
                        title: archived
                            ? 'No archived clients'
                            : 'No clients yet',
                        icon: Users,
                        action:
                            can.manage && !archived ? (
                                <Button
                                    variant="secondary"
                                    size="sm"
                                    icon={Plus}
                                    onClick={() => setEditing('new')}
                                >
                                    Add client
                                </Button>
                            ) : undefined,
                    }}
                />
                {!archived && clients.length > 0 && (
                    <p className="t-caption t-muted m-0">
                        <Link className="cf-link" href={invoicesIndex().url}>
                            Back to invoices
                        </Link>
                    </p>
                )}
            </section>
            {editing !== null && (
                <ClientModal
                    client={editing === 'new' ? null : editing}
                    states={states}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}

function ClientModal({
    client,
    states,
    onClose,
}: {
    client: ClientRow | null;
    states: Option[];
    onClose: () => void;
}) {
    const [kind, setKind] = useState<ClientKind>(client?.kind ?? 'registered');
    const [form, setForm] = useState({
        name: client?.name ?? '',
        legal_name: client?.legalName ?? '',
        gstin: client?.gstin ?? '',
        state_code: client?.stateCode ?? '',
        country: client?.kind === 'foreign' ? (client.country ?? '') : '',
        currency: client?.currency ?? 'INR',
        billing_address: client?.billingAddress ?? '',
        contact_name: client?.contactName ?? '',
        email: client?.email ?? '',
        cc_emails: client?.ccEmails ?? '',
        phone: client?.phone ?? '',
        payment_terms_days:
            client?.paymentTermsDays != null
                ? String(client.paymentTermsDays)
                : '',
        notes: client?.notes ?? '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const set = (key: keyof typeof form) => (value: string) =>
        setForm((f) => ({ ...f, [key]: value }));

    const save = () => {
        const payload = { ...form, kind };
        const visit = {
            preserveScroll: true,
            onStart: () => setSaving(true),
            onFinish: () => setSaving(false),
            onSuccess: onClose,
            onError: setErrors,
        };

        if (client) {
            router.put(updateClient(client.id).url, payload, visit);
        } else {
            router.post(storeClient().url, payload, visit);
        }
    };

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title={client ? `Edit ${client.name}` : 'Add client'}
            subtitle="Their GSTIN or state decides CGST + SGST or IGST on each invoice."
            icon={Users}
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
                        {client ? 'Save' : 'Add client'}
                    </Button>
                </>
            }
        >
            <div className="wiz-grid-2">
                <TextInput
                    label="Name"
                    value={form.name}
                    maxLength={160}
                    onChange={(e) => set('name')(e.target.value)}
                    error={errors.name}
                />
                <TextInput
                    label="Legal name"
                    value={form.legal_name}
                    maxLength={160}
                    placeholder="As registered, if different"
                    onChange={(e) => set('legal_name')(e.target.value)}
                    error={errors.legal_name}
                />
            </div>
            <Select
                label="GST"
                value={kind}
                options={[
                    { value: 'registered', label: 'GST registered (B2B)' },
                    {
                        value: 'unregistered',
                        label: 'Not registered, in India',
                    },
                    { value: 'foreign', label: 'Outside India (export)' },
                ]}
                onChange={(e) => setKind(e.target.value as ClientKind)}
                error={errors.kind}
            />
            {kind === 'registered' && (
                <TextInput
                    label="GSTIN"
                    value={form.gstin}
                    maxLength={15}
                    placeholder="27ABCDE1234F1Z5"
                    onChange={(e) => set('gstin')(e.target.value.toUpperCase())}
                    error={errors.gstin}
                    help="The first two digits are their state."
                />
            )}
            {kind === 'unregistered' && (
                <Select
                    label="State"
                    value={form.state_code}
                    placeholder="Pick a state"
                    options={states}
                    onChange={(e) => set('state_code')(e.target.value)}
                    error={errors.state_code}
                />
            )}
            {kind === 'foreign' && (
                <div className="wiz-grid-2">
                    <TextInput
                        label="Country"
                        value={form.country}
                        maxLength={64}
                        onChange={(e) => set('country')(e.target.value)}
                        error={errors.country}
                    />
                    <Select
                        label="Billed in"
                        value={form.currency}
                        options={Object.keys(CURRENCY_SYMBOLS).map((c) => ({
                            value: c,
                            label: c,
                        }))}
                        onChange={(e) => set('currency')(e.target.value)}
                        error={errors.currency}
                        help="New invoices and quotes use it."
                    />
                </div>
            )}
            <Textarea
                label="Billing address"
                value={form.billing_address}
                limit={500}
                rows={3}
                onChange={(e) => set('billing_address')(e.target.value)}
                error={errors.billing_address}
            />
            <div className="wiz-grid-2">
                <TextInput
                    label="Contact name"
                    value={form.contact_name}
                    maxLength={120}
                    onChange={(e) => set('contact_name')(e.target.value)}
                    error={errors.contact_name}
                />
                <TextInput
                    label="Phone"
                    value={form.phone}
                    maxLength={20}
                    inputMode="tel"
                    onChange={(e) => set('phone')(e.target.value)}
                    error={errors.phone}
                />
            </div>
            <TextInput
                label="Billing email"
                type="email"
                value={form.email}
                maxLength={160}
                onChange={(e) => set('email')(e.target.value)}
                error={errors.email}
                help="Invoices and reminders go here."
            />
            <TextInput
                label="Copy to"
                value={form.cc_emails}
                maxLength={500}
                placeholder="finance@client.com, cfo@client.com"
                onChange={(e) => set('cc_emails')(e.target.value)}
                error={errors.cc_emails}
            />
            <div className="wiz-grid-2">
                <TextInput
                    label="Payment terms (days)"
                    value={form.payment_terms_days}
                    inputMode="numeric"
                    placeholder="Company default"
                    onChange={(e) =>
                        set('payment_terms_days')(
                            e.target.value.replace(/\D/g, ''),
                        )
                    }
                    error={errors.payment_terms_days}
                />
            </div>
            <Textarea
                label="Notes"
                value={form.notes}
                limit={1000}
                rows={2}
                onChange={(e) => set('notes')(e.target.value)}
                error={errors.notes}
                help="Only your team sees these."
            />
        </Modal>
    );
}
