import { useState } from 'react';
import { Hourglass, LogOut, RefreshCw } from 'lucide-react';
import { CompanyList } from '../components/CompanyList';
import { StartShell } from '../components/StartShell';
import { useAuth } from '../context/AuthContext';
import { ApiError } from '../lib/api';

/** In place of the app while the open company waits for approval, or was refused. */
export function PlanClosedPage() {
    const { company, companies, user, refreshSession, switchCompany, logout } = useAuth();
    const [checking, setChecking] = useState(false);
    const [answer, setAnswer] = useState<string | null>(null);

    const plan = company?.plan;
    if (!company || !plan) return null;

    const isRefused = plan.state === 'refused';

    const handleCheck = async () => {
        setChecking(true);
        setAnswer(null);
        try {
            await refreshSession();
            setAnswer('Nothing has changed yet.');
        } catch (err) {
            setAnswer(err instanceof ApiError ? err.message : 'The server cannot be reached. Check your connection.');
        } finally {
            setChecking(false);
        }
    };

    return (
        <StartShell
            icon={<Hourglass className="w-4 h-4" />}
            title={isRefused ? 'Not Approved' : 'Waiting for Approval'}
            subtitle={company.company_name}
        >
            <div className="space-y-4">
                {isRefused ? (
                    <div role="alert" className="alert alert--warn">
                        <p>This company was not approved.</p>
                        {plan.refusal_reason && <p className="mt-1 whitespace-pre-line">Reason: {plan.refusal_reason}</p>}
                    </div>
                ) : (
                    <p className="text-sm" style={{ color: 'var(--ink-2)' }}>
                        We check each new company before it can be used. We write to {user?.email} when yours is ready. Your free
                        trial starts on that day.
                    </p>
                )}
                {plan.contact_email && (
                    <p className="text-sm" style={{ color: 'var(--ink-2)' }}>
                        {isRefused ? 'To correct something, write to ' : 'Questions? Write to '}
                        <a href={`mailto:${plan.contact_email}`} className="underline">
                            {plan.contact_email}
                        </a>
                        .
                    </p>
                )}

                <button type="button" onClick={handleCheck} disabled={checking} className="btn btn--primary w-full">
                    <RefreshCw className="w-4 h-4" /> {checking ? 'Checking…' : 'Check Again'}
                </button>
                <p role="status" className="text-xs empty:hidden" style={{ color: 'var(--muted)' }}>
                    {answer}
                </p>

                {companies.length > 1 && (
                    <div className="pt-4 border-t space-y-2" style={{ borderColor: 'var(--line)' }}>
                        <p className="field-label">Your Companies</p>
                        <CompanyList onChoose={(companyId) => companyId !== company.id && switchCompany(companyId)} />
                    </div>
                )}
                <button type="button" onClick={() => logout()} className="btn w-full">
                    <LogOut className="w-4 h-4" /> Sign Out
                </button>
            </div>
        </StartShell>
    );
}
