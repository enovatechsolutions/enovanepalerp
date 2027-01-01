import { useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    ArrowDownRight,
    ArrowUpRight,
    Eye,
    EyeOff,
    FileSpreadsheet,
    Landmark,
    Receipt,
    Scale,
    Search,
    TrendingUp,
    Wallet,
    X,
} from 'lucide-react';
import { apiRequest, formatMoney } from '../lib/api';
import {
    animateBars,
    animateDrawerClose,
    animateDrawerOpen,
    animateLineDraw,
    animateMeters,
    movePill,
} from '../lib/motion';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { CompanySetting } from '../types';

interface PeriodSeriesItem {
    period_code: string;
    label: string;
    month_name: string;
    is_current: boolean;
    revenue_npr: string;
    expense_npr: string;
}

interface RecentDoc {
    id: number;
    kind: 'sales' | 'purchase';
    doc_number: string;
    date_ad: string;
    date_bs: string;
    party_name: string;
    party_pan: string | null;
    currency_code: string;
    amount_npr: string;
    vat_npr: string;
    status: string;
    payment_status: string;
}

/** A figure is null when the user lacks the permission of the page it comes from. */
interface DashboardPayload {
    company: CompanySetting | null;
    today_ad: string;
    today_bs: { formatted: string; vat_period: string; month_name: string };
    kpis: {
        cash_balance_npr: string | null;
        accounts_receivable_npr: string | null;
        accounts_payable_npr: string | null;
        fy_revenue_npr: string | null;
        fy_expense_npr: string | null;
        fy_net_profit_npr: string | null;
        total_assets_npr: string | null;
        pending_tds_payable_npr: string | null;
        pending_tds_receivable_npr: string | null;
        pending_salary_etds_npr?: string | null;
        client_count: number | null;
        vendor_count: number | null;
        posted_je_count: number | null;
    };
    compliance_alerts?: {
        pending_salary_etds_npr: string | null;
        pending_vendor_tds_npr: string | null;
        days_to_vat_due: number | null;
        vat_period: string;
        vat_status: string | null;
        vat_settlement_status: string | null;
        vat_payable_npr: string | null;
        negative_bank_accounts: Array<{
            id: number;
            account_name: string;
            coa_code: string | null;
            balance_npr: string;
        }> | null;
    };
    vat: {
        period_code: string;
        month_name: string;
        due_date: string;
        status: string;
        output_vat_npr: string;
        claimable_input_vat_npr: string;
        non_claimable_input_vat_npr: string;
        net_vat_payable_npr: string;
        closing_credit_npr: string;
    } | null;
    period_series: PeriodSeriesItem[] | null;
    recent_invoices: Array<{
        id: number;
        invoice_number: string;
        invoice_date: string;
        bs_date: string;
        currency_code: string;
        base_vat_amount: string;
        base_grand_total: string;
        status: string;
        payment_status: string;
        client?: { name: string; pan_number: string | null };
    }> | null;
    recent_bills: Array<{
        id: number;
        bill_number: string;
        bill_date: string;
        bs_date: string;
        currency_code: string;
        base_claimable_vat_amount: string;
        base_net_payable_npr?: string;
        base_net_payable_amount: string;
        status: string;
        payment_status: string;
        vendor?: { name: string; pan_number: string | null };
    }> | null;
}

function Sparkline({ points, color }: { points: number[]; color: string }) {
    const max = Math.max(...points, 1);
    const min = Math.min(...points, 0);
    const span = max - min || 1;
    const w = 92;
    const h = 30;
    const coords = points.map((v, i) => {
        const x = (i / Math.max(points.length - 1, 1)) * w;
        const y = h - 4 - ((v - min) / span) * (h - 8);
        return `${x.toFixed(1)},${y.toFixed(1)}`;
    });
    const lineD = `M ${coords.join(' L ')}`;
    const areaD = `${lineD} L ${w},${h} L 0,${h} Z`;

    return (
        <svg width={w} height={h} viewBox={`0 0 ${w} ${h}`} className="shrink-0 overflow-visible" style={{ color }}>
            <path d={areaD} fill="currentColor" fillOpacity={0.12} />
            <path d={lineD} fill="none" stroke="currentColor" strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    );
}

export function DashboardPage() {
    const { company, hasPermission } = useAuth();
    const canViewReports = hasPermission('reports.view');
    const canViewSales = hasPermission('sales.view');
    const canViewPurchases = hasPermission('purchases.view');
    const canViewTds = hasPermission('tds.view');
    const canViewVat = hasPermission('vat_reports.view');
    const canViewPayroll = hasPermission('payroll.view');
    const [data, setData] = useState<DashboardPayload | null>(null);
    const [chartMode, setChartMode] = useState<'area' | 'bars'>('area');
    const [hoverIdx, setHoverIdx] = useState<number | null>(null);
    const [filterType, setFilterType] = useState<'all' | 'sales' | 'purchase'>('all');
    const [searchQuery, setSearchQuery] = useState('');
    const [selectedDoc, setSelectedDoc] = useState<RecentDoc | null>(null);
    const [visibleKpis, setVisibleKpis] = useState({
        bank: false,
        revenue: false,
        receivables: false,
        profit: false,
        payables: false,
    });

    type KpiKey = keyof typeof visibleKpis;

    const toggleKpi = (key: KpiKey) => {
        setVisibleKpis((prev) => ({ ...prev, [key]: !prev[key] }));
    };

    const allKpisVisible = Object.values(visibleKpis).every(Boolean);

    const toggleAllKpis = () => {
        const next = !allKpisVisible;
        setVisibleKpis({
            bank: next,
            revenue: next,
            receivables: next,
            profit: next,
            payables: next,
        });
    };

    const renderKpiToggle = (key: KpiKey, label: string) => {
        const isShown = visibleKpis[key];
        return (
            <button
                type="button"
                onClick={() => toggleKpi(key)}
                className="inline-flex items-center justify-center rounded-md p-1 transition-colors hover:bg-[var(--hover-tint)] cursor-pointer"
                style={{ color: 'var(--tile-ink)' }}
                aria-label={isShown ? `Hide ${label}` : `Show ${label}`}
                aria-pressed={isShown}
                title={isShown ? `Hide ${label}` : `Show ${label}`}
            >
                {isShown ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
            </button>
        );
    };

    const renderKpiAmount = (key: KpiKey, amount: string | number, label: string) =>
        visibleKpis[key] ? (
            formatMoney(amount)
        ) : (
            <span className="tracking-wider select-none" aria-label={`Hidden ${label}`}>
                NPR ••••••
            </span>
        );

    const segRef = useRef<HTMLDivElement>(null);
    const segThumbRef = useRef<HTMLDivElement>(null);
    const linePathRef = useRef<SVGPathElement>(null);
    const areaFillRef = useRef<SVGPathElement>(null);
    const barsWrapRef = useRef<HTMLDivElement>(null);
    const metersWrapRef = useRef<HTMLDivElement>(null);
    const drawerRef = useRef<HTMLDivElement>(null);
    const scrimRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        apiRequest<{ data: DashboardPayload }>('/dashboard')
            .then((res) => setData(res.data))
            .catch(() => {});
    }, []);

    useEffect(() => {
        const activeBtn = segRef.current?.querySelector<HTMLElement>(`button[aria-pressed="true"]`) ?? null;
        movePill(segThumbRef.current, activeBtn, { radius: 8, animate: true });

        if (chartMode === 'area') {
            animateLineDraw(linePathRef.current, areaFillRef.current);
        } else {
            animateBars(barsWrapRef.current);
        }
    }, [chartMode, data]);

    useEffect(() => {
        if (data) {
            animateMeters(metersWrapRef.current);
        }
    }, [data]);

    useEffect(() => {
        if (selectedDoc) {
            animateDrawerOpen(drawerRef.current, scrimRef.current);
        }
    }, [selectedDoc]);

    const closeDrawer = () => {
        animateDrawerClose(drawerRef.current, scrimRef.current, () => setSelectedDoc(null));
    };

    const allDocs: RecentDoc[] = useMemo(() => {
        if (!data) return [];
        const sales: RecentDoc[] = (data.recent_invoices ?? []).map((inv) => ({
            id: inv.id,
            kind: 'sales',
            doc_number: inv.invoice_number,
            date_ad: inv.invoice_date,
            date_bs: inv.bs_date,
            party_name: inv.client?.name ?? 'Client',
            party_pan: inv.client?.pan_number ?? null,
            currency_code: inv.currency_code,
            amount_npr: inv.base_grand_total,
            vat_npr: inv.base_vat_amount,
            status: inv.status,
            payment_status: inv.payment_status,
        }));
        const bills: RecentDoc[] = (data.recent_bills ?? []).map((b) => ({
            id: b.id,
            kind: 'purchase',
            doc_number: b.bill_number,
            date_ad: b.bill_date,
            date_bs: b.bs_date,
            party_name: b.vendor?.name ?? 'Vendor',
            party_pan: b.vendor?.pan_number ?? null,
            currency_code: b.currency_code,
            amount_npr: b.base_net_payable_amount,
            vat_npr: b.base_claimable_vat_amount,
            status: b.status,
            payment_status: b.payment_status,
        }));
        return [...sales, ...bills].sort((a, b) => b.date_ad.localeCompare(a.date_ad));
    }, [data]);

    const filteredDocs = useMemo(() => {
        return allDocs.filter((d) => {
            if (filterType !== 'all' && d.kind !== filterType) return false;
            if (searchQuery.trim()) {
                const q = searchQuery.toLowerCase();
                return d.doc_number.toLowerCase().includes(q) || d.party_name.toLowerCase().includes(q);
            }
            return true;
        });
    }, [allDocs, filterType, searchQuery]);

    const series = data?.period_series ?? [];
    const negativeBanks = data?.compliance_alerts?.negative_bank_accounts ?? [];
    const maxSeriesVal = Math.max(
        ...series.map((s) => Math.max(Number(s.revenue_npr), Number(s.expense_npr))),
        1000
    );

    // SVG Area chart geometry
    const chartW = 640;
    const chartH = 210;
    const padL = 46;
    const padR = 14;
    const padT = 14;
    const padB = 28;
    const innerW = chartW - padL - padR;
    const innerH = chartH - padT - padB;

    const revCoords = series.map((s, i) => {
        const x = padL + (i / Math.max(series.length - 1, 1)) * innerW;
        const y = padT + innerH - (Number(s.revenue_npr) / maxSeriesVal) * innerH;
        return { x, y, item: s };
    });
    const expCoords = series.map((s, i) => {
        const x = padL + (i / Math.max(series.length - 1, 1)) * innerW;
        const y = padT + innerH - (Number(s.expense_npr) / maxSeriesVal) * innerH;
        return { x, y };
    });

    const revPath = revCoords.length > 0 ? `M ${revCoords.map((p) => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' L ')}` : '';
    const revArea =
        revCoords.length > 0
            ? `${revPath} L ${revCoords[revCoords.length - 1].x.toFixed(1)},${padT + innerH} L ${padL},${padT + innerH} Z`
            : '';
    const expPath = expCoords.length > 0 ? `M ${expCoords.map((p) => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' L ')}` : '';

    const revSpark = series.slice(-7).map((s) => Number(s.revenue_npr) || 1);
    const expSpark = series.slice(-7).map((s) => Number(s.expense_npr) || 1);

    const vatOutput = Number(data?.vat?.output_vat_npr ?? 0);
    const vatInput = Number(data?.vat?.claimable_input_vat_npr ?? 0);
    const vatMax = Math.max(vatOutput, vatInput, 1);

    return (
        <div className="space-y-6">
            <PageHeader
                title="Financial Overview"
                subtitle={
                    <>
                        {company?.legal_name ?? company?.company_name} —{' '}
                        {company?.active_fiscal_year ? `FY ${company.active_fiscal_year.code} BS` : 'No active fiscal year'}
                        {data && ` (${data.today_bs.month_name})`}
                    </>
                }
                actions={
                    <>
                        <button type="button" onClick={toggleAllKpis} className="btn btn--sm">
                            {allKpisVisible ? <EyeOff className="w-3.5 h-3.5" /> : <Eye className="w-3.5 h-3.5" />}
                            {allKpisVisible ? 'Hide Figures' : 'Show Figures'}
                        </button>
                        {canViewVat && (
                            <Link to="/vat-reports" className="btn btn--sm">
                                <Scale className="w-3.5 h-3.5" />
                                VAT Schedules 7–10
                            </Link>
                        )}
                        {canViewReports && (
                            <Link to="/financial-reports" className="btn btn--sm">
                                <FileSpreadsheet className="w-3.5 h-3.5" />
                                Statements
                            </Link>
                        )}
                    </>
                }
            />

            {/* 5 Pastel KPI Tiles */}
            <section className="kpi-grid">
                {canViewReports && (
                    <div className="kpi kpi--1">
                        <div className="kpi__label">
                            <span>Cash & Bank</span>
                            <div className="flex items-center gap-1.5">
                                {renderKpiToggle('bank', 'cash and bank balance')}
                                <Landmark className="w-4 h-4" />
                            </div>
                        </div>
                        <div className="kpi__val">{renderKpiAmount('bank', data?.kpis.cash_balance_npr ?? 0, 'cash and bank balance')}</div>
                        <div className="kpi__foot">
                            <span className="delta delta--good">
                                <ArrowUpRight className="w-3 h-3" /> Liquid
                            </span>
                            <Sparkline points={revSpark.length ? revSpark : [2, 3, 2, 4, 5]} color="var(--c1)" />
                        </div>
                    </div>
                )}

                {canViewReports && (
                    <div className="kpi kpi--2">
                        <div className="kpi__label">
                            <span>FY Revenue</span>
                            <div className="flex items-center gap-1.5">
                                {renderKpiToggle('revenue', 'FY revenue')}
                                <TrendingUp className="w-4 h-4" />
                            </div>
                        </div>
                        <div className="kpi__val">{renderKpiAmount('revenue', data?.kpis.fy_revenue_npr ?? 0, 'FY revenue')}</div>
                        <div className="kpi__foot">
                            <span className="delta delta--good">
                                <ArrowUpRight className="w-3 h-3" /> Posted
                            </span>
                            <Sparkline points={revSpark.length ? revSpark : [1, 2, 3, 4, 4]} color="var(--c2)" />
                        </div>
                    </div>
                )}

                {canViewSales && (
                    <div className="kpi kpi--3">
                        <div className="kpi__label">
                            <span>Receivables (AR)</span>
                            <div className="flex items-center gap-1.5">
                                {renderKpiToggle('receivables', 'receivables')}
                                <Receipt className="w-4 h-4" />
                            </div>
                        </div>
                        <div className="kpi__val">{renderKpiAmount('receivables', data?.kpis.accounts_receivable_npr ?? 0, 'receivables')}</div>
                        <div className="kpi__foot">
                            <span className="delta delta--neutral">{data?.kpis.client_count ?? 0} clients</span>
                            <Sparkline points={[4, 3, 5, 4, 3]} color="var(--c3)" />
                        </div>
                    </div>
                )}

                {canViewReports && (
                    <div className="kpi kpi--4">
                        <div className="kpi__label">
                            <span>FY Net Profit</span>
                            <div className="flex items-center gap-1.5">
                                {renderKpiToggle('profit', 'FY net profit')}
                                <Wallet className="w-4 h-4" />
                            </div>
                        </div>
                        <div className="kpi__val">{renderKpiAmount('profit', data?.kpis.fy_net_profit_npr ?? 0, 'FY net profit')}</div>
                        <div className="kpi__foot">
                            <span className={`delta ${Number(data?.kpis.fy_net_profit_npr ?? 0) >= 0 ? 'delta--good' : 'delta--bad'}`}>
                                {Number(data?.kpis.fy_net_profit_npr ?? 0) >= 0 ? (
                                    <ArrowUpRight className="w-3 h-3" />
                                ) : (
                                    <ArrowDownRight className="w-3 h-3" />
                                )}
                                Margin
                            </span>
                            <Sparkline points={revSpark.length ? revSpark : [2, 2, 3, 5, 6]} color="var(--c4)" />
                        </div>
                    </div>
                )}

                {canViewPurchases && (
                    <div className="kpi kpi--5">
                        <div className="kpi__label">
                            <span>Payables (AP)</span>
                            <div className="flex items-center gap-1.5">
                                {renderKpiToggle('payables', 'payables')}
                                <FileSpreadsheet className="w-4 h-4" />
                            </div>
                        </div>
                        <div className="kpi__val">{renderKpiAmount('payables', data?.kpis.accounts_payable_npr ?? 0, 'payables')}</div>
                        <div className="kpi__foot">
                            <span className="delta delta--neutral">{data?.kpis.vendor_count ?? 0} vendors</span>
                            <Sparkline points={expSpark.length ? expSpark : [3, 2, 2, 3, 2]} color="var(--c5)" />
                        </div>
                    </div>
                )}
            </section>

            {/* IRD Compliance Deadlines & Audit Health Alerts */}
            {data?.compliance_alerts &&
                (Number(data.compliance_alerts.pending_salary_etds_npr) > 0 ||
                    Number(data.compliance_alerts.pending_vendor_tds_npr) > 0 ||
                    (canViewVat && data.compliance_alerts.vat_settlement_status !== 'settled') ||
                    negativeBanks.length > 0) && (
                    <section className="card space-y-2.5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-[14.5px] font-semibold">IRD Compliance & Audit Checklist ({data.compliance_alerts.vat_period})</h2>
                            {canViewVat && (
                                <Link to="/ird-filing" className="btn btn--sm btn--primary">
                                    Open IRD Portal Sheet
                                </Link>
                            )}
                        </div>
                        <div className="grid grid-cols-1 md:grid-cols-3 gap-2.5 text-[12.5px]">
                            {canViewVat && (
                                <div className="alert alert--warn !mb-0">
                                    <strong>VAT Return ({data.compliance_alerts.vat_period}):</strong>{' '}
                                    {formatMoney(data.compliance_alerts.vat_payable_npr)} ({data.compliance_alerts.vat_status} ·{' '}
                                    {data.compliance_alerts.vat_settlement_status})
                                    {data.compliance_alerts.days_to_vat_due !== null && ` · ${data.compliance_alerts.days_to_vat_due}d left to 25th due date`}
                                </div>
                            )}
                            {(canViewPayroll || canViewTds) && (
                                <div className="alert alert--info !mb-0">
                                    <strong>Pending e-TDS Remittances:</strong>{' '}
                                    {canViewPayroll && (
                                        <>
                                            Salary SST/TDS{' '}
                                            <span className="font-mono bold">{formatMoney(data.compliance_alerts.pending_salary_etds_npr)}</span>
                                        </>
                                    )}
                                    {canViewPayroll && canViewTds && ' · '}
                                    {canViewTds && (
                                        <>
                                            Vendor TDS{' '}
                                            <span className="font-mono bold">{formatMoney(data.compliance_alerts.pending_vendor_tds_npr)}</span>
                                        </>
                                    )}
                                </div>
                            )}
                            {negativeBanks.length > 0 && (
                                <div className="alert alert--bad !mb-0">
                                    <strong>Negative Bank Ledger:</strong>{' '}
                                    {negativeBanks
                                        .map((b) => `${b.account_name} (${formatMoney(b.balance_npr)})`)
                                        .join(', ')}{' '}
                                    — <Link to="/accounts" className="underline">Record Opening Capital</Link>
                                </div>
                            )}
                        </div>
                    </section>
                )}

            {/* Analytics Row: Chart + Nepal VAT / TDS Cards */}
            <div className={canViewReports || canViewVat || canViewTds ? 'grid grid-cols-1 lg:grid-cols-12 gap-4' : 'hidden'}>
                {canViewReports && (
                    <section className="card lg:col-span-8 flex flex-col justify-between">
                        <div className="flex flex-wrap items-start justify-between gap-3 mb-4">
                            <div className="chead mb-0">
                                <h2>Revenue vs Purchases (BS Months)</h2>
                                <p>Active Fiscal Year {company?.active_fiscal_year?.code ?? '—'} in NPR</p>
                            </div>

                            <div ref={segRef} className="seg" role="group" aria-label="Chart view">
                                <div ref={segThumbRef} className="seg__thumb" />
                                <button
                                    type="button"
                                    aria-pressed={chartMode === 'area'}
                                    onClick={() => setChartMode('area')}
                                >
                                    Area
                                </button>
                                <button
                                    type="button"
                                    aria-pressed={chartMode === 'bars'}
                                    onClick={() => setChartMode('bars')}
                                >
                                    Bars
                                </button>
                            </div>
                        </div>

                        {chartMode === 'area' ? (
                            <div className="relative">
                                <svg
                                    viewBox={`0 0 ${chartW} ${chartH}`}
                                    className="w-full h-56 overflow-visible"
                                    onMouseLeave={() => setHoverIdx(null)}
                                >
                                    <defs>
                                        <linearGradient id="enovaAreaGrad" x1="0" y1="0" x2="0" y2="1">
                                            <stop offset="0%" stopColor="var(--data)" stopOpacity={0.22} />
                                            <stop offset="100%" stopColor="var(--data)" stopOpacity={0} />
                                        </linearGradient>
                                    </defs>

                                    {[0, 0.25, 0.5, 0.75, 1].map((t, i) => {
                                        const y = padT + innerH * (1 - t);
                                        const val = Math.round(maxSeriesVal * t);
                                        return (
                                            <g key={i}>
                                                <line
                                                    x1={padL}
                                                    y1={y}
                                                    x2={chartW - padR}
                                                    y2={y}
                                                    stroke="var(--line-2)"
                                                    strokeDasharray={t === 0 ? undefined : '4 5'}
                                                />
                                                <text
                                                    x={padL - 8}
                                                    y={y + 4}
                                                    textAnchor="end"
                                                    fontSize={11}
                                                    fontWeight={600}
                                                    fill="var(--muted)"
                                                >
                                                    {val >= 1000 ? `${Math.round(val / 1000)}k` : val}
                                                </text>
                                            </g>
                                        );
                                    })}

                                    {expPath && (
                                        <path
                                            d={expPath}
                                            fill="none"
                                            stroke="var(--muted)"
                                            strokeWidth={1.6}
                                            strokeDasharray="4 5"
                                            opacity={0.7}
                                        />
                                    )}
                                    {revArea && <path ref={areaFillRef} d={revArea} fill="url(#enovaAreaGrad)" />}
                                    {revPath && (
                                        <path
                                            ref={linePathRef}
                                            d={revPath}
                                            fill="none"
                                            stroke="var(--data)"
                                            strokeWidth={2.2}
                                            strokeLinecap="round"
                                            strokeLinejoin="round"
                                        />
                                    )}

                                    {revCoords.map((pt, i) => (
                                        <g key={pt.item.period_code} onMouseEnter={() => setHoverIdx(i)} className="cursor-pointer">
                                            <rect x={pt.x - 18} y={padT} width={36} height={innerH + 22} fill="transparent" />
                                            <text
                                                x={pt.x}
                                                y={chartH - 6}
                                                textAnchor={i === 0 ? 'start' : i === revCoords.length - 1 ? 'end' : 'middle'}
                                                fontSize={11}
                                                fontWeight={pt.item.is_current ? 700 : 600}
                                                fill={pt.item.is_current ? 'var(--accent-text)' : 'var(--muted)'}
                                            >
                                                {pt.item.label}
                                            </text>
                                        </g>
                                    ))}

                                    {hoverIdx !== null && revCoords[hoverIdx] && (
                                        <g>
                                            <line
                                                x1={revCoords[hoverIdx].x}
                                                y1={padT}
                                                x2={revCoords[hoverIdx].x}
                                                y2={padT + innerH}
                                                stroke="var(--line-2)"
                                            />
                                            <circle
                                                cx={revCoords[hoverIdx].x}
                                                cy={revCoords[hoverIdx].y}
                                                r={4.5}
                                                fill="var(--paper)"
                                                stroke="var(--data)"
                                                strokeWidth={2.5}
                                            />
                                        </g>
                                    )}
                                </svg>

                                {hoverIdx !== null && revCoords[hoverIdx] && (
                                    <div
                                        className="charttip absolute top-2 right-3"
                                        style={{ minWidth: 160 }}
                                    >
                                        <div className="text-[11px] opacity-75">{revCoords[hoverIdx].item.month_name}</div>
                                        <div>Rev: {formatMoney(revCoords[hoverIdx].item.revenue_npr)}</div>
                                        <div className="text-[11px] opacity-80">Exp: {formatMoney(revCoords[hoverIdx].item.expense_npr)}</div>
                                    </div>
                                )}
                            </div>
                        ) : (
                            <div ref={barsWrapRef} className="h-56 flex items-end justify-between gap-2 pt-4 pb-1 px-2">
                                {series.map((item) => {
                                    const pct = Math.max(4, Math.round((Number(item.revenue_npr) / maxSeriesVal) * 100));
                                    return (
                                        <div key={item.period_code} className="flex-1 h-full flex flex-col items-center justify-end gap-2">
                                            <div className="w-full max-w-[38px] flex-1 flex items-end justify-center">
                                                <div
                                                    className="anim-bar w-full"
                                                    title={`${item.month_name}: ${formatMoney(item.revenue_npr)}`}
                                                    style={{
                                                        height: `${pct}%`,
                                                        borderRadius: '6px 6px 2px 2px',
                                                        background: item.is_current
                                                            ? 'var(--data)'
                                                            : 'color-mix(in oklab, var(--data) 58%, var(--card))',
                                                    }}
                                                />
                                            </div>
                                            <span
                                                className="text-[11px]"
                                                style={{
                                                    fontWeight: item.is_current ? 700 : 600,
                                                    color: item.is_current ? 'var(--accent-text)' : 'var(--muted)',
                                                }}
                                            >
                                                {item.label}
                                            </span>
                                        </div>
                                    );
                                })}
                            </div>
                        )}

                        <div className="flex flex-wrap items-center gap-5 pt-3 border-t text-[12.5px] font-semibold" style={{ borderColor: 'var(--line)', color: 'var(--muted)' }}>
                            <span className="inline-flex items-center gap-2">
                                <span className="w-2.5 h-2.5 rounded-[3px]" style={{ background: 'var(--data)' }} />
                                Sales Revenue
                            </span>
                            <span className="inline-flex items-center gap-2">
                                <span className="w-4 border-t-2 border-dashed" style={{ borderColor: 'var(--muted)' }} />
                                Purchases & Expenses
                            </span>
                        </div>
                    </section>
                )}

                <div ref={metersWrapRef} className="lg:col-span-4 space-y-4">
                    {/* Nepal VAT Period Highlight Tile */}
                    {canViewVat && (
                        <section className="htile">
                            <div className="htile__bar" />
                            <div className="flex items-center justify-between mb-3">
                                <span className="section-label">Nepal VAT{data?.vat && ` · ${data.vat.period_code}`}</span>
                                <span className={`pill ${data?.vat?.status === 'finalized' ? 'pill--good' : 'pill--warn'}`}>
                                    {data?.vat?.status ?? 'draft'}
                                </span>
                            </div>

                            <div className="hero-fig">
                                {formatMoney(
                                    Number(data?.vat?.net_vat_payable_npr ?? 0) > 0
                                        ? data?.vat?.net_vat_payable_npr
                                        : data?.vat?.closing_credit_npr ?? 0
                                )}
                            </div>
                            <div className="text-[12.5px] font-medium mt-1" style={{ color: 'var(--muted)' }}>
                                {Number(data?.vat?.net_vat_payable_npr ?? 0) > 0 ? 'Net VAT Payable' : 'Credit Carried Forward'} · Due{' '}
                                {data?.vat?.due_date ?? '—'}
                            </div>

                            <div className="space-y-3 mt-5">
                                <div>
                                    <div className="flex justify-between text-[12px] font-semibold mb-1">
                                        <span style={{ color: 'var(--muted)' }}>Output VAT (13%)</span>
                                        <span>{formatMoney(vatOutput)}</span>
                                    </div>
                                    <div className="meter">
                                        <div className="meter__fill" style={{ width: `${Math.round((vatOutput / vatMax) * 100)}%` }} />
                                    </div>
                                </div>
                                <div>
                                    <div className="flex justify-between text-[12px] font-semibold mb-1">
                                        <span style={{ color: 'var(--muted)' }}>Claimable Input VAT</span>
                                        <span>{formatMoney(vatInput)}</span>
                                    </div>
                                    <div className="meter">
                                        <div
                                            className="meter__fill"
                                            style={{ width: `${Math.round((vatInput / vatMax) * 100)}%`, background: 'var(--data-2)' }}
                                        />
                                    </div>
                                </div>
                            </div>

                            <div className="mt-4 pt-3 border-t flex items-center justify-between text-[12.5px]" style={{ borderColor: 'var(--line)' }}>
                                <span style={{ color: 'var(--muted)' }}>
                                    Non-claimable: {formatMoney(data?.vat?.non_claimable_input_vat_npr ?? 0)}
                                </span>
                                <Link to="/vat-reports" className="font-semibold hover:underline" style={{ color: 'var(--accent-text)' }}>
                                    Schedule 10 →
                                </Link>
                            </div>
                        </section>
                    )}

                    {/* TDS Summary Card */}
                    {canViewTds && (
                        <section className="card">
                            <div className="flex items-center justify-between mb-3">
                                <span className="section-label">Withholding Tax (TDS)</span>
                                <Link to="/payments" className="text-[12px] font-semibold hover:underline" style={{ color: 'var(--accent-text)' }}>
                                    Settle →
                                </Link>
                            </div>
                            <div className="space-y-3 text-[13.5px]">
                                <div className="flex items-center justify-between">
                                    <span style={{ color: 'var(--muted)' }}>Pending TDS Payable (IRD)</span>
                                    <span className="font-semibold">{formatMoney(data?.kpis.pending_tds_payable_npr ?? 0)}</span>
                                </div>
                                <div className="flex items-center justify-between">
                                    <span style={{ color: 'var(--muted)' }}>Pending TDS Receivable</span>
                                    <span className="font-semibold">{formatMoney(data?.kpis.pending_tds_receivable_npr ?? 0)}</span>
                                </div>
                                <div className="flex items-center justify-between pt-2 border-t text-[12px]" style={{ borderColor: 'var(--line)', color: 'var(--muted)' }}>
                                    <span>Posted Journal Entries</span>
                                    <span className="font-semibold" style={{ color: 'var(--ink)' }}>{data?.kpis.posted_je_count ?? 0}</span>
                                </div>
                            </div>
                        </section>
                    )}
                </div>
            </div>

            {/* Recent Sales & Purchase Register Table */}
            <section className="card card--flush">
                <div className="toolbar">
                    <div className="inwrap w-full max-w-[320px]">
                        <Search />
                        <input
                            className="input"
                            placeholder="Search invoice, bill, client or vendor…"
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                        />
                    </div>
                    <div className="flex items-center gap-2 flex-wrap">
                        {(
                            [
                                ['all', 'All Documents', allDocs.length],
                                ['sales', 'Sales Invoices', allDocs.filter((d) => d.kind === 'sales').length],
                                ['purchase', 'Purchase Bills', allDocs.filter((d) => d.kind === 'purchase').length],
                            ] as const
                        ).map(([key, label, count]) => (
                            <button
                                key={key}
                                type="button"
                                onClick={() => setFilterType(key)}
                                className={`chip ${filterType === key ? 'is-active' : ''}`}
                            >
                                <span>{label}</span>
                                <span className="chip__count">{count}</span>
                            </button>
                        ))}
                    </div>
                </div>

                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Document #</th>
                                <th>Party</th>
                                <th className="hide-sm">Date (BS / AD)</th>
                                <th>Status</th>
                                <th className="r hide-sm">VAT (NPR)</th>
                                <th className="r">Total (NPR)</th>
                                <th className="r hide-sm">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            {filteredDocs.length === 0 ? (
                                <tr>
                                    <td colSpan={7} className="text-center py-8 muted">
                                        No posted or draft transactions match your filter yet.
                                    </td>
                                </tr>
                            ) : (
                                filteredDocs.map((doc) => (
                                    <tr key={`${doc.kind}-${doc.id}`} className="is-click" onClick={() => setSelectedDoc(doc)}>
                                        <td className="m-main">
                                            <div>{doc.doc_number}</div>
                                            <div className="text-[11px] font-medium" style={{ color: 'var(--muted)' }}>
                                                {doc.kind === 'sales' ? 'Sales Invoice' : 'Purchase Bill'}
                                            </div>
                                        </td>
                                        <td className="m-sub">
                                            <div>{doc.party_name}</div>
                                            {doc.party_pan && (
                                                <div className="text-[11px]" style={{ color: 'var(--muted)' }}>
                                                    PAN {doc.party_pan}
                                                </div>
                                            )}
                                        </td>
                                        <td className="muted hide-sm">
                                            {doc.date_bs} BS <span className="opacity-70">({doc.date_ad})</span>
                                        </td>
                                        <td className="m-tag">
                                            <span
                                                className={`pill ${
                                                    doc.payment_status === 'paid'
                                                        ? 'pill--good'
                                                        : doc.status === 'posted'
                                                          ? 'pill--info'
                                                          : 'pill--warn'
                                                }`}
                                            >
                                                {doc.status} · {doc.payment_status.replace('_', ' ')}
                                            </span>
                                        </td>
                                        <td className="r muted hide-sm">{formatMoney(doc.vat_npr, '')}</td>
                                        <td className="r m-end">{formatMoney(doc.amount_npr)}</td>
                                        <td className="r hide-sm">
                                            <button type="button" className="btn btn--sm">
                                                Inspect
                                            </button>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </section>

            {/* Slide-Over Detail Drawer */}
            {selectedDoc && (
                <>
                    <div ref={scrimRef} className="scrim" onClick={closeDrawer} />
                    <aside ref={drawerRef} className="drawer" role="dialog" aria-label="Transaction details">
                        <div className="px-6 py-5 border-b flex items-center justify-between" style={{ borderColor: 'var(--line)' }}>
                            <div>
                                <div className="section-label">
                                    {selectedDoc.kind === 'sales' ? 'Sales Invoice' : 'Purchase Bill'}
                                </div>
                                <h2 className="text-[22px] font-bold tracking-[-0.02em] mt-0.5">{selectedDoc.doc_number}</h2>
                            </div>
                            <button type="button" onClick={closeDrawer} className="ibtn ibtn--sm">
                                <X className="w-4 h-4" />
                            </button>
                        </div>

                        <div className="flex-1 overflow-y-auto p-6 space-y-4">
                            <div className="drawer-item card" style={{ background: 'var(--card-2)' }}>
                                <div className="section-label">Authoritative NPR Total</div>
                                <div className="hero-fig mt-1">{formatMoney(selectedDoc.amount_npr)}</div>
                                <div className="text-[12.5px] mt-1" style={{ color: 'var(--muted)' }}>
                                    VAT Component: {formatMoney(selectedDoc.vat_npr)}
                                </div>
                            </div>

                            <div className="drawer-item divide-y text-[13.5px]" style={{ borderColor: 'var(--line)' }}>
                                <div className="py-2.5 flex justify-between">
                                    <span style={{ color: 'var(--muted)' }}>Party</span>
                                    <span className="font-semibold">{selectedDoc.party_name}</span>
                                </div>
                                <div className="py-2.5 flex justify-between">
                                    <span style={{ color: 'var(--muted)' }}>PAN</span>
                                    <span className="font-semibold">{selectedDoc.party_pan ?? '—'}</span>
                                </div>
                                <div className="py-2.5 flex justify-between">
                                    <span style={{ color: 'var(--muted)' }}>Bikram Sambat Date</span>
                                    <span className="font-semibold">{selectedDoc.date_bs} BS</span>
                                </div>
                                <div className="py-2.5 flex justify-between">
                                    <span style={{ color: 'var(--muted)' }}>Gregorian Date</span>
                                    <span className="font-semibold">{selectedDoc.date_ad}</span>
                                </div>
                                <div className="py-2.5 flex justify-between">
                                    <span style={{ color: 'var(--muted)' }}>Document Status</span>
                                    <span className="pill pill--info uppercase">{selectedDoc.status}</span>
                                </div>
                                <div className="py-2.5 flex justify-between">
                                    <span style={{ color: 'var(--muted)' }}>Payment Status</span>
                                    <span className="pill pill--good uppercase">{selectedDoc.payment_status.replace('_', ' ')}</span>
                                </div>
                            </div>
                        </div>

                        <div className="px-6 py-4 border-t flex justify-end gap-2" style={{ borderColor: 'var(--line)' }}>
                            <button type="button" onClick={closeDrawer} className="btn btn--sm">
                                Close
                            </button>
                            <Link
                                to={selectedDoc.kind === 'sales' ? '/sales' : '/purchases'}
                                onClick={closeDrawer}
                                className="btn btn--sm btn--primary"
                            >
                                Open in {selectedDoc.kind === 'sales' ? 'Sales' : 'Purchases'}
                            </Link>
                        </div>
                    </aside>
                </>
            )}
        </div>
    );
}
