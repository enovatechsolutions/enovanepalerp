import React, { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Lock } from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { ApiError } from '../lib/api';

export function LoginPage() {
    const { login } = useAuth();
    const navigate = useNavigate();
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [submitting, setSubmitting] = useState(false);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setSubmitting(true);
        try {
            await login(email, password);
            navigate('/');
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Unable to sign in.');
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="min-h-screen flex items-center justify-center p-4" style={{ background: 'var(--bg)' }}>
            <div className="w-full max-w-md card p-8">
                <div className="flex items-center gap-3 mb-6">
                    <div className="brand-mark">
                        <Lock className="w-4 h-4" />
                    </div>
                    <div>
                        <h1 className="text-[20px] font-bold tracking-tight" style={{ color: 'var(--ink)' }}>
                            Enova Tech Solution
                        </h1>
                        <p className="text-[12.5px] font-medium" style={{ color: 'var(--muted)' }}>
                            Internal Business & Accounting System
                        </p>
                    </div>
                </div>

                {error && (
                    <div
                        className="mb-4 rounded-[11px] px-4 py-3 text-sm font-medium"
                        style={{ background: 'var(--bad-soft)', color: 'var(--bad)' }}
                    >
                        {error}
                    </div>
                )}

                <form onSubmit={handleSubmit} className="space-y-4">
                    <div>
                        <label className="block text-[12.5px] font-semibold mb-1.5" style={{ color: 'var(--ink-2)' }}>
                            Work Email
                        </label>
                        <input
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
                        <label className="block text-[12.5px] font-semibold mb-1.5" style={{ color: 'var(--ink-2)' }}>
                            Password
                        </label>
                        <input
                            type="password"
                            required
                            value={password}
                            onChange={(e) => setPassword(e.target.value)}
                            placeholder="Enter password"
                            className="input w-full"
                        />
                    </div>
                    <button type="submit" disabled={submitting} className="btn btn--primary w-full mt-2">
                        {submitting ? 'Signing in…' : 'Sign In'}
                    </button>
                </form>
            </div>
        </div>
    );
}
