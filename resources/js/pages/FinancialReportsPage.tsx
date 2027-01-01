import { useEffect, useState } from 'react';
import { DualDateInput } from '../components/DualDateInput';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';
import { apiRequest, formatMoney } from '../lib/api';

export function FinancialReportsPage() {
    const { company } = useAuth();
    const [tab, setTab] = useState<'tb' | 'pl' | 'bs' | 'cf'>('tb');
    const today = new Date().toISOString().slice(0, 10);
    const [fromDate, setFromDate] = useState(company?.active_fiscal_year?.start_date ?? today);
    const [toDate, setToDate] = useState(today);

    const [tb, setTb] = useState<{
        rows: { code: string; name: string; type: string; closing_debit_npr: string; closing_credit_npr: string }[];
        total_closing_debit_npr: string;
        total_closing_credit_npr: string;
        is_balanced: boolean;
    } | null>(null);
    const [pl, setPl] = useState<{
        revenues: { code: string; name: string; amount_npr: string }[];
        expenses: { code: string; name: string; amount_npr: string }[];
        total_revenue_npr: string;
        total_expense_npr: string;
        net_profit_npr: string;
    } | null>(null);
    const [bs, setBs] = useState<{
        assets: { code: string; name: string; balance_npr: string }[];
        liabilities: { code: string; name: string; balance_npr: string }[];
        equity: { code: string; name: string; balance_npr: string }[];
        total_assets_npr: string;
        total_liabilities_and_equity_npr: string;
        is_balanced: boolean;
    } | null>(null);
    const [cf, setCf] = useState<{
        opening_cash_npr: string;
        operating_cash_flow_npr: string;
        investing_cash_flow_npr: string;
        financing_cash_flow_npr: string;
        net_cash_change_npr: string;
        closing_cash_npr: string;
    } | null>(null);

    useEffect(() => {
        let isCurrent = true;
        const show = <T,>(path: string, setReport: (report: T) => void) =>
            apiRequest<{ data: T }>(path).then((r) => {
                if (isCurrent) setReport(r.data);
            });

        show(`/reports/trial-balance?from_date=${fromDate}&to_date=${toDate}`, setTb);
        show(`/reports/profit-and-loss?from_date=${fromDate}&to_date=${toDate}`, setPl);
        show(`/reports/balance-sheet?as_of_date=${toDate}`, setBs);
        show(`/reports/cash-flow?from_date=${fromDate}&to_date=${toDate}`, setCf);
        return () => {
            isCurrent = false;
        };
    }, [fromDate, toDate]);

    return (
        <div className="space-y-6">
            <PageHeader
                title="Financial Statements"
                subtitle="Double-entry Trial Balance, Profit & Loss, Balance Sheet, and Cash Flow in NPR."
                actions={
                    <div className="flex flex-wrap items-center gap-2 text-sm">
                        <DualDateInput
                            size="sm"
                            value={fromDate}
                            onChange={setFromDate}
                            ariaLabel="Report from date"
                        />
                        <span style={{ color: 'var(--muted)' }}>to</span>
                        <DualDateInput
                            size="sm"
                            value={toDate}
                            onChange={setToDate}
                            ariaLabel="Report to date"
                        />
                    </div>
                }
            />

            <Tabs
                value={tab}
                onChange={setTab}
                ariaLabel="Financial statements"
                items={[
                    { key: 'tb', label: 'Trial Balance' },
                    { key: 'pl', label: 'Profit & Loss' },
                    { key: 'bs', label: 'Balance Sheet' },
                    { key: 'cf', label: 'Cash Flow' },
                ]}
            />

            {tab === 'tb' && tb && (
                <section className="card card--flush">
                    <div className="table-wrap">
                        <table className="table table--cmp table--stack">
                            <thead>
                                <tr>
                                    <th className="hide-sm">Code</th>
                                    <th>Account</th>
                                    <th>Type</th>
                                    <th className="r">Closing Debit</th>
                                    <th className="r">Closing Credit</th>
                                </tr>
                            </thead>
                            <tbody>
                                {tb.rows.map((r) => (
                                    <tr key={r.code}>
                                        <td className="muted font-mono text-xs hide-sm">{r.code}</td>
                                        <td className="m-main">{r.name}</td>
                                        <td className="m-tag">
                                            <span className="pill pill--plain uppercase">{r.type}</span>
                                        </td>
                                        <td className="r m-sub font-mono">{formatMoney(r.closing_debit_npr, '')}</td>
                                        <td className="r m-end bold font-mono">{formatMoney(r.closing_credit_npr, '')}</td>
                                    </tr>
                                ))}
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td colSpan={3}>Total ({tb.is_balanced ? 'Balanced' : 'Unbalanced'})</td>
                                    <td className="r font-mono">{formatMoney(tb.total_closing_debit_npr)}</td>
                                    <td className="r font-mono">{formatMoney(tb.total_closing_credit_npr)}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            )}

            {tab === 'pl' && pl && (
                <section className="card space-y-5 max-w-3xl">
                    <div>
                        <div className="chead">
                            <h2>Revenue</h2>
                        </div>
                        <div className="divide-y" style={{ borderColor: 'var(--line)' }}>
                            {pl.revenues.map((r) => (
                                <div key={r.code} className="flex justify-between py-2 text-[13.5px]">
                                    <span>
                                        <span className="font-mono mr-2" style={{ color: 'var(--muted)' }}>
                                            {r.code}
                                        </span>
                                        {r.name}
                                    </span>
                                    <span className="font-mono font-semibold">{formatMoney(r.amount_npr)}</span>
                                </div>
                            ))}
                        </div>
                        <div className="flex justify-between pt-3 font-semibold text-[13.5px]">
                            <span>Total Revenue</span>
                            <span className="font-mono">{formatMoney(pl.total_revenue_npr)}</span>
                        </div>
                    </div>

                    <div>
                        <div className="chead">
                            <h2>Expenses</h2>
                        </div>
                        <div className="divide-y" style={{ borderColor: 'var(--line)' }}>
                            {pl.expenses.map((e) => (
                                <div key={e.code} className="flex justify-between py-2 text-[13.5px]">
                                    <span>
                                        <span className="font-mono mr-2" style={{ color: 'var(--muted)' }}>
                                            {e.code}
                                        </span>
                                        {e.name}
                                    </span>
                                    <span className="font-mono font-semibold">{formatMoney(e.amount_npr)}</span>
                                </div>
                            ))}
                        </div>
                        <div className="flex justify-between pt-3 font-semibold text-[13.5px]">
                            <span>Total Expenses</span>
                            <span className="font-mono">{formatMoney(pl.total_expense_npr)}</span>
                        </div>
                    </div>

                    <div
                        className="flex justify-between pt-3 border-t font-bold text-[15px]"
                        style={{ borderColor: 'var(--line-2)', color: 'var(--accent-text)' }}
                    >
                        <span>Net Profit / (Loss)</span>
                        <span className="font-mono">{formatMoney(pl.net_profit_npr)}</span>
                    </div>
                </section>
            )}

            {tab === 'bs' && bs && (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <section className="card space-y-2">
                        <div className="chead">
                            <h2>Assets</h2>
                        </div>
                        <div className="divide-y" style={{ borderColor: 'var(--line)' }}>
                            {bs.assets.map((a) => (
                                <div key={a.code} className="flex justify-between py-2 text-[13.5px]">
                                    <span>
                                        <span className="font-mono mr-2" style={{ color: 'var(--muted)' }}>
                                            {a.code}
                                        </span>
                                        {a.name}
                                    </span>
                                    <span className="font-mono font-semibold">{formatMoney(a.balance_npr)}</span>
                                </div>
                            ))}
                        </div>
                        <div className="flex justify-between pt-3 font-bold text-[14px]" style={{ color: 'var(--accent-text)' }}>
                            <span>Total Assets</span>
                            <span className="font-mono">{formatMoney(bs.total_assets_npr)}</span>
                        </div>
                    </section>

                    <section className="card space-y-5">
                        <div>
                            <div className="chead">
                                <h2>Liabilities</h2>
                            </div>
                            <div className="divide-y" style={{ borderColor: 'var(--line)' }}>
                                {bs.liabilities.map((l) => (
                                    <div key={l.code} className="flex justify-between py-2 text-[13.5px]">
                                        <span>
                                            <span className="font-mono mr-2" style={{ color: 'var(--muted)' }}>
                                                {l.code}
                                            </span>
                                            {l.name}
                                        </span>
                                        <span className="font-mono font-semibold">{formatMoney(l.balance_npr)}</span>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div>
                            <div className="chead">
                                <h2>Equity</h2>
                            </div>
                            <div className="divide-y" style={{ borderColor: 'var(--line)' }}>
                                {bs.equity.map((eq) => (
                                    <div key={eq.code} className="flex justify-between py-2 text-[13.5px]">
                                        <span>
                                            <span className="font-mono mr-2" style={{ color: 'var(--muted)' }}>
                                                {eq.code}
                                            </span>
                                            {eq.name}
                                        </span>
                                        <span className="font-mono font-semibold">{formatMoney(eq.balance_npr)}</span>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="flex justify-between pt-3 font-bold text-[14px]" style={{ color: 'var(--accent-text)' }}>
                            <span>Total Liabilities & Equity ({bs.is_balanced ? 'Balanced' : 'Out of Balance'})</span>
                            <span className="font-mono">{formatMoney(bs.total_liabilities_and_equity_npr)}</span>
                        </div>
                    </section>
                </div>
            )}

            {tab === 'cf' && cf && (
                <section className="card max-w-2xl divide-y text-[13.5px]" style={{ borderColor: 'var(--line)' }}>
                    <div className="py-2.5 flex justify-between">
                        <span style={{ color: 'var(--muted)' }}>Opening Cash & Bank Balance</span>
                        <span className="font-mono font-semibold">{formatMoney(cf.opening_cash_npr)}</span>
                    </div>
                    <div className="py-2.5 flex justify-between">
                        <span style={{ color: 'var(--muted)' }}>Net Cash from Operating Activities</span>
                        <span className="font-mono font-semibold">{formatMoney(cf.operating_cash_flow_npr)}</span>
                    </div>
                    <div className="py-2.5 flex justify-between">
                        <span style={{ color: 'var(--muted)' }}>Net Cash from Investing Activities</span>
                        <span className="font-mono font-semibold">{formatMoney(cf.investing_cash_flow_npr)}</span>
                    </div>
                    <div className="py-2.5 flex justify-between">
                        <span style={{ color: 'var(--muted)' }}>Net Cash from Financing Activities</span>
                        <span className="font-mono font-semibold">{formatMoney(cf.financing_cash_flow_npr)}</span>
                    </div>
                    <div className="py-2.5 flex justify-between font-semibold">
                        <span>Net Cash Change</span>
                        <span className="font-mono">{formatMoney(cf.net_cash_change_npr)}</span>
                    </div>
                    <div className="py-3 flex justify-between font-bold text-[15px]" style={{ color: 'var(--accent-text)' }}>
                        <span>Closing Cash & Bank Balance</span>
                        <span className="font-mono">{formatMoney(cf.closing_cash_npr)}</span>
                    </div>
                </section>
            )}
        </div>
    );
}
