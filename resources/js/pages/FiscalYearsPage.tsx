import React, { useEffect, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { FiscalPeriod, FiscalYear } from '../types';

export function FiscalYearsPage() {
    const { hasPermission, refreshSession } = useAuth();
    const canManage = hasPermission('fiscal_years.manage');
    const [years, setYears] = useState<FiscalYear[]>([]);
    const [startBsYear, setStartBsYear] = useState('2084');
    const [error, setError] = useState<string | null>(null);

    const load = () => {
        apiRequest<{ data: FiscalYear[] }>('/fiscal-years').then((res) => setYears(res.data));
    };

    useEffect(() => {
        load();
    }, []);

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/fiscal-years', {
                method: 'POST',
                body: JSON.stringify({ start_bs_year: Number(startBsYear), activate: false }),
            });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create fiscal year');
        }
    };

    const activateYear = async (id: number) => {
        await apiRequest(`/fiscal-years/${id}/activate`, { method: 'POST' });
        load();
        refreshSession().catch(() => {});
    };

    const togglePeriodLock = async (period: FiscalPeriod, field: 'is_closed' | 'is_vat_locked') => {
        await apiRequest(`/fiscal-periods/${period.id}/lock`, {
            method: 'PATCH',
            body: JSON.stringify({ [field]: !period[field] }),
        });
        load();
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Nepal Fiscal Years & BS Monthly Periods"
                subtitle="Shrawan 1 to Ashadh end with automatic 25th-of-next-month VAT due dates."
                actions={
                    canManage ? (
                        <form onSubmit={handleCreate} className="flex items-end gap-2">
                            <div>
                                <label className="field-label--sub">Start BS Year</label>
                                <input
                                    type="number"
                                    min={2075}
                                    max={2089}
                                    placeholder="2084"
                                    value={startBsYear}
                                    onChange={(e) => setStartBsYear(e.target.value)}
                                    className="input input--sm w-28 font-mono"
                                />
                            </div>
                            <button type="submit" className="btn btn--sm btn--primary">
                                + Add Fiscal Year
                            </button>
                        </form>
                    ) : undefined
                }
            />

            {error && <div className="alert alert--bad">{error}</div>}

            <div className="space-y-6">
                {years.map((fy) => (
                    <section key={fy.id} className="card card--flush">
                        <div className="card__head">
                            <div>
                                <div className="flex items-center gap-2.5">
                                    <h2>{fy.name}</h2>
                                    {fy.is_active && <span className="pill pill--good">Active</span>}
                                </div>
                                <p>
                                    BS: {fy.start_bs_date} to {fy.end_bs_date} · AD: {fy.start_date} to {fy.end_date}
                                </p>
                            </div>
                            {canManage && !fy.is_active && (
                                <button type="button" onClick={() => activateYear(fy.id)} className="btn btn--sm">
                                    Set Active
                                </button>
                            )}
                        </div>

                        <div className="table-wrap">
                            <table className="table table--stack">
                                <thead>
                                    <tr>
                                        <th className="hide-sm">#</th>
                                        <th>Period Code</th>
                                        <th>BS Month</th>
                                        <th className="hide-sm">Gregorian Range (AD)</th>
                                        <th className="hide-sm">VAT / e-TDS Due Date</th>
                                        <th>Period Lock</th>
                                        <th>VAT Lock</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {fy.periods?.map((p) => (
                                        <tr key={p.id}>
                                            <td className="muted hide-sm">{p.sequence}</td>
                                            <td className="m-end font-mono">{p.period_code}</td>
                                            <td className="m-main">
                                                {p.month_name} {p.bs_year}
                                            </td>
                                            <td className="muted m-sub">
                                                {p.start_date} → {p.end_date}
                                            </td>
                                            <td className="muted hide-sm">{p.vat_due_date}</td>
                                            <td className="m-tag">
                                                <button
                                                    type="button"
                                                    disabled={!canManage}
                                                    onClick={() => togglePeriodLock(p, 'is_closed')}
                                                    className={`pill cursor-pointer ${p.is_closed ? 'pill--bad' : 'pill--plain'}`}
                                                >
                                                    {p.is_closed ? 'Closed' : 'Open'}
                                                </button>
                                            </td>
                                            <td className="hide-sm">
                                                <button
                                                    type="button"
                                                    disabled={!canManage}
                                                    onClick={() => togglePeriodLock(p, 'is_vat_locked')}
                                                    className={`pill cursor-pointer ${p.is_vat_locked ? 'pill--warn' : 'pill--plain'}`}
                                                >
                                                    {p.is_vat_locked ? 'VAT Locked' : 'Unlocked'}
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </section>
                ))}
            </div>
        </div>
    );
}
