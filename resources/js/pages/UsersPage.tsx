import React, { useEffect, useState } from 'react';
import { PageHeader } from '../components/PageHeader';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { Role, User } from '../types';

export function UsersPage() {
    const { hasPermission } = useAuth();
    const canManage = hasPermission('users.manage');
    const [users, setUsers] = useState<User[]>([]);
    const [roles, setRoles] = useState<Role[]>([]);
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [resetUserTarget, setResetUserTarget] = useState<User | null>(null);
    const [resetPassword, setResetPassword] = useState('');
    const [resetConfirm, setResetConfirm] = useState('');
    const [resetError, setResetError] = useState<string | null>(null);
    const [resetSaving, setResetSaving] = useState(false);
    const [form, setForm] = useState({
        name: '',
        email: '',
        phone: '',
        designation: '',
        password: '',
        role_ids: [] as number[],
    });

    const load = () => {
        apiRequest<{ data: User[] }>('/users').then((r) => setUsers(r.data));
        apiRequest<{ data: Role[] }>('/roles').then((r) => setRoles(r.data));
    };

    useEffect(() => {
        load();
    }, []);

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        try {
            await apiRequest('/users', {
                method: 'POST',
                body: JSON.stringify(form),
            });
            setForm({ name: '', email: '', phone: '', designation: '', password: '', role_ids: [] });
            load();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to create user');
        }
    };

    const toggleActive = async (u: User) => {
        await apiRequest(`/users/${u.id}`, {
            method: 'PUT',
            body: JSON.stringify({ is_active: !u.is_active }),
        });
        load();
    };

    const openResetModal = (u: User) => {
        setResetUserTarget(u);
        setResetPassword('');
        setResetConfirm('');
        setResetError(null);
    };

    const submitResetPassword = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!resetUserTarget) return;
        setResetError(null);
        setMessage(null);
        if (resetPassword.length < 8) {
            setResetError('Password must be at least 8 characters.');
            return;
        }
        if (resetPassword !== resetConfirm) {
            setResetError('Password confirmation does not match.');
            return;
        }
        setResetSaving(true);
        try {
            await apiRequest(`/users/${resetUserTarget.id}`, {
                method: 'PUT',
                body: JSON.stringify({ password: resetPassword }),
            });
            setMessage(`Password updated for ${resetUserTarget.name} (${resetUserTarget.email}). Any other signed-in devices have been signed out.`);
            setResetUserTarget(null);
            setResetPassword('');
            setResetConfirm('');
        } catch (err) {
            setResetError(err instanceof ApiError ? err.message : 'Failed to reset password.');
        } finally {
            setResetSaving(false);
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Users, Roles & Permissions"
                subtitle="Internal staff accounts and role-based accounting authorizations."
            />

            {error && <div className="alert alert--bad">{error}</div>}

            {canManage && (
                <form onSubmit={handleCreate} className="card space-y-4">
                    <div className="chead mb-0">
                        <h2>Add Staff User</h2>
                        <p>Provision a new staff login with assigned role permissions.</p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                        <div className="md:col-span-3">
                            <label className="field-label">Full Name *</label>
                            <input
                                required
                                placeholder="e.g. Sita Sharma"
                                value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-3">
                            <label className="field-label">Work Email *</label>
                            <input
                                required
                                type="email"
                                placeholder="e.g. accounts@example.test"
                                value={form.email}
                                onChange={(e) => setForm({ ...form, email: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label">Designation</label>
                            <input
                                placeholder="e.g. Senior Accountant"
                                value={form.designation}
                                onChange={(e) => setForm({ ...form, designation: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label">Password (min 8) *</label>
                            <input
                                required
                                type="password"
                                placeholder="Minimum 8 chars"
                                value={form.password}
                                onChange={(e) => setForm({ ...form, password: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-2">
                            <label className="field-label">Role *</label>
                            <select
                                required
                                value={form.role_ids[0] ?? ''}
                                onChange={(e) => setForm({ ...form, role_ids: e.target.value ? [Number(e.target.value)] : [] })}
                                className="select w-full"
                            >
                                <option value="">Select Role</option>
                                {roles.map((r) => (
                                    <option key={r.id} value={r.id}>
                                        {r.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>
                    <button type="submit" className="btn btn--primary">
                        Create User
                    </button>
                </form>
            )}

            <section className="card card--flush">
                <div className="table-wrap">
                    {message && <div className="alert alert--good mb-3">{message}</div>}
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Email</th>
                                <th className="hide-sm">Designation</th>
                                <th className="hide-sm">Roles</th>
                                <th>Status</th>
                                <th className="text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {users.map((u) => (
                                <tr key={u.id}>
                                    <td className="m-main">{u.name}</td>
                                    <td className="muted m-sub">{u.email}</td>
                                    <td className="muted hide-sm">{u.designation ?? '—'}</td>
                                    <td className="m-end">{u.roles.map((r) => r.name).join(', ')}</td>
                                    <td className="m-tag">
                                        <button
                                            type="button"
                                            disabled={!canManage}
                                            onClick={() => toggleActive(u)}
                                            className={`pill cursor-pointer ${u.is_active ? 'pill--good' : 'pill--plain'}`}
                                        >
                                            {u.is_active ? 'Active' : 'Inactive'}
                                        </button>
                                    </td>
                                    <td className="text-right">
                                        {canManage && (
                                            <button
                                                type="button"
                                                onClick={() => openResetModal(u)}
                                                className="btn btn--sm"
                                            >
                                                Reset Password
                                            </button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>

            {resetUserTarget && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true" aria-labelledby="reset-password-title">
                    <div className="card w-full max-w-md space-y-4 p-5">
                        <div className="flex items-start justify-between gap-3">
                            <div>
                                <h3 id="reset-password-title" className="text-base font-semibold">
                                    Reset User Password
                                </h3>
                                <p className="muted text-xs">
                                    {resetUserTarget.name} ({resetUserTarget.email})
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setResetUserTarget(null)}
                                className="btn btn--sm"
                                aria-label="Close"
                            >
                                Cancel
                            </button>
                        </div>

                        {resetError && <div className="alert alert--bad">{resetError}</div>}

                        <form onSubmit={submitResetPassword} className="space-y-3">
                            <div>
                                <label className="label" htmlFor="reset-new-password">
                                    New Password
                                </label>
                                <input
                                    id="reset-new-password"
                                    type="password"
                                    className="input w-full"
                                    value={resetPassword}
                                    onChange={(e) => setResetPassword(e.target.value)}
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
                                    value={resetConfirm}
                                    onChange={(e) => setResetConfirm(e.target.value)}
                                    minLength={8}
                                    required
                                    autoComplete="new-password"
                                    placeholder="Re-enter password"
                                />
                            </div>
                            <div className="flex justify-end gap-2 pt-2">
                                <button type="button" onClick={() => setResetUserTarget(null)} className="btn btn--sm">
                                    Cancel
                                </button>
                                <button type="submit" disabled={resetSaving} className="btn btn--sm btn--primary">
                                    {resetSaving ? 'Updating...' : 'Update Password'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}
