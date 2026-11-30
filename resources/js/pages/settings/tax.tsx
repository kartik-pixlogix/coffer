import { Head, router } from '@inertiajs/react';
import { Check, FileCheck2, Plus, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { SettingsShell } from '@/components/settings/settings-shell';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DatePicker } from '@/components/ui/date-picker';
import { IconButton } from '@/components/ui/icon-button';
import { Modal } from '@/components/ui/modal';
import { Select } from '@/components/ui/select';
import { TextInput } from '@/components/ui/text-input';
import { formatDate } from '@/lib/format';
import { update as updateTax } from '@/routes/settings/tax';
import {
    destroy as destroyLut,
    store as storeLut,
} from '@/routes/settings/tax/luts';

type Option = { value: string; label: string };

type TaxProfile = {
    gstRegistration: string;
    stateCode: string | null;
    gstin: string | null;
    tan: string | null;
    gstFiledBy: string;
    entityType: string;
};

type Lut = {
    id: number;
    arn: string;
    filedOn: string;
    validFrom: string;
    validTo: string;
    current: boolean;
};

type Props = {
    tax: TaxProfile;
    luts: Lut[];
    options: {
        registrations: Option[];
        states: Option[];
        filedBy: Option[];
        entityTypes: Option[];
    };
    today: string;
};

type Form = {
    gst_registration: string;
    state_code: string;
    gstin: string;
    tan: string;
    gst_filed_by: string;
    entity_type: string;
};

const toForm = (tax: TaxProfile): Form => ({
    gst_registration: tax.gstRegistration,
    state_code: tax.stateCode ?? '',
    gstin: tax.gstin ?? '',
    tan: tax.tan ?? '',
    gst_filed_by: tax.gstFiledBy,
    entity_type: tax.entityType,
});

/**
 * Settings › Tax (D159): the GST registration (type, state, GSTIN), the TAN for TDS and
 * who files the returns. No design board covers it (v2): it follows Settings › Company.
 */
export default function TaxSettings({ tax, luts, options, today }: Props) {
    const [addingLut, setAddingLut] = useState(false);
    const [removingLut, setRemovingLut] = useState<Lut | null>(null);
    const [form, setForm] = useState<Form>(() => toForm(tax));
    const [base, setBase] = useState<Form>(() => toForm(tax));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        setForm(toForm(tax));
        setBase(toForm(tax));
    }, [tax]);

    const dirty = (Object.keys(form) as (keyof Form)[]).some(
        (key) => form[key] !== base[key],
    );
    const registered = form.gst_registration !== 'unregistered';
    const set = (key: keyof Form, value: string) =>
        setForm((f) => ({ ...f, [key]: value }));

    const save = () =>
        router.put(
            updateTax().url,
            {
                ...form,
                state_code: form.state_code === '' ? null : form.state_code,
            },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onError: (e) => setErrors(e),
                onSuccess: () => setErrors({}),
            },
        );

    return (
        <SettingsShell
            tab="tax"
            title="Tax"
            crumb="Tax"
            actions={
                <>
                    {dirty && (
                        <Button variant="ghost" onClick={() => setForm(base)}>
                            Discard
                        </Button>
                    )}
                    <Button
                        variant="primary"
                        size="lg"
                        disabled={!dirty}
                        loading={saving}
                        onClick={save}
                        icon={Check}
                    >
                        Save changes
                    </Button>
                </>
            }
        >
            <Head title="Tax settings" />
            <form
                className="co-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    save();
                }}
            >
                <section className="cf-card co-card" aria-labelledby="gst-h">
                    <h2 id="gst-h" className="cf-dot-title t-title">
                        GST registration
                    </h2>
                    <div className="co-grid">
                        <Select
                            label="Registration"
                            value={form.gst_registration}
                            onChange={(e) =>
                                set('gst_registration', e.target.value)
                            }
                            options={options.registrations}
                            error={errors.gst_registration}
                            help="Composition dealers charge no GST and claim no input credit."
                        />
                        <Select
                            label="State"
                            value={form.state_code}
                            onChange={(e) => set('state_code', e.target.value)}
                            options={options.states}
                            placeholder="Choose a state"
                            error={errors.state_code}
                            help="Decides CGST + SGST or IGST on each bill."
                        />
                        <TextInput
                            label="GSTIN"
                            value={form.gstin}
                            onChange={(e) =>
                                set('gstin', e.target.value.toUpperCase())
                            }
                            maxLength={15}
                            className="t-mono"
                            placeholder={
                                registered ? '27ABCDE1234F1Z5' : 'Optional'
                            }
                            error={errors.gstin}
                            help="15 characters; the first two are the state code."
                        />
                        <Select
                            label="Returns are filed by"
                            value={form.gst_filed_by}
                            onChange={(e) =>
                                set('gst_filed_by', e.target.value)
                            }
                            options={options.filedBy}
                            error={errors.gst_filed_by}
                        />
                    </div>
                </section>

                <section className="cf-card co-card" aria-labelledby="ent-h">
                    <h2 id="ent-h" className="cf-dot-title t-title">
                        Kind of entity
                    </h2>
                    <div className="co-grid">
                        <Select
                            label="The company is a"
                            value={form.entity_type}
                            onChange={(e) => set('entity_type', e.target.value)}
                            options={options.entityTypes}
                            error={errors.entity_type}
                            help="Decides the ROC and income-tax dates on the Compliance calendar."
                        />
                    </div>
                </section>

                <section className="cf-card co-card" aria-labelledby="tds-h">
                    <h2 id="tds-h" className="cf-dot-title t-title">
                        TDS
                    </h2>
                    <div className="co-grid">
                        <TextInput
                            label="TAN"
                            value={form.tan}
                            onChange={(e) =>
                                set('tan', e.target.value.toUpperCase())
                            }
                            maxLength={10}
                            className="t-mono"
                            placeholder="PNEV01234B"
                            error={errors.tan}
                            help="Needed to deposit TDS and file the quarterly returns. Stored encrypted."
                        />
                    </div>
                    <p className="t-caption t-muted m-0">
                        Rates and sections follow the Income-tax Act; have your
                        CA confirm them before you file.
                    </p>
                </section>
            </form>

            <section className="cf-card co-card" aria-labelledby="lut-h">
                <div
                    className="iv-actions"
                    style={{ justifyContent: 'space-between' }}
                >
                    <h2 id="lut-h" className="cf-dot-title t-title">
                        Letter of undertaking (LUT)
                    </h2>
                    <Button
                        variant="secondary"
                        icon={Plus}
                        onClick={() => setAddingLut(true)}
                    >
                        Add LUT
                    </Button>
                </div>
                <p className="t-caption t-muted m-0">
                    With an LUT in force, exports go out without IGST and the
                    invoice quotes its ARN. Without one, exports are charged
                    IGST, which you claim back as a refund. File a new LUT (GST
                    RFD-11) every financial year.
                </p>
                {luts.length === 0 ? (
                    <p className="t-body m-0">No LUT on file.</p>
                ) : (
                    <ul className="iv-list">
                        {luts.map((l) => (
                            <li key={l.id} className="iv-actions">
                                <span>
                                    <strong className="t-mono">{l.arn}</strong>{' '}
                                    · {formatDate(l.validFrom)} to{' '}
                                    {formatDate(l.validTo)}
                                    <span className="t-caption t-muted">
                                        {' '}
                                        · filed {formatDate(l.filedOn)}
                                        {l.current ? ' · in force' : ''}
                                    </span>
                                </span>
                                <IconButton
                                    icon={Trash2}
                                    size="sm"
                                    aria-label={`Remove LUT ${l.arn}`}
                                    onClick={() => setRemovingLut(l)}
                                />
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {addingLut && (
                <LutModal today={today} onClose={() => setAddingLut(false)} />
            )}
            <ConfirmDialog
                open={removingLut !== null}
                onOpenChange={(o) => !o && setRemovingLut(null)}
                title="Remove this LUT?"
                description="Invoices already issued under it keep its ARN. New exports in its period will be charged IGST unless another LUT covers them."
                icon={Trash2}
                confirmLabel="Remove"
                onConfirm={() => {
                    if (removingLut) {
                        router.delete(destroyLut(removingLut.id).url, {
                            preserveScroll: true,
                        });
                    }

                    setRemovingLut(null);
                }}
            />
        </SettingsShell>
    );
}

/** The financial year a date falls in, April to March: [start, end]. */
const fyOf = (date: string): [string, string] => {
    const [y, m] = date.split('-').map(Number);
    const start = m >= 4 ? y : y - 1;

    return [`${start}-04-01`, `${start + 1}-03-31`];
};

function LutModal({ today, onClose }: { today: string; onClose: () => void }) {
    const [fyStart, fyEnd] = fyOf(today);
    const [arn, setArn] = useState('');
    const [filedOn, setFiledOn] = useState(today);
    const [from, setFrom] = useState(fyStart);
    const [to, setTo] = useState(fyEnd);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    const save = () =>
        router.post(
            storeLut().url,
            { arn, filed_on: filedOn, valid_from: from, valid_to: to },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: onClose,
                onError: setErrors,
            },
        );

    return (
        <Modal
            open
            onOpenChange={(o) => !o && onClose()}
            title="Add an LUT"
            subtitle="From the acknowledgement of your GST RFD-11"
            icon={FileCheck2}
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
                label="ARN"
                value={arn}
                maxLength={32}
                className="t-mono"
                placeholder="AD270426000123X"
                onChange={(e) => setArn(e.target.value.toUpperCase())}
                error={errors.arn}
            />
            <DatePicker
                label="Filed on"
                value={filedOn}
                onValueChange={(d) => d && setFiledOn(d)}
                error={errors.filed_on}
            />
            <div className="wiz-grid-2">
                <DatePicker
                    label="Valid from"
                    value={from}
                    onValueChange={(d) => d && setFrom(d)}
                    error={errors.valid_from}
                />
                <DatePicker
                    label="Valid to"
                    value={to}
                    onValueChange={(d) => d && setTo(d)}
                    error={errors.valid_to}
                />
            </div>
        </Modal>
    );
}
