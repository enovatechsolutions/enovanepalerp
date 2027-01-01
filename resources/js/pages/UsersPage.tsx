import React, { useEffect, useState } from 'react';
import { EditPersonDialog } from '../components/EditPersonDialog';
import { InvitationLinkCard } from '../components/InvitationLinkCard';
import { PageHeader } from '../components/PageHeader';
import { ResetPasswordDialog } from '../components/ResetPasswordDialog';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { CompanyPerson, NewInvitation, OpenInvitation, Role } from '../types';

const EMPTY_FORM = { name: '', email: '', phone: '', designation: '', password: '', role_ids: [] as number[] };

export function UsersPage() {
    const { user, company, hasPermission, refreshSession } = useAuth();
    const canManage = hasPermission('users.manage');
    const companyName = company?.company_name ?? '';
    const [people, setPeople] = useState<CompanyPerson[]>([]);
    const [roles, setRoles] = useState<Role[]>([]);
    const [invitations, setInvitations] = useState<OpenInvitation[]>([]);
    const [newInvitation, setNewInvitation] = useState<NewInvitation | null>(null);
    const [editTarget, setEditTarget] = useState<CompanyPerson | null>(null);
    const [resetTarget, setResetTarget] = useState<CompanyPerson | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [message, setMessage] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    const [form, setForm] = useState(EMPTY_FORM);

    const showError = (err: unknown, fallback: string) => setError(err instanceof ApiError ? err.message : fallback);

    const load = async () => {
        try {
            const [peopleRes, rolesRes, invitationsRes] = await Promise.all([
                apiRequest<{ data: CompanyPerson[] }>('/users'),
                apiRequest<{ data: Role[] }>('/roles'),
                apiRequest<{ data: OpenInvitation[] }>('/company-invitations'),
            ]);
            setPeople(peopleRes.data);
            setRoles(rolesRes.data);
            setInvitations(invitationsRes.data);
        } catch (err) {
            showError(err, 'Failed to load the users');
        }
    };

    useEffect(() => {
        load();
    }, []);

    /** A change of the own row can change the own menu and rights, which come from the session. */
    const reloadAfterChangeOf = (person: CompanyPerson) => {
        load();
        if (person.id === user?.id) {
            refreshSession().catch(() => {});
        }
    };

    const clearMessages = () => {
        setError(null);
        setMessage(null);
    };

    const handleCreate = async (e: React.FormEvent) => {
        e.preventDefault();
        clearMessages();
        setNewInvitation(null);
        setSaving(true);
        try {
            const res = await apiRequest<{ data: CompanyPerson | null; invitation: NewInvitation | null }>('/users', {
                method: 'POST',
                body: JSON.stringify({ ...form, password: form.password || null }),
            });
            setForm(EMPTY_FORM);
            setNewInvitation(res.invitation);
            if (res.data) {
                setMessage(`${res.data.name} can now sign in to ${companyName}.`);
            }
            load();
        } catch (err) {
            showError(err, 'Failed to create user');
        } finally {
            setSaving(false);
        }
    };

    const toggleActive = async (person: CompanyPerson) => {
        const question =
            person.id === user?.id
                ? `Block yourself in ${companyName}? You lose access to this company at once.`
                : `Block ${person.name} in ${companyName}? The person loses access to this company at once.`;
        if (person.is_active && !window.confirm(question)) return;
        clearMessages();
        try {
            await apiRequest(`/users/${person.id}`, {
                method: 'PUT',
                body: JSON.stringify({ is_active: !person.is_active }),
            });
            reloadAfterChangeOf(person);
        } catch (err) {
            showError(err, 'Failed to change the access');
        }
    };

    const cancelInvitation = async (invitation: OpenInvitation) => {
        if (!window.confirm(`Cancel the invitation for ${invitation.email}? The link stops working.`)) return;
        clearMessages();
        try {
            await apiRequest(`/company-invitations/${invitation.id}`, { method: 'DELETE' });
            if (newInvitation?.id === invitation.id) {
                setNewInvitation(null);
            }
            setMessage(`The invitation for ${invitation.email} was cancelled.`);
            load();
        } catch (err) {
            showError(err, 'Failed to cancel the invitation');
        }
    };

    return (
        <div className="space-y-6">
            <PageHeader
                title="Users, Roles & Permissions"
                subtitle={`Staff of ${companyName} and their role-based accounting authorizations.`}
            />

            {message && (
                <div role="status" className="alert alert--good">
                    {message}
                </div>
            )}
            {error && (
                <div role="alert" className="alert alert--bad">
                    {error}
                </div>
            )}

            {newInvitation && <InvitationLinkCard invitation={newInvitation} onClose={() => setNewInvitation(null)} />}

            {canManage && (
                <form onSubmit={handleCreate} className="card space-y-4">
                    <div className="chead mb-0">
                        <h2>Add Staff User</h2>
                        <p>
                            A new email gets a login at once. If the email already has a login on this server, you get an
                            invitation link instead and the password is not used.
                        </p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
                        <div className="md:col-span-4">
                            <label className="field-label" htmlFor="new-user-name">
                                Full Name *
                            </label>
                            <input
                                id="new-user-name"
                                required
                                placeholder="e.g. Sita Sharma"
                                value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label" htmlFor="new-user-email">
                                Work Email *
                            </label>
                            <input
                                id="new-user-email"
                                required
                                type="email"
                                placeholder="e.g. name@company.com"
                                value={form.email}
                                onChange={(e) => setForm({ ...form, email: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label" htmlFor="new-user-phone">
                                Phone
                            </label>
                            <input
                                id="new-user-phone"
                                placeholder="e.g. 98XXXXXXXX"
                                value={form.phone}
                                onChange={(e) => setForm({ ...form, phone: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label" htmlFor="new-user-designation">
                                Designation
                            </label>
                            <input
                                id="new-user-designation"
                                placeholder="e.g. Senior Accountant"
                                value={form.designation}
                                onChange={(e) => setForm({ ...form, designation: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label" htmlFor="new-user-password">
                                Password for a New Login (min 8)
                            </label>
                            <input
                                id="new-user-password"
                                type="password"
                                minLength={8}
                                autoComplete="new-password"
                                placeholder="Minimum 8 chars"
                                value={form.password}
                                onChange={(e) => setForm({ ...form, password: e.target.value })}
                                className="input w-full"
                            />
                        </div>
                        <div className="md:col-span-4">
                            <label className="field-label" htmlFor="new-user-role">
                                Role *
                            </label>
                            <select
                                id="new-user-role"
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
                    <button type="submit" disabled={saving} className="btn btn--primary">
                        {saving ? 'Adding…' : 'Add User'}
                    </button>
                </form>
            )}

            <section className="card card--flush">
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Email</th>
                                <th className="hide-sm">Phone</th>
                                <th className="hide-sm">Designation</th>
                                <th>Roles</th>
                                <th>Status</th>
                                {canManage && <th className="r">Actions</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {people.map((person) => (
                                <tr key={person.id}>
                                    <td className="m-main">{person.name}</td>
                                    <td className="muted m-sub">{person.email ?? '—'}</td>
                                    <td className="muted hide-sm">{person.phone ?? '—'}</td>
                                    <td className="muted hide-sm">{person.designation ?? '—'}</td>
                                    <td className="m-end">{person.roles.map((r) => r.name).join(', ')}</td>
                                    <td className="m-tag">
                                        <button
                                            type="button"
                                            disabled={!canManage}
                                            onClick={() => toggleActive(person)}
                                            title={
                                                canManage
                                                    ? person.is_active
                                                        ? `Block ${person.name}`
                                                        : `Give ${person.name} access again`
                                                    : undefined
                                            }
                                            className={`pill cursor-pointer ${person.is_active ? 'pill--good' : 'pill--plain'}`}
                                        >
                                            {person.is_active ? 'Active' : 'Inactive'}
                                        </button>
                                    </td>
                                    {canManage && (
                                        <td className="r m-act">
                                            <div className="inline-flex flex-wrap items-center justify-end gap-2">
                                                {person.can_manage_login ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => setResetTarget(person)}
                                                        aria-label={`Reset password of ${person.name}`}
                                                        className="btn btn--sm"
                                                    >
                                                        Reset Password
                                                    </button>
                                                ) : (
                                                    <span className="text-xs font-medium" style={{ color: 'var(--muted)' }}>
                                                        Manages own login
                                                    </span>
                                                )}
                                                <button
                                                    type="button"
                                                    onClick={() => setEditTarget(person)}
                                                    aria-label={`Edit ${person.name}`}
                                                    className="btn btn--sm"
                                                >
                                                    Edit
                                                </button>
                                            </div>
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>

            {invitations.length > 0 && (
                <section className="card card--flush">
                    <div className="card__head">
                        <div>
                            <h2>Open Invitations</h2>
                            <p>
                                A link is shown only once. For a new link, add the person again with the same email; the earlier
                                link then stops working.
                            </p>
                        </div>
                    </div>
                    <div className="table-wrap">
                        <table className="table table--stack">
                            <thead>
                                <tr>
                                    <th>Email</th>
                                    <th className="hide-sm">Designation</th>
                                    <th>Roles</th>
                                    <th>Valid Until</th>
                                    <th className="hide-sm">Invited By</th>
                                    {canManage && <th className="r">Actions</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {invitations.map((invitation) => (
                                    <tr key={invitation.id}>
                                        <td className="m-main">{invitation.email}</td>
                                        <td className="muted hide-sm">{invitation.designation ?? '—'}</td>
                                        <td className="m-end">{invitation.roles.join(', ')}</td>
                                        <td className="muted m-sub">{new Date(invitation.expires_at).toLocaleString()}</td>
                                        <td className="muted hide-sm">{invitation.invited_by?.name ?? 'Server operator'}</td>
                                        {canManage && (
                                            <td className="r m-act">
                                                <button
                                                    type="button"
                                                    onClick={() => cancelInvitation(invitation)}
                                                    aria-label={`Cancel the invitation for ${invitation.email}`}
                                                    className="btn btn--sm btn--danger"
                                                >
                                                    Cancel
                                                </button>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {editTarget && (
                <EditPersonDialog
                    person={editTarget}
                    roles={roles}
                    companyName={companyName}
                    onClose={() => setEditTarget(null)}
                    onSaved={() => {
                        clearMessages();
                        setMessage(`Changes to ${editTarget.name} were saved.`);
                        setEditTarget(null);
                        reloadAfterChangeOf(editTarget);
                    }}
                />
            )}

            {resetTarget && (
                <ResetPasswordDialog
                    person={resetTarget}
                    onClose={() => setResetTarget(null)}
                    onSaved={() => {
                        clearMessages();
                        setMessage(
                            `Password updated for ${resetTarget.name} (${resetTarget.email}). Any other signed-in devices have been signed out.`
                        );
                        setResetTarget(null);
                    }}
                />
            )}
        </div>
    );
}
