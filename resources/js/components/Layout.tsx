import React, { useEffect, useMemo, useRef, useState } from 'react';
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';
import {
    Banknote,
    BookOpen,
    Building2,
    CalendarRange,
    ChevronRight,
    Clock,
    FileCheck2,
    FileSpreadsheet,
    FileUp,
    HandCoins,
    KeyRound,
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
    ShieldCheck,
    ShoppingBag,
    Sun,
    UserCheck,
    Users,
    Wallet,
    X,
} from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { adToBs } from '../lib/bikramSambat';
import {
    animateCmdOpen,
    animatePageEnter,
    animateShellIntro,
    animateThemeSwitch,
    movePill,
    toggleRailWithFlip,
} from '../lib/motion';
import { CompanySetting } from '../types';

interface NavItem {
    to: string;
    label: string;
    icon: React.ComponentType<{ className?: string }>;
    permission?: string;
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
        ],
    },
];

export function Layout() {
    const { user, logout, hasPermission } = useAuth();
    const location = useLocation();
    const navigate = useNavigate();

    const [company, setCompany] = useState<CompanySetting | null>(null);
    const [isRail, setIsRail] = useState(() => document.documentElement.classList.contains('is-rail'));
    const [theme, setTheme] = useState<'light' | 'dark'>(() =>
        document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'
    );
    const [stuck, setStuck] = useState(false);
    const [cmdOpen, setCmdOpen] = useState(false);
    const [cmdQuery, setCmdQuery] = useState('');
    const [pwModalOpen, setPwModalOpen] = useState(false);
    const [pwCurrent, setPwCurrent] = useState('');
    const [pwNew, setPwNew] = useState('');
    const [pwConfirm, setPwConfirm] = useState('');
    const [pwSaving, setPwSaving] = useState(false);
    const [pwError, setPwError] = useState<string | null>(null);
    const [pwSuccess, setPwSuccess] = useState<string | null>(null);

    const openChangePassword = () => {
        setPwCurrent('');
        setPwNew('');
        setPwConfirm('');
        setPwError(null);
        setPwSuccess(null);
        setPwModalOpen(true);
    };

    const submitChangePassword = async (e: React.FormEvent) => {
        e.preventDefault();
        setPwError(null);
        setPwSuccess(null);
        if (pwNew.length < 8) {
            setPwError('New password must be at least 8 characters.');
            return;
        }
        if (pwNew !== pwConfirm) {
            setPwError('Password confirmation does not match.');
            return;
        }
        setPwSaving(true);
        try {
            await apiRequest('/auth/change-password', {
                method: 'POST',
                body: JSON.stringify({
                    current_password: pwCurrent,
                    password: pwNew,
                    password_confirmation: pwConfirm,
                }),
            });
            setPwSuccess('Your password has been updated. Your other devices have been signed out.');
            setPwCurrent('');
            setPwNew('');
            setPwConfirm('');
        } catch (err) {
            setPwError(err instanceof ApiError ? err.message : 'Failed to change password.');
        } finally {
            setPwSaving(false);
        }
    };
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

    const flatItems = useMemo(
        () =>
            navGroups.flatMap((g) =>
                g.items
                    .filter((it) => !it.permission || hasPermission(it.permission))
                    .map((it) => ({ ...it, group: g.title }))
            ),
        [user]
    );

    const todayAd = new Date().toISOString().slice(0, 10);
    const todayBs = adToBs(todayAd);

    useEffect(() => {
        if (hasPermission('settings.view')) {
            apiRequest<{ data: CompanySetting }>('/company-settings')
                .then((res) => setCompany(res.data))
                .catch(() => {});
        }
    }, [user]);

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
                        <div className="brand-mark flip-ico">E</div>
                        <div className="rail-hide min-w-0">
                            <div className="text-[15px] font-bold tracking-tight truncate" style={{ color: 'var(--ink)' }}>
                                Enova Tech
                            </div>
                            <div className="text-[11px] font-semibold truncate" style={{ color: 'var(--muted)' }}>
                                {company?.pan_number ? `PAN ${company.pan_number}` : 'Internal ERP'}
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
                                const visible = group.items.filter((item) => !item.permission || hasPermission(item.permission));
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
                            <span>FY {company?.active_fiscal_year?.code ?? '2083/84'} BS</span>
                            <span>{todayBs?.month_name ?? 'Mangsir'}</span>
                        </div>
                        <div className="meter" role="meter" aria-valuenow={65} aria-valuemin={0} aria-valuemax={100}>
                            <div className="meter__fill" style={{ width: '65%' }} />
                        </div>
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
                                {user?.name?.slice(0, 2).toUpperCase() ?? 'EN'}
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
                        <button type="button" onClick={openChangePassword} title="Change password" className="ibtn ibtn--sm rail-hide">
                            <KeyRound className="w-3.5 h-3.5" />
                        </button>
                        <button type="button" onClick={() => logout()} title="Sign out" className="ibtn ibtn--sm rail-hide">
                            <LogOut className="w-3.5 h-3.5" />
                        </button>
                    </div>
                </div>
            </aside>

            <div ref={mainRef} className="main-wrap">
                <header ref={topRef} className={`top ${stuck ? 'is-stuck' : ''}`}>
                    <div className="flex items-center gap-2.5 text-[13.5px] font-semibold min-w-0 top__anim">
                        <div className="brand-mark sm:hidden" style={{ width: 30, height: 30, fontSize: 13, borderRadius: 9 }}>
                            E
                        </div>
                        <span style={{ color: 'var(--muted)' }} className="hidden sm:inline">
                            {currentItem?.group ?? 'Overview'}
                        </span>
                        <ChevronRight className="w-3.5 h-3.5 hidden sm:inline" style={{ color: 'var(--muted)' }} />
                        <span className="truncate" style={{ color: 'var(--ink)' }}>
                            {currentItem?.label ?? 'Dashboard'}
                        </span>
                    </div>

                    <div className="flex items-center gap-2.5">
                        <div className="clockpill hidden md:inline-flex top__anim">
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

            {pwModalOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true" aria-labelledby="change-password-title">
                    <div className="card w-full max-w-md space-y-4 p-5">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <h3 id="change-password-title" className="text-base font-semibold">
                                    Change My Password
                                </h3>
                                <p className="muted text-xs">
                                    Update your login credentials for {user?.email ?? 'your account'}.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setPwModalOpen(false)}
                                className="ibtn ibtn--sm"
                                aria-label="Close"
                            >
                                <X className="w-3.5 h-3.5" />
                            </button>
                        </div>

                        {pwError && <div className="alert alert--bad">{pwError}</div>}
                        {pwSuccess && <div className="alert alert--good">{pwSuccess}</div>}

                        <form onSubmit={submitChangePassword} className="space-y-3">
                            <div>
                                <label className="label" htmlFor="current-password">
                                    Current Password
                                </label>
                                <input
                                    id="current-password"
                                    type="password"
                                    className="input w-full"
                                    value={pwCurrent}
                                    onChange={(e) => setPwCurrent(e.target.value)}
                                    required
                                    autoComplete="current-password"
                                />
                            </div>
                            <div>
                                <label className="label" htmlFor="my-new-password">
                                    New Password
                                </label>
                                <input
                                    id="my-new-password"
                                    type="password"
                                    className="input w-full"
                                    value={pwNew}
                                    onChange={(e) => setPwNew(e.target.value)}
                                    minLength={8}
                                    required
                                    autoComplete="new-password"
                                    placeholder="Minimum 8 characters"
                                />
                            </div>
                            <div>
                                <label className="label" htmlFor="my-confirm-password">
                                    Confirm New Password
                                </label>
                                <input
                                    id="my-confirm-password"
                                    type="password"
                                    className="input w-full"
                                    value={pwConfirm}
                                    onChange={(e) => setPwConfirm(e.target.value)}
                                    minLength={8}
                                    required
                                    autoComplete="new-password"
                                />
                            </div>
                            <div className="flex justify-end gap-2 pt-2">
                                <button type="button" onClick={() => setPwModalOpen(false)} className="btn btn--sm">
                                    Close
                                </button>
                                <button type="submit" disabled={pwSaving} className="btn btn--sm btn--primary">
                                    {pwSaving ? 'Saving...' : 'Change Password'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}
