import React, { createContext, useContext, useEffect, useState } from 'react';
import {
    apiRequest,
    ApiError,
    claimTab,
    COMPANY_LOST_EVENT,
    companyChangedSinceLoad,
    companyWasLost,
    getActiveCompanyId,
    getAuthToken,
    loseActiveCompany,
    makeActiveCompanyTheDefault,
    openCompanyInTab,
    rememberCompany,
    setActiveCompanyId,
    setAuthToken,
    SIGNED_OUT_EVENT,
    signInChangedElsewhere,
} from '../lib/api';
import { localPath } from '../lib/links';
import { CompanyOption, Session, SessionCompany, SignedInSession, User } from '../types';

interface AuthContextValue {
    user: User | null;
    /** The open company. While it is null, only the page to choose one is shown. */
    company: SessionCompany | null;
    companies: CompanyOption[];
    canCreateCompany: boolean;
    loading: boolean;
    /** Set when the session could not be read although the sign-in may still be good. */
    sessionError: string | null;
    /** True when the company that was open before is no longer available to this person. */
    companyLost: boolean;
    login: (email: string, password: string) => Promise<void>;
    logout: () => Promise<void>;
    /** Loads the whole app again, so that nothing of the previous company stays on the screen or in memory. */
    switchCompany: (companyId: string, path?: string) => void;
    /** Starts the app with a new sign-in, after an invitation was accepted or a company was created. */
    enterCompany: (session: SignedInSession) => void;
    refreshSession: () => Promise<void>;
    hasPermission: (slug: string) => boolean;
    isAdmin: boolean;
    isOperator: boolean;
}

const AuthContext = createContext<AuthContextValue | null>(null);

/** In a tab that somebody else used before, the server may answer with their company. With several companies, this person chooses. */
function companyToOpen(next: Session, samePerson: boolean): SessionCompany | null {
    return samePerson || next.companies.length < 2 ? next.company : null;
}

export function AuthProvider({ children }: { children: React.ReactNode }) {
    const [session, setSession] = useState<Session | null>(null);
    const [loading, setLoading] = useState(() => getAuthToken() !== null);
    const [sessionError, setSessionError] = useState<string | null>(null);
    const [companyLost, setCompanyLost] = useState(false);

    const refreshSession = async () => {
        const token = getAuthToken();
        const openCompanyId = getActiveCompanyId();
        const next = await apiRequest<Session>('/auth/me');

        // Somebody else has signed in meanwhile, or this tab is already on its way to another company.
        if (getAuthToken() !== token || companyChangedSinceLoad()) return;

        const samePerson = claimTab(next.user.id);
        const company = companyToOpen(next, samePerson);

        // The server falls back to the only company left. Opening that one without asking would put
        // somebody into other books without noticing.
        if (samePerson && openCompanyId && next.company?.id !== openCompanyId) {
            loseActiveCompany();
        }
        if (samePerson && companyWasLost()) {
            setCompanyLost(true);
            setSession({ ...next, company: null });
            return;
        }

        if (!openCompanyId || !samePerson) {
            openCompanyInTab(company?.id ?? null);
        }
        setSession({ ...next, company });
    };

    useEffect(() => {
        if (!getAuthToken()) return;
        refreshSession()
            .catch((err) => {
                if (err instanceof ApiError && err.status === 401) return;
                setSessionError(
                    err instanceof ApiError ? err.message : 'The server cannot be reached. Check your connection.'
                );
            })
            .finally(() => setLoading(false));
    }, []);

    useEffect(() => {
        const handleSignedOut = () => setSession(null);
        const handleCompanyLost = () => window.location.assign('/choose-company');
        const handleStorage = () => {
            if (signInChangedElsewhere()) window.location.reload();
        };
        const handlePageShow = (e: PageTransitionEvent) => {
            if (e.persisted && (signInChangedElsewhere() || companyChangedSinceLoad())) window.location.reload();
        };
        window.addEventListener(SIGNED_OUT_EVENT, handleSignedOut);
        window.addEventListener(COMPANY_LOST_EVENT, handleCompanyLost);
        window.addEventListener('storage', handleStorage);
        window.addEventListener('pageshow', handlePageShow);
        return () => {
            window.removeEventListener(SIGNED_OUT_EVENT, handleSignedOut);
            window.removeEventListener(COMPANY_LOST_EVENT, handleCompanyLost);
            window.removeEventListener('storage', handleStorage);
            window.removeEventListener('pageshow', handlePageShow);
        };
    }, []);

    // Only the tab in use sets the default, and only once it is known that the company is open to this person.
    const openCompany = session?.company?.id;
    useEffect(() => {
        if (!openCompany) return;
        if (document.hasFocus()) makeActiveCompanyTheDefault();
        window.addEventListener('focus', makeActiveCompanyTheDefault);
        return () => window.removeEventListener('focus', makeActiveCompanyTheDefault);
    }, [openCompany]);

    const login = async (email: string, password: string) => {
        const next = await apiRequest<SignedInSession>('/auth/login', {
            method: 'POST',
            body: JSON.stringify({ email, password, device_name: 'enova-erp-web' }),
        });
        const company = companyToOpen(next, claimTab(next.user.id));
        setAuthToken(next.token);
        setActiveCompanyId(company?.id ?? null);
        setSessionError(null);
        setCompanyLost(false);
        setSession({ ...next, company });
    };

    const logout = async () => {
        try {
            await apiRequest('/auth/logout', { method: 'POST' });
        } catch {
            // The sign-in is removed from this browser even when the server does not answer.
        }
        setAuthToken(null);
        setActiveCompanyId(null);
        window.location.assign('/login');
    };

    const switchCompany = (companyId: string, path = '/') => {
        rememberCompany(companyId);
        window.location.assign(localPath(path));
    };

    const enterCompany = (next: SignedInSession) => {
        setAuthToken(next.token);
        claimTab(next.user.id);
        rememberCompany(next.company?.id ?? null);
        window.location.assign('/');
    };

    const user = session?.user ?? null;
    const isAdmin = user?.roles.some((r) => r.slug === 'admin') ?? false;

    const hasPermission = (slug: string) => {
        if (!user) return false;
        if (isAdmin) return true;
        return user.permissions.includes(slug);
    };

    return (
        <AuthContext.Provider
            value={{
                user,
                company: session?.company ?? null,
                companies: session?.companies ?? [],
                canCreateCompany: session?.can_create_company ?? false,
                loading,
                sessionError,
                companyLost,
                login,
                logout,
                switchCompany,
                enterCompany,
                refreshSession,
                hasPermission,
                isAdmin,
                isOperator: session?.is_operator ?? false,
            }}
        >
            {children}
        </AuthContext.Provider>
    );
}

export function useAuth() {
    const ctx = useContext(AuthContext);
    if (!ctx) throw new Error('useAuth must be used inside AuthProvider');
    return ctx;
}
