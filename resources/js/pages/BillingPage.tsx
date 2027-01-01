import React, { useEffect, useRef, useState } from 'react';
import { Navigate } from 'react-router-dom';
import { PageHeader } from '../components/PageHeader';
import { PrivateFile } from '../components/PrivateFile';
import { SlipDialog } from '../components/SlipDialog';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { bothCalendars, PAYMENT_STATUS, PERIOD_LABELS, whenItEnds } from '../lib/plan';
import { CloudSettings, CompanyPlan, PlanPayment, PlanPeriod } from '../types';

interface Billing {
    plan: CompanyPlan;
    settings: CloudSettings;
    payments: PlanPayment[];
}

const BANK_FIELDS = [
    { key: 'bank_name', label: 'Bank' },
    { key: 'bank_branch', label: 'Branch' },
    { key: 'account_name', label: 'Account name' },
    { key: 'account_number', label: 'Account number' },
] as const;

export function BillingPage() {
    const { company, isAdmin } = useAuth();
    const [billing, setBilling] = useState<Billing | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [period, setPeriod] = useState<PlanPeriod | null>(null);
    const [slip, setSlip] = useState<File | null>(null);
    const [openSlip, setOpenSlip] = useState<PlanPayment | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [sending, setSending] = useState(false);
    const fileRef = useRef<HTMLInputElement>(null);

    const load = () =>
        apiRequest<{ data: Billing }>('/billing')
            .then((res) => setBilling(res.data))
            .catch((err) => setLoadError(err instanceof ApiError ? err.message : 'Billing could not be loaded.'));

    useEffect(() => {
        load();
    }, []);

    if (!isAdmin || !company?.plan) {
        return <Navigate to="/" replace />;
    }

    const header = <PageHeader title="Billing" subtitle={`The plan of ${company.company_name}, and how to pay for it.`} />;

    if (!billing) {
        return (
            <div className="space-y-6">
                {header}
                <div role="status" className={loadError ? 'alert alert--bad' : 'card text-sm'}>
                    {loadError ?? 'Loading…'}
                </div>
            </div>
        );
    }

    const { plan, settings, payments } = billing;
    const offers = (
        [
            { period: 'monthly', price: settings.monthly_price },
            { period: 'yearly', price: settings.yearly_price },
        ] as const
    ).filter((offer) => offer.price !== null);
    const chosenPeriod = period ?? offers[0]?.period;
    const isBeingChecked = payments.some((payment) => payment.status === 'waiting');
    const bankDetails = BANK_FIELDS.filter((field) => settings[field.key]);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!slip || !chosenPeriod) return;

        setMessage(null);
        setError(null);
        setSending(true);
        const form = new FormData();
        form.append('period', chosenPeriod);
        form.append('slip', slip);
        try {
            await apiRequest('/billing/payments', { method: 'POST', body: form });
            setMessage('Your deposit slip was sent. You get an email when it is checked.');
            setSlip(null);
            await load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'The slip could not be sent. Check your connection and try again.');
        } finally {
            setSending(false);
            if (fileRef.current) fileRef.current.value = '';
        }
    };

    return (
        <div className="max-w-4xl space-y-6">
            {header}

            <section className="card flex flex-wrap items-center justify-between gap-3">
                <div>
                    <div className="section-label">{plan.state === 'ended' ? 'Ended on' : 'Open until'}</div>
                    <div className="text-lg font-semibold mt-1" style={{ color: 'var(--ink)' }}>
                        {plan.ends_on ? bothCalendars(plan.ends_on) : 'No end date'}
                    </div>
                    {plan.state === 'open' && plan.days_left !== null && (
                        <p className="text-sm" style={{ color: 'var(--muted)' }}>
                            Ends {whenItEnds(plan.days_left)}. Time you pay for now is added after that day.
                        </p>
                    )}
                </div>
                <span className={`pill ${plan.state === 'ended' ? 'pill--bad' : 'pill--good'}`}>
                    {plan.state === 'ended' ? 'Ended' : 'Active'}
                </span>
            </section>

            {message && (
                <div role="status" className="alert alert--good">
                    {message}
                </div>
            )}

            {plan.ends_on && (
                <section className="card space-y-5">
                    <div className="chead mb-0">
                        <h2>Pay by Bank Transfer</h2>
                        <p>Transfer the price, then upload the deposit slip or a screenshot of the payment.</p>
                    </div>

                    {offers.length === 0 ? (
                        <div className="alert alert--info">
                            The prices are not entered yet.{settings.contact_email && ` Write to ${settings.contact_email}.`}
                        </div>
                    ) : (
                        <>
                            <div className="flex flex-wrap gap-6">
                                <dl className="flex-1 min-w-[220px] space-y-2 text-sm">
                                    {bankDetails.map((field) => (
                                        <div key={field.key}>
                                            <dt style={{ color: 'var(--muted)' }}>{field.label}</dt>
                                            <dd className="font-semibold break-words" style={{ color: 'var(--ink)' }}>
                                                {settings[field.key]}
                                            </dd>
                                        </div>
                                    ))}
                                </dl>
                                {settings.has_qr && (
                                    <PrivateFile path="/billing/qr" title="QR code for the payment" className="w-56 bg-white p-2" />
                                )}
                            </div>

                            {isBeingChecked ? (
                                <div role="status" className="alert alert--info">
                                    Your last deposit slip is being checked. You can send another one after that.
                                </div>
                            ) : (
                                <form onSubmit={handleSubmit} className="space-y-4 pt-4 border-t" style={{ borderColor: 'var(--line)' }}>
                                    <fieldset className="space-y-2">
                                        <legend className="field-label">You paid for</legend>
                                        {offers.map((offer) => (
                                            <label key={offer.period} className="flex items-center gap-2 text-sm cursor-pointer">
                                                <input
                                                    type="radio"
                                                    name="period"
                                                    checked={chosenPeriod === offer.period}
                                                    onChange={() => setPeriod(offer.period)}
                                                />
                                                {PERIOD_LABELS[offer.period]}: <strong>{formatMoney(offer.price)}</strong>
                                            </label>
                                        ))}
                                    </fieldset>
                                    <div>
                                        <label className="field-label" htmlFor="billing-slip">
                                            Deposit Slip (PDF or picture, up to 10 MB) *
                                        </label>
                                        <input
                                            ref={fileRef}
                                            id="billing-slip"
                                            type="file"
                                            required
                                            accept=".pdf,.jpg,.jpeg,.png,.webp"
                                            onChange={(e) => setSlip(e.target.files?.[0] ?? null)}
                                            className="input text-xs w-full pt-2"
                                        />
                                    </div>
                                    {error && (
                                        <div role="alert" className="alert alert--bad">
                                            {error}
                                        </div>
                                    )}
                                    <button type="submit" disabled={sending} className="btn btn--primary">
                                        {sending ? 'Sending…' : 'Send Deposit Slip'}
                                    </button>
                                </form>
                            )}
                        </>
                    )}
                </section>
            )}

            <section className="card card--flush">
                <div className="card__head">
                    <h2>Your Deposit Slips</h2>
                </div>
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Sent</th>
                                <th>For</th>
                                <th className="r">Amount</th>
                                <th>Status</th>
                                <th>Result</th>
                                <th>Slip</th>
                            </tr>
                        </thead>
                        <tbody>
                            {payments.length === 0 && (
                                <tr>
                                    <td colSpan={6} className="text-center py-8 muted">
                                        No deposit slips yet.
                                    </td>
                                </tr>
                            )}
                            {payments.map((payment) => (
                                <tr key={payment.id}>
                                    <td className="m-main">{new Date(payment.created_at).toLocaleDateString()}</td>
                                    <td className="m-sub">{PERIOD_LABELS[payment.period]}</td>
                                    <td className="r m-end">{formatMoney(payment.amount)}</td>
                                    <td className="m-tag">
                                        <span className={`pill ${PAYMENT_STATUS[payment.status].pill}`}>
                                            {PAYMENT_STATUS[payment.status].label}
                                        </span>
                                    </td>
                                    <td className="muted m-act whitespace-pre-line">
                                        {payment.refusal_reason ?? (payment.paid_until ? `Paid until ${payment.paid_until}` : '')}
                                    </td>
                                    <td className="m-act">
                                        <button type="button" onClick={() => setOpenSlip(payment)} className="btn btn--sm">
                                            Open
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>

            {openSlip && (
                <SlipDialog
                    path={`/billing/payments/${openSlip.id}/slip`}
                    subtitle={`${formatMoney(openSlip.amount)} for ${PERIOD_LABELS[openSlip.period]}`}
                    onClose={() => setOpenSlip(null)}
                />
            )}
        </div>
    );
}
