import React, { useState } from 'react';
import { apiRequest, ApiError } from '../lib/api';
import { CompanyPerson } from '../types';
import { Dialog } from './Dialog';

interface ResetPasswordDialogProps {
    person: CompanyPerson;
    onClose: () => void;
    onSaved: () => void;
}

export function ResetPasswordDialog({ person, onClose, onSaved }: ResetPasswordDialogProps) {
    const [password, setPassword] = useState('');
    const [confirm, setConfirm] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        if (password.length < 8) {
            setError('Password must be at least 8 characters.');
            return;
        }
        if (password !== confirm) {
            setError('Password confirmation does not match.');
            return;
        }
        setSaving(true);
        try {
            await apiRequest(`/users/${person.id}`, {
                method: 'PUT',
                body: JSON.stringify({ password }),
            });
            onSaved();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to reset password.');
            setSaving(false);
        }
    };

    return (
        <Dialog title="Reset User Password" subtitle={`${person.name} (${person.email})`} onClose={onClose}>
            {error && (
                <div role="alert" className="alert alert--bad">
                    {error}
                </div>
            )}
            <form onSubmit={handleSubmit} className="space-y-3">
                <div>
                    <label className="label" htmlFor="reset-new-password">
                        New Password
                    </label>
                    <input
                        id="reset-new-password"
                        type="password"
                        className="input w-full"
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        minLength={8}
                        required
                        autoComplete="new-password"
                        placeholder="Minimum 8 characters"
                    />
                </div>
                <div>
                    <label className="label" htmlFor="reset-confirm-password">
                        Confirm Password
                    </label>
                    <input
                        id="reset-confirm-password"
                        type="password"
                        className="input w-full"
                        value={confirm}
                        onChange={(e) => setConfirm(e.target.value)}
                        minLength={8}
                        required
                        autoComplete="new-password"
                        placeholder="Re-enter password"
                    />
                </div>
                <div className="flex justify-end gap-2 pt-2">
                    <button type="button" onClick={onClose} className="btn btn--sm">
                        Cancel
                    </button>
                    <button type="submit" disabled={saving} className="btn btn--sm btn--primary">
                        {saving ? 'Updating...' : 'Update Password'}
                    </button>
                </div>
            </form>
        </Dialog>
    );
}
