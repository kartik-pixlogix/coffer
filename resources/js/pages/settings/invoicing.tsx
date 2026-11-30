import { Head, router } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { useEffect, useState } from 'react';
import { SettingsShell } from '@/components/settings/settings-shell';
import { Button } from '@/components/ui/button';
import { PasswordField } from '@/components/ui/password-field';
import { Select } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { TextInput } from '@/components/ui/text-input';
import { Toggle } from '@/components/ui/toggle';
import { update as updateInvoicing } from '@/routes/settings/invoicing';
import type { Option } from '@/types/invoicing';

type Settings = {
    paymentTermsDays: number;
    footer: string | null;
    bankDetails: string | null;
    upiVpa: string | null;
    signatory: string | null;
    remindersEnabled: boolean;
    reminderDays: string;
    receiptsAccountId: number | null;
    razorpayKeyId: string | null;
    razorpaySecretSet: boolean;
    webhookSecretSet: boolean;
    webhookUrl: string | null;
};

type Props = { settings: Settings; accounts: Option[] };

type Form = {
    payment_terms_days: string;
    footer: string;
    bank_details: string;
    upi_vpa: string;
    signatory: string;
    reminders_enabled: boolean;
    reminder_days: string;
    receipts_account_id: string;
    razorpay_key_id: string;
    razorpay_key_secret: string;
    razorpay_webhook_secret: string;
};

const toForm = (s: Settings): Form => ({
    payment_terms_days: String(s.paymentTermsDays),
    footer: s.footer ?? '',
    bank_details: s.bankDetails ?? '',
    upi_vpa: s.upiVpa ?? '',
    signatory: s.signatory ?? '',
    reminders_enabled: s.remindersEnabled,
    reminder_days: s.reminderDays,
    receipts_account_id: s.receiptsAccountId ? String(s.receiptsAccountId) : '',
    razorpay_key_id: s.razorpayKeyId ?? '',
    razorpay_key_secret: '',
    razorpay_webhook_secret: '',
});

/**
 * Settings › Invoicing (D170): default payment terms, what invoices print (bank details, UPI ID
 * for the QR code, footer, signatory), the reminder schedule and Razorpay keys. Secrets are
 * write-only: leave a field blank to keep what's saved.
 */
export default function InvoicingSettings({ settings, accounts }: Props) {
    const [form, setForm] = useState<Form>(() => toForm(settings));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);

    useEffect(() => setForm(toForm(settings)), [settings]);

    const set = <K extends keyof Form>(key: K, value: Form[K]) =>
        setForm((f) => ({ ...f, [key]: value }));
    const save = (extra: Record<string, unknown> = {}) =>
        router.put(
            updateInvoicing().url,
            {
                ...form,
                receipts_account_id: form.receipts_account_id || null,
                ...extra,
            },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onError: setErrors,
                onSuccess: () => setErrors({}),
            },
        );

    return (
        <SettingsShell
            tab="invoicing"
            title="Invoicing"
            crumb="Invoicing"
            actions={
                <Button
                    variant="primary"
                    size="lg"
                    loading={saving}
                    onClick={() => save()}
                    icon={Check}
                >
                    Save changes
                </Button>
            }
        >
            <Head title="Invoicing settings" />
            <form
                className="co-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    save();
                }}
            >
                <section className="cf-card co-card" aria-labelledby="iv-print">
                    <h2 id="iv-print" className="cf-dot-title t-title">
                        On every invoice
                    </h2>
                    <div className="co-grid">
                        <TextInput
                            label="Payment terms (days)"
                            value={form.payment_terms_days}
                            inputMode="numeric"
                            onChange={(e) =>
                                set(
                                    'payment_terms_days',
                                    e.target.value.replace(/\D/g, ''),
                                )
                            }
                            error={errors.payment_terms_days}
                            help="The due date is this many days after the invoice date. Each client can have their own."
                        />
                        <TextInput
                            label="UPI ID"
                            value={form.upi_vpa}
                            maxLength={64}
                            placeholder="vertexlabs@hdfcbank"
                            onChange={(e) =>
                                set('upi_vpa', e.target.value.trim())
                            }
                            error={errors.upi_vpa}
                            help="Prints a QR code for the amount owed."
                        />
                        <TextInput
                            label="Signatory"
                            value={form.signatory}
                            maxLength={120}
                            placeholder="Aarav Mehta, Partner"
                            onChange={(e) => set('signatory', e.target.value)}
                            error={errors.signatory}
                        />
                    </div>
                    <Textarea
                        label="Bank details"
                        value={form.bank_details}
                        limit={500}
                        rows={3}
                        placeholder={
                            'Vertex Labs Pvt Ltd\nHDFC Bank, Baner\nA/c 50200012345678 · IFSC HDFC0001234'
                        }
                        onChange={(e) => set('bank_details', e.target.value)}
                        error={errors.bank_details}
                        help="Printed under “Pay to”. Stored encrypted."
                    />
                    <TextInput
                        label="Footer"
                        value={form.footer}
                        maxLength={300}
                        placeholder="CIN U72900PN2021PTC123456 · hello@vertexlabs.in"
                        onChange={(e) => set('footer', e.target.value)}
                        error={errors.footer}
                    />
                </section>

                <section className="cf-card co-card" aria-labelledby="iv-rem">
                    <h2 id="iv-rem" className="cf-dot-title t-title">
                        Payment reminders
                    </h2>
                    <Toggle
                        checked={form.reminders_enabled}
                        onCheckedChange={(v) => set('reminders_enabled', v)}
                    >
                        Email reminders for unpaid invoices
                    </Toggle>
                    <TextInput
                        label="When"
                        value={form.reminder_days}
                        maxLength={64}
                        onChange={(e) => set('reminder_days', e.target.value)}
                        error={errors.reminder_days}
                        help="Days from the due date, separated by commas: −3 is three days before, 0 the due date, 7 a week late."
                        disabled={!form.reminders_enabled}
                    />
                </section>

                <section className="cf-card co-card" aria-labelledby="iv-rzp">
                    <h2 id="iv-rzp" className="cf-dot-title t-title">
                        Razorpay payment links
                    </h2>
                    <p className="t-body t-muted m-0">
                        With your own Razorpay keys, each invoice can carry a
                        link to pay by UPI, card or netbanking. Paid links are
                        recorded automatically. Start with test keys
                        (rzp_test_…).
                    </p>
                    <div className="co-grid">
                        <TextInput
                            label="Key id"
                            value={form.razorpay_key_id}
                            maxLength={64}
                            className="t-mono"
                            placeholder="rzp_test_…"
                            onChange={(e) =>
                                set('razorpay_key_id', e.target.value.trim())
                            }
                            error={errors.razorpay_key_id}
                        />
                        <PasswordField
                            label="Key secret"
                            value={form.razorpay_key_secret}
                            autoComplete="off"
                            placeholder={
                                settings.razorpaySecretSet
                                    ? 'Saved · leave blank to keep'
                                    : ''
                            }
                            onChange={(e) =>
                                set('razorpay_key_secret', e.target.value)
                            }
                            error={errors.razorpay_key_secret}
                        />
                        <PasswordField
                            label="Webhook secret"
                            value={form.razorpay_webhook_secret}
                            autoComplete="off"
                            placeholder={
                                settings.webhookSecretSet
                                    ? 'Saved · leave blank to keep'
                                    : ''
                            }
                            onChange={(e) =>
                                set('razorpay_webhook_secret', e.target.value)
                            }
                            error={errors.razorpay_webhook_secret}
                        />
                        <Select
                            label="Record payments into"
                            value={form.receipts_account_id}
                            placeholder="The company account"
                            options={accounts}
                            onChange={(e) =>
                                set('receipts_account_id', e.target.value)
                            }
                            error={errors.receipts_account_id}
                        />
                    </div>
                    {settings.webhookUrl ? (
                        <div className="cf-inset">
                            <p className="t-caption t-muted m-0">
                                In the Razorpay dashboard, add a webhook for{' '}
                                <b>payment_link.paid</b> to:
                            </p>
                            <p className="t-body sm-code iv-break m-0">
                                {settings.webhookUrl}
                            </p>
                        </div>
                    ) : (
                        <p className="t-caption t-muted m-0">
                            Save once to get your webhook address.
                        </p>
                    )}
                    {settings.razorpayKeyId && (
                        <div>
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => save({ clear_razorpay: true })}
                            >
                                Remove Razorpay keys
                            </Button>
                        </div>
                    )}
                </section>
            </form>
        </SettingsShell>
    );
}
