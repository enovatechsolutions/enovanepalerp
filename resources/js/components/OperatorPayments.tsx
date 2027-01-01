import { useEffect, useState } from 'react';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { PAYMENT_STATUS, PERIOD_LABELS } from '../lib/plan';
import { useOperatorAction } from '../lib/useOperatorAction';
import { OperatorPayment, Page } from '../types';
import { Pager } from './Pager';
import { RefuseForm } from './RefuseForm';
import { SlipDialog } from './SlipDialog';

export function OperatorPayments() {
    const [payments, setPayments] = useState<Page<OperatorPayment> | null>(null);
    const [pageNumber, setPageNumber] = useState(1);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [open, setOpen] = useState<OperatorPayment | null>(null);

    const load = () =>
        apiRequest<Page<OperatorPayment>>(`/operator/payments?page=${pageNumber}`)
            .then((page) => {
                setPayments(page);
                setLoadError(null);
            })
            .catch((err) => setLoadError(err instanceof ApiError ? err.message : 'The deposit slips could not be loaded.'));

    const { busy, notice, act } = useOperatorAction(() => {
        setOpen(null);
        load();
    });

    useEffect(() => {
        load();
    }, [pageNumber]);

    return (
        <div className="space-y-4">
            {(notice || loadError) && (
                <div role="status" className={`alert alert--${notice?.kind ?? 'bad'}`}>
                    {notice?.text ?? loadError}
                </div>
            )}

            <section className="card card--flush">
                <div className="card__head">
                    <div>
                        <h2>Deposit Slips</h2>
                        <p>Check that the money is in your bank account before you approve a slip.</p>
                    </div>
                </div>
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Company</th>
                                <th>Sent</th>
                                <th>For</th>
                                <th className="r">Amount</th>
                                <th>Status</th>
                                <th className="r">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {payments?.data.length === 0 && (
                                <tr>
                                    <td colSpan={6} className="text-center py-8 muted">
                                        No deposit slips yet.
                                    </td>
                                </tr>
                            )}
                            {payments?.data.map((payment) => (
                                <tr key={payment.id}>
                                    <td className="m-main font-semibold break-words">{payment.company_name}</td>
                                    <td className="m-sub">{new Date(payment.created_at).toLocaleDateString()}</td>
                                    <td className="hide-sm">{PERIOD_LABELS[payment.period]}</td>
                                    <td className="r m-end">{formatMoney(payment.amount)}</td>
                                    <td className="m-tag">
                                        <span className={`pill ${PAYMENT_STATUS[payment.status].pill}`}>
                                            {payment.status === 'waiting' ? 'Waiting for you' : PAYMENT_STATUS[payment.status].label}
                                        </span>
                                    </td>
                                    <td className="r m-act">
                                        <button
                                            type="button"
                                            onClick={() => setOpen(payment)}
                                            className={`btn btn--sm ${payment.status === 'waiting' ? 'btn--primary' : ''}`}
                                        >
                                            {payment.status === 'waiting' ? 'Check Slip' : 'Open Slip'}
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                {payments && <Pager page={payments} onChange={setPageNumber} />}
            </section>

            {open && (
                <SlipDialog
                    path={`/operator/payments/${open.id}/slip`}
                    subtitle={`${open.company_name}: ${formatMoney(open.amount)} for ${PERIOD_LABELS[open.period]}`}
                    onClose={() => setOpen(null)}
                >
                    {open.refusal_reason && <p className="alert alert--warn whitespace-pre-line">{open.refusal_reason}</p>}
                    {open.paid_until && <p className="alert alert--good">Paid until {open.paid_until}</p>}
                    {open.status === 'waiting' && (
                        <>
                            <button
                                type="button"
                                disabled={busy}
                                onClick={() =>
                                    act(
                                        `/operator/payments/${open.id}/approve`,
                                        'POST',
                                        {},
                                        `The payment of ${open.company_name} is approved and its end date has moved.`
                                    )
                                }
                                className="btn btn--primary w-full"
                            >
                                The Money Arrived: Approve
                            </button>
                            <RefuseForm
                                label="Refuse Slip"
                                disabled={busy}
                                onRefuse={(reason) =>
                                    act(
                                        `/operator/payments/${open.id}/refuse`,
                                        'POST',
                                        { reason },
                                        `The slip of ${open.company_name} was refused.`
                                    )
                                }
                            />
                        </>
                    )}
                </SlipDialog>
            )}
        </div>
    );
}
