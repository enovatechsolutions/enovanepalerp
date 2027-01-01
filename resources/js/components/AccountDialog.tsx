import React, { useState } from 'react';
import { LogOut } from 'lucide-react';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { Dialog } from './Dialog';

export function AccountDialog({ onClose }: { onClose: () => void }) {
    const { user, logout, refreshSession } = useAuth();

    const [name, setName] = useState(user?.name ?? '');
    const [nameSaving, setNameSaving] = useState(false);
    const [nameError, setNameError] = useState<string | null>(null);
    const [nameSuccess, setNameSuccess] = useState<string | null>(null);

    const [pwCurrent, setPwCurrent] = useState('');
    const [pwNew, setPwNew] = useState('');
    const [pwConfirm, setPwConfirm] = useState('');
    const [pwSaving, setPwSaving] = useState(false);
    const [pwError, setPwError] = useState<string | null>(null);
    const [pwSuccess, setPwSuccess] = useState<string | null>(null);

    const submitName = async (e: React.FormEvent) => {
        e.preventDefault();
        setNameError(null);
        setNameSuccess(null);
        setNameSaving(true);
        try {
            await apiRequest('/auth/profile', { method: 'PUT', body: JSON.stringify({ name }) });
            setNameSuccess('Your name has been updated.');
            await refreshSession().catch(() => {});
        } catch (err) {
            setNameError(err instanceof ApiError ? err.message : 'Failed to update your name.');
        } finally {
            setNameSaving(false);
        }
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

    return (
        <Dialog
            title="My Account"
            subtitle={`Signed in as ${user?.email ?? 'your account'}. Your name and password are the same in all your companies.`}
            onClose={onClose}
        >
            {nameError && (
                <div role="alert" className="alert alert--bad">
                    {nameError}
                </div>
            )}
            {nameSuccess && (
                <div role="status" className="alert alert--good">
                    {nameSuccess}
                </div>
            )}
            <form onSubmit={submitName}>
                <label className="label" htmlFor="my-name">
                    Full Name
                </label>
                <div className="flex gap-2">
                    <input
                        id="my-name"
                        className="input flex-1 min-w-0"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        maxLength={150}
                        required
                        autoComplete="name"
                    />
                    <button type="submit" disabled={nameSaving || name.trim() === user?.name} className="btn">
                        {nameSaving ? 'Saving...' : 'Save Name'}
                    </button>
                </div>
            </form>

            <form onSubmit={submitChangePassword} className="space-y-3 pt-4 border-t" style={{ borderColor: 'var(--line)' }}>
                <h4 className="text-sm font-semibold">Change My Password</h4>
                {pwError && (
                    <div role="alert" className="alert alert--bad">
                        {pwError}
                    </div>
                )}
                {pwSuccess && (
                    <div role="status" className="alert alert--good">
                        {pwSuccess}
                    </div>
                )}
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
                <div className="flex justify-end">
                    <button type="submit" disabled={pwSaving} className="btn btn--sm btn--primary">
                        {pwSaving ? 'Saving...' : 'Change Password'}
                    </button>
                </div>
            </form>

            <div className="flex justify-between gap-2 pt-4 border-t" style={{ borderColor: 'var(--line)' }}>
                <button type="button" onClick={() => logout()} className="btn btn--sm">
                    <LogOut className="w-3.5 h-3.5" /> Sign Out
                </button>
                <button type="button" onClick={onClose} className="btn btn--sm">
                    Close
                </button>
            </div>
        </Dialog>
    );
}
