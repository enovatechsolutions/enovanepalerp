import React, { useState } from 'react';
import { Link, Navigate, useLocation } from 'react-router-dom';
import { Lock } from 'lucide-react';
import { StartMessage, StartShell } from '../components/StartShell';
import { useAuth } from '../context/AuthContext';
import { ApiError } from '../lib/api';
import { localPath } from '../lib/links';
import { signupIsOpen } from '../lib/signup';

export function LoginPage() {
    const { user, loading, login } = useAuth();
    const location = useLocation();
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [submitting, setSubmitting] = useState(false);

    if (loading) {
        return <StartMessage>Loading…</StartMessage>;
    }
    if (user) {
        return <Navigate to={localPath(location.state?.from)} replace />;
    }

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setSubmitting(true);
        try {
            await login(email, password);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Unable to sign in.');
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <StartShell icon={<Lock className="w-4 h-4" />} title="Enova ERP" subtitle="Business & Accounting System">
            {error && (
                <div role="alert" className="alert alert--bad mb-4">
                    {error}
                </div>
            )}

            <form onSubmit={handleSubmit} className="space-y-4">
                <div>
                    <label
                        htmlFor="login-email"
                        className="block text-[12.5px] font-semibold mb-1.5"
                        style={{ color: 'var(--ink-2)' }}
                    >
                        Work Email
                    </label>
                    <input
                        id="login-email"
                        type="email"
                        required
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                        placeholder="you@company.com"
                        autoComplete="email"
                        className="input w-full"
                    />
                </div>
                <div>
                    <label
                        htmlFor="login-password"
                        className="block text-[12.5px] font-semibold mb-1.5"
                        style={{ color: 'var(--ink-2)' }}
                    >
                        Password
                    </label>
                    <input
                        id="login-password"
                        type="password"
                        required
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        placeholder="Enter password"
                        autoComplete="current-password"
                        className="input w-full"
                    />
                </div>
                <button type="submit" disabled={submitting} className="btn btn--primary w-full mt-2">
                    {submitting ? 'Signing in…' : 'Sign In'}
                </button>
                {signupIsOpen && (
                    <Link to="/signup" className="btn w-full">
                        Create an Account for a New Company
                    </Link>
                )}
            </form>
        </StartShell>
    );
}
