import React, { useState } from 'react';
import { UserPlus } from 'lucide-react';
import { Link, Navigate } from 'react-router-dom';
import { StartMessage, StartShell } from '../components/StartShell';
import { useAuth } from '../context/AuthContext';
import { ApiError, publicRequest } from '../lib/api';
import { cloudTrialDays, signupIsOpen } from '../lib/signup';

export function SignupPage() {
    const { user, loading } = useAuth();
    const [email, setEmail] = useState('');
    const [sentTo, setSentTo] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [sending, setSending] = useState(false);

    if (loading) {
        return <StartMessage>Loading…</StartMessage>;
    }
    if (user || !signupIsOpen) {
        return <Navigate to="/login" replace />;
    }

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setSending(true);
        try {
            await publicRequest('/public/signup', { method: 'POST', body: JSON.stringify({ email }) });
            setSentTo(email);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'The server cannot be reached. Check your connection.');
        } finally {
            setSending(false);
        }
    };

    if (sentTo) {
        return (
            <StartShell icon={<UserPlus className="w-4 h-4" />} title="Check Your Email" subtitle={sentTo}>
                <div className="space-y-4">
                    <p role="status" className="text-sm" style={{ color: 'var(--ink-2)' }}>
                        We sent you an email. Open the link in it to create your company. It can take a few minutes to
                        arrive. Look in the spam folder too.
                    </p>
                    <button type="button" onClick={() => setSentTo(null)} className="btn w-full">
                        Use Another Email or Send Again
                    </button>
                    <Link to="/login" className="btn w-full">
                        Go to Sign In
                    </Link>
                </div>
            </StartShell>
        );
    }

    return (
        <StartShell
            icon={<UserPlus className="w-4 h-4" />}
            title="Create an Account"
            subtitle="For a new company. You become its administrator."
        >
            <form onSubmit={handleSubmit} className="space-y-4">
                {cloudTrialDays !== null && (
                    <p className="text-sm" style={{ color: 'var(--ink-2)' }}>
                        We check each new company first. Then you can use everything for {cloudTrialDays} days for free.
                    </p>
                )}
                {error && (
                    <div role="alert" className="alert alert--bad">
                        {error}
                    </div>
                )}
                <div>
                    <label className="field-label" htmlFor="signup-email">
                        Work Email *
                    </label>
                    <input
                        id="signup-email"
                        type="email"
                        required
                        maxLength={150}
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                        placeholder="you@company.com"
                        autoComplete="email"
                        className="input w-full"
                    />
                </div>
                <button type="submit" disabled={sending} className="btn btn--primary w-full mt-2">
                    {sending ? 'Sending…' : 'Send Confirmation Email'}
                </button>
                <Link to="/login" className="btn w-full">
                    I Have a Login
                </Link>
                <p className="text-xs" style={{ color: 'var(--muted)' }}>
                    Does your company use this app already? Then ask its administrator to add you.
                </p>
            </form>
        </StartShell>
    );
}
