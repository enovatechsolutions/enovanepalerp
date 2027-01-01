import React, { useEffect, useMemo, useRef, useState } from 'react';
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import {
    Banknote,
    BookOpen,
    Building2,
    CalendarRange,
    ChevronRight,
    CircleUser,
    Clock,
    CreditCard,
    FileCheck2,
    FileSpreadsheet,
    FileUp,
    HandCoins,
    Landmark,
    Laptop,
    LayoutDashboard,
    LogOut,
    Moon,
    Package,
    PanelLeftClose,
    PanelLeftOpen,
    Percent,
    Plus,
    Receipt,
    Scale,
    Search,
    Server,
    ShieldCheck,
    ShoppingBag,
    Sun,
    UserCheck,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { adToBs } from '../lib/bikramSambat';
import {
    animateCmdOpen,
    animatePageEnter,
    animateShellIntro,
    animateThemeSwitch,
    movePill,
    toggleRailWithFlip,
} from '../lib/motion';
import { usePageTitle } from '../lib/usePageTitle';
import { AccountDialog } from './AccountDialog';
import { CompanySwitcher } from './CompanySwitcher';
import { LinkedCompanyNotice } from './LinkedCompanyNotice';
import { PlanNotice } from './PlanNotice';

interface NavItem {
    to: string;
    label: string;
    icon: React.ComponentType<{ className?: string }>;
    permission?: string;
    /** Pages of a cloud server: for an administrator whose company has a plan, or for the operator. */
    cloud?: 'plan' | 'operator';
}

const navGroups: { title: string; items: NavItem[] }[] = [
    {
        title: 'Overview',
        items: [{ to: '/', label: 'Dashboard', icon: LayoutDashboard }],
    },
    {
        title: 'Contacts & Catalog',
        items: [
            { to: '/clients', label: 'Clients', icon: Users, permission: 'clients.view' },
            { to: '/vendors', label: 'Vendors', icon: ShoppingBag, permission: 'vendors.view' },
            { to: '/items', label: 'Products & Services', icon: Package, permission: 'items.view' },
        ],
    },
    {
        title: 'Sales & Purchases',
        items: [
            { to: '/sales', label: 'Sales & Quotations', icon: Receipt, permission: 'sales.view' },
            { to: '/purchases', label: 'Purchases & Expenses', icon: FileSpreadsheet, permission: 'purchases.view' },
            { to: '/bills', label: 'Bills & Shares', icon: FileUp, permission: 'bills.view_archive' },
            { to: '/payments', label: 'Payments & TDS', icon: Wallet, permission: 'payments.view' },
            { to: '/reimbursements', label: 'Reimbursements & Director', icon: HandCoins, permission: 'reimbursements.view' },
        ],
    },
    {
        title: 'HR & Payroll',
        items: [
            { to: '/employees', label: 'Employees & Contracts', icon: UserCheck, permission: 'employees.view' },
            { to: '/attendance', label: 'Attendance & Hours', icon: Clock, permission: 'attendance.view' },
            { to: '/payroll', label: 'Payroll & Settlements', icon: Banknote, permission: 'payroll.view' },
        ],
    },
    {
        title: 'Accounting & Nepal VAT',
        items: [
            { to: '/accounts', label: 'COA & Banks', icon: Landmark, permission: 'accounts.view' },
            { to: '/bank-reconciliation', label: 'Bank Reconciliation', icon: FileCheck2, permission: 'reconciliation.view' },
            { to: '/fixed-assets', label: 'Fixed Assets & Depr.', icon: Laptop, permission: 'assets.view' },
            { to: '/journals', label: 'Journal & Ledger', icon: BookOpen, permission: 'journals.view' },
            { to: '/vat-reports', label: 'VAT Schedules (7–10)', icon: Scale, permission: 'vat_reports.view' },
            { to: '/ird-filing', label: 'IRD Portal Filing Sheet', icon: FileCheck2, permission: 'vat_reports.view' },
            { to: '/financial-reports', label: 'Financial Statements', icon: FileSpreadsheet, permission: 'reports.view' },
        ],
    },
    {
        title: 'Administration',
        items: [
            { to: '/company-settings', label: 'Company Settings', icon: Building2, permission: 'settings.view' },
            { to: '/fiscal-years', label: 'Fiscal Years (BS)', icon: CalendarRange, permission: 'fiscal_years.view' },
            { to: '/tax-config', label: 'VAT & TDS Rates', icon: Percent, permission: 'taxes.view' },
            { to: '/users', label: 'Users & Roles', icon: ShieldCheck, permission: 'users.view' },
            { to: '/audit-logs', label: 'Audit Logs', icon: ShieldCheck, permission: 'audit_logs.view' },
            { to: '/billing', label: 'Billing', icon: CreditCard, cloud: 'plan' },
            { to: '/operator', label: 'Cloud Operator', icon: Server, cloud: 'operator' },
        ],
    },
];

/** How much of the fiscal year has passed, from 0 to 100. */
function elapsedPercent(startDate: string, endDate: string): number {
    const start = Date.parse(startDate);
    const end = Date.parse(endDate);

    return Math.round(Math.min(1, Math.max(0, (Date.now() - start) / (end - start))) * 100);
}

export function Layout() {
    const { user, company, logout, hasPermission, isAdmin, isOperator } = useAuth();
    const location = useLocation();
    const navigate = useNavigate();

    const [isRail, setIsRail] = useState(() => document.documentElement.classList.contains('is-rail'));
    const [theme, setTheme] = useState<'light' | 'dark'>(() =>
        document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'
    );
    const [stuck, setStuck] = useState(false);
    const [cmdOpen, setCmdOpen] = useState(false);
    const [cmdQuery, setCmdQuery] = useState('');
    const [accountOpen, setAccountOpen] = useState(false);
    const [nowTime, setNowTime] = useState(() =>
        new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: true })
    );

    const sideRef = useRef<HTMLElement>(null);
    const mainRef = useRef<HTMLDivElement>(null);
    const topRef = useRef<HTMLElement>(null);
    const navScrollRef = useRef<HTMLElement>(null);
    const navScrollTimerRef = useRef<number | null>(null);
    const snavRef = useRef<HTMLDivElement>(null);
    const pillRef = useRef<HTMLDivElement>(null);
    const mobRef = useRef<HTMLElement>(null);
    const mobPillRef = useRef<HTMLDivElement>(null);
    const pageRef = useRef<HTMLDivElement>(null);
    const cmdPanelRef = useRef<HTMLDivElement>(null);
    const cmdScrimRef = useRef<HTMLDivElement>(null);
    const prevIdxRef = useRef<number>(0);

    const canOpen = (item: NavItem): boolean => {
        if (item.cloud === 'operator') return isOperator;
        if (item.cloud === 'plan') return isAdmin && Boolean(company?.plan);
        return !item.permission || hasPermission(item.permission);
    };

    const flatItems = useMemo(
        () =>
            navGroups.flatMap((g) =>
                g.items
                    .filter(canOpen)
                    .map((it) => ({ ...it, group: g.title }))
            ),
        [user, company, isOperator]
    );

    const todayAd = new Date().toISOString().slice(0, 10);
    const todayBs = adToBs(todayAd);

    useEffect(() => {
        const t = window.setInterval(() => {
            setNowTime(new Date().toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: true }));
        }, 30000);
        return () => window.clearInterval(t);
    }, []);

    useEffect(() => {
        const onScroll = () => setStuck(window.scrollY > 4);
        window.addEventListener('scroll', onScroll, { passive: true });
        return () => window.removeEventListener('scroll', onScroll);
    }, []);

    useEffect(() => {
        return () => {
            if (navScrollTimerRef.current !== null) {
                window.clearTimeout(navScrollTimerRef.current);
            }
        };
    }, []);

    const handleSideScroll = () => {
        const el = navScrollRef.current;
        if (!el) return;
        el.classList.add('is-scrolling');
        if (navScrollTimerRef.current !== null) {
            window.clearTimeout(navScrollTimerRef.current);
        }
        navScrollTimerRef.current = window.setTimeout(() => {
            el.classList.remove('is-scrolling');
            navScrollTimerRef.current = null;
        }, 900);
    };

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setCmdOpen((v) => !v);
            } else if (e.key === 'Escape') {
                setCmdOpen(false);
            }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    // Reposition active sliding pills & animate page entrance on route change
    useEffect(() => {
        const syncPill = (animate: boolean) => {
            const active = snavRef.current?.querySelector<HTMLElement>('.snav__item[aria-current="page"]') ?? null;
            movePill(pillRef.current, active, { radius: 11, animate });
            const activeMob = mobRef.current?.querySelector<HTMLElement>('.mobbar__item[aria-current="page"]') ?? null;
            movePill(mobPillRef.current, activeMob, { radius: 12, animate });
        };

        syncPill(true);
        document.fonts?.ready.then(() => syncPill(false));

        const ro =
            typeof ResizeObserver !== 'undefined'
                ? new ResizeObserver(() => syncPill(false))
                : null;
        if (ro && snavRef.current) ro.observe(snavRef.current);
        if (ro && mobRef.current) ro.observe(mobRef.current);

        const nextIdx = flatItems.findIndex((i) => i.to === location.pathname);
        const dir = nextIdx >= prevIdxRef.current ? 1 : -1;
        prevIdxRef.current = nextIdx === -1 ? 0 : nextIdx;
        animatePageEnter(pageRef.current, dir);

        return () => ro?.disconnect();
    }, [location.pathname, isRail]);

    useEffect(() => {
        animateShellIntro(sideRef.current, topRef.current, pillRef.current, mobRef.current);
    }, []);

    useEffect(() => {
        if (cmdOpen) {
            animateCmdOpen(cmdPanelRef.current, cmdScrimRef.current);
        }
    }, [cmdOpen]);

    const handleToggleTheme = (e: React.MouseEvent<HTMLButtonElement>) => {
        const next = theme === 'dark' ? 'light' : 'dark';
        animateThemeSwitch(e.currentTarget, () => {
            document.documentElement.setAttribute('data-theme', next);
            localStorage.setItem('enova:theme', next);
            const meta = document.querySelector('meta[name="theme-color"]');
            if (meta) meta.setAttribute('content', next === 'dark' ? '#141112' : '#f3efeb');
            setTheme(next);
        });
    };

    const handleToggleRail = () => {
        const next = !isRail;
        setIsRail(next);
        toggleRailWithFlip(sideRef.current, mainRef.current, next, () => {
            const active = snavRef.current?.querySelector<HTMLElement>('.snav__item[aria-current="page"]') ?? null;
            movePill(pillRef.current, active, { radius: 11, animate: false });
        });
    };

    const currentItem = flatItems.find((i) => i.to === location.pathname) ?? flatItems[0];
    const companyInitial = Array.from(company?.company_name ?? '')[0]?.toUpperCase();
    const fiscalYear = company?.active_fiscal_year ?? null;
    const yearPercent = fiscalYear ? elapsedPercent(fiscalYear.start_date, fiscalYear.end_date) : 0;

    usePageTitle(`${company?.company_name ?? ''} — ${currentItem?.label ?? 'Dashboard'}`);

    const filteredCmd = flatItems.filter(
        (i) => i.label.toLowerCase().includes(cmdQuery.toLowerCase()) || i.group.toLowerCase().includes(cmdQuery.toLowerCase())
    );

    return (
        <div className="shell">
            <a href="#main-content" className="skip">
                Skip to content
            </a>
            <aside ref={sideRef} className="side">
                <div className="px-4 pt-4 pb-3 flex items-center justify-between gap-2 side__brand">
                    <div className="flex items-center gap-3 min-w-0">
                        <div className="brand-mark flip-ico">{companyInitial}</div>
                        <div className="rail-hide min-w-0">
                            <div
                                className="text-[15px] font-bold tracking-tight truncate"
                                style={{ color: 'var(--ink)' }}
                                title={company?.company_name}
                            >
                                {company?.company_name}
                            </div>
                            <div className="text-[11px] font-semibold truncate" style={{ color: 'var(--muted)' }}>
                                {company?.pan_number ? `PAN ${company.pan_number}` : 'No PAN entered'}
                            </div>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={handleToggleRail}
                        title={isRail ? 'Expand sidebar' : 'Collapse sidebar'}
                        className="ibtn ibtn--sm rail-hide"
                    >
                        <PanelLeftClose className="w-4 h-4" />
                    </button>
                </div>

                {isRail && (
                    <div className="px-4 pb-2 flex justify-center">
                        <button type="button" onClick={handleToggleRail} title="Expand sidebar" className="ibtn ibtn--sm">
                            <PanelLeftOpen className="w-4 h-4" />
                        </button>
                    </div>
                )}

                <div className="px-3.5 pb-3">
                    <button type="button" onClick={() => setCmdOpen(true)} className="side__search w-full">
                        <span className="flex items-center gap-2.5 min-w-0">
                            <Search className="w-4 h-4 flip-ico shrink-0" />
                            <span className="rail-hide truncate">Jump to…</span>
                        </span>
                        <span className="kbd rail-hide">⌘K</span>
                    </button>
                </div>

                <nav ref={navScrollRef} onScroll={handleSideScroll} className="side__scroll flex-1 overflow-y-auto px-3 pb-4">
                    <div ref={snavRef} className="snav relative">
                        <div ref={pillRef} className="snav__pill" />
                        <div className="space-y-4">
                            {navGroups.map((group) => {
                                const visible = group.items.filter(canOpen);
                                if (visible.length === 0) return null;
                                return (
                                    <div key={group.title}>
                                        <div className="side__group-label">{group.title}</div>
                                        <div className="space-y-0.5">
                                            {visible.map((item) => {
                                                const Icon = item.icon;
                                                return (
                                                    <NavLink
                                                        key={item.to}
                                                        to={item.to}
                                                        end={item.to === '/'}
                                                        title={item.label}
                                                        className="snav__item"
                                                    >
                                                        <Icon className="flip-ico" />
                                                        <span className="rail-hide truncate">{item.label}</span>
                                                    </NavLink>
                                                );
                                            })}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </nav>

                <div className="p-3 border-t" style={{ borderColor: 'var(--line)' }}>
                    <div className="rail-hide px-2 mb-3">
                        <div className="flex items-center justify-between text-[11px] font-semibold mb-1.5" style={{ color: 'var(--muted)' }}>
                            <span>{fiscalYear ? `FY ${fiscalYear.code} BS` : 'No active fiscal year'}</span>
                            <span>{todayBs?.month_name}</span>
                        </div>
                        {fiscalYear && (
                            <div
                                className="meter"
                                role="meter"
                                aria-label="Fiscal year elapsed"
                                aria-valuenow={yearPercent}
                                aria-valuemin={0}
                                aria-valuemax={100}
                            >
                                <div className="meter__fill" style={{ width: `${yearPercent}%` }} />
                            </div>
                        )}
                    </div>

                    <div
                        className="flex items-center justify-between gap-2 p-2 rounded-[11px]"
                        style={{ background: 'var(--card-2)' }}
                    >
                        <div className="flex items-center gap-2.5 min-w-0">
                            <div
                                className="w-8 h-8 rounded-full flex items-center justify-center text-xs font-bold flip-ico shrink-0"
                                style={{ background: 'var(--accent-soft)', color: 'var(--accent-text)' }}
                            >
                                {user?.name.slice(0, 2).toUpperCase()}
                            </div>
                            <div className="rail-hide min-w-0">
                                <div className="text-[13px] font-semibold truncate" style={{ color: 'var(--ink)' }}>
                                    {user?.name}
                                </div>
                                <div className="text-[11px] font-medium truncate" style={{ color: 'var(--muted)' }}>
                                    {user?.roles.map((r) => r.name).join(', ')}
                                </div>
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={() => setAccountOpen(true)}
                            title="My account and password"
                            className="ibtn ibtn--sm rail-hide"
                        >
                            <CircleUser className="w-3.5 h-3.5" />
                        </button>
                        <button type="button" onClick={() => logout()} title="Sign out" className="ibtn ibtn--sm rail-hide">
                            <LogOut className="w-3.5 h-3.5" />
                        </button>
                    </div>
                </div>
            </aside>

            <div ref={mainRef} className="main-wrap">
                <header ref={topRef} className={`top no-print ${stuck ? 'is-stuck' : ''}`}>
                    <div className="flex items-center gap-2.5 text-[13.5px] font-semibold min-w-0 top__anim">
                        <div className="brand-mark sm:hidden" style={{ width: 30, height: 30, fontSize: 13, borderRadius: 9 }}>
                            {companyInitial}
                        </div>
                        <CompanySwitcher />
                        <ChevronRight className="w-3.5 h-3.5 hidden sm:inline shrink-0" style={{ color: 'var(--muted)' }} />
                        <span style={{ color: 'var(--muted)' }} className="hidden sm:inline">
                            {currentItem?.group ?? 'Overview'}
                        </span>
                        <ChevronRight className="w-3.5 h-3.5 hidden sm:inline" style={{ color: 'var(--muted)' }} />
                        <span className="hidden sm:inline truncate" style={{ color: 'var(--ink)' }}>
                            {currentItem?.label ?? 'Dashboard'}
                        </span>
                    </div>

                    <div className="flex items-center gap-2.5">
                        <div className="clockpill hidden! lg:inline-flex! top__anim">
                            <span className="live-dot" />
                            <span>{todayBs ? `${todayBs.label}` : todayAd}</span>
                            <span style={{ color: 'var(--muted)' }}>•</span>
                            <span style={{ color: 'var(--muted)' }}>{nowTime}</span>
                        </div>

                        <button
                            type="button"
                            onClick={handleToggleTheme}
                            title={theme === 'dark' ? 'Light mode' : 'Dark mode'}
                            className="ibtn top__anim"
                        >
                            {theme === 'dark' ? <Sun className="w-4 h-4" /> : <Moon className="w-4 h-4" />}
                        </button>

                        <button
                            type="button"
                            onClick={() => setAccountOpen(true)}
                            title="My account and password"
                            className="ibtn xl:hidden! top__anim"
                        >
                            <CircleUser className="w-4 h-4" />
                        </button>

                        {hasPermission('sales.create') && (
                            <button
                                type="button"
                                onClick={() => navigate('/sales')}
                                className="btn btn--primary top__anim"
                            >
                                <Plus className="w-4 h-4" />
                                <span className="hidden sm:inline">New Invoice</span>
                            </button>
                        )}
                    </div>
                </header>

                <main id="main-content" className="content">
                    <LinkedCompanyNotice />
                    <PlanNotice />
                    <div ref={pageRef}>
                        <Outlet />
                    </div>
                </main>
            </div>

            {/* Mobile bottom bar */}
            <nav ref={mobRef} className="mobbar">
                <div ref={mobPillRef} className="mobbar__pill" />
                {[
                    { to: '/', label: 'Home', icon: LayoutDashboard },
                    { to: '/sales', label: 'Sales', icon: Receipt },
                    { to: '/purchases', label: 'Bills', icon: FileSpreadsheet },
                    { to: '/payments', label: 'Payments', icon: Wallet },
                    { to: '/vat-reports', label: 'VAT', icon: Scale },
                ].map((item) => {
                    const Icon = item.icon;
                    return (
                        <NavLink key={item.to} to={item.to} end={item.to === '/'} className="mobbar__item">
                            <Icon className="w-5 h-5" />
                            <span>{item.label}</span>
                        </NavLink>
                    );
                })}
            </nav>

            {/* Command Palette */}
            {cmdOpen && (
                <>
                    <div ref={cmdScrimRef} className="scrim" onClick={() => setCmdOpen(false)} />
                    <div ref={cmdPanelRef} className="cmd-panel" role="dialog" aria-label="Jump to module">
                        <div className="p-3 border-b flex items-center gap-2" style={{ borderColor: 'var(--line)' }}>
                            <Search className="w-4 h-4 ml-1" style={{ color: 'var(--muted)' }} />
                            <input
                                autoFocus
                                value={cmdQuery}
                                onChange={(e) => setCmdQuery(e.target.value)}
                                placeholder="Jump to any accounting module, register, or report..."
                                className="flex-1 bg-transparent text-sm focus:outline-none"
                                style={{ color: 'var(--ink)' }}
                            />
                            <button type="button" onClick={() => setCmdOpen(false)} className="ibtn ibtn--sm">
                                <X className="w-4 h-4" />
                            </button>
                        </div>
                        <div className="max-h-80 overflow-y-auto p-2 space-y-0.5">
                            {filteredCmd.map((item) => {
                                const Icon = item.icon;
                                return (
                                    <button
                                        key={item.to}
                                        type="button"
                                        onClick={() => {
                                            navigate(item.to);
                                            setCmdOpen(false);
                                            setCmdQuery('');
                                        }}
                                        className="w-full px-3 py-2.5 rounded-[9px] flex items-center justify-between text-left text-[13.5px] font-semibold hover:bg-[var(--card-2)] cursor-pointer"
                                        style={{ color: 'var(--ink)' }}
                                    >
                                        <span className="flex items-center gap-3">
                                            <Icon className="w-4 h-4" />
                                            <span>{item.label}</span>
                                        </span>
                                        <span className="text-[11px]" style={{ color: 'var(--muted)' }}>
                                            {item.group}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                </>
            )}

            {accountOpen && <AccountDialog onClose={() => setAccountOpen(false)} />}
        </div>
    );
}
