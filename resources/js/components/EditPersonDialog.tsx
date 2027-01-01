import React, { useState } from 'react';
import { apiRequest, ApiError } from '../lib/api';
import { CompanyPerson, Role } from '../types';
import { Dialog } from './Dialog';

interface EditPersonDialogProps {
    person: CompanyPerson;
    roles: Role[];
    companyName: string;
    onClose: () => void;
    onSaved: () => void;
}

export function EditPersonDialog({ person, roles, companyName, onClose, onSaved }: EditPersonDialogProps) {
    const [form, setForm] = useState({
        name: person.name,
        email: person.email ?? '',
        phone: person.phone ?? '',
        designation: person.designation ?? '',
        role_ids: person.roles.map((role) => role.id),
    });
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const toggleRole = (roleId: number, checked: boolean) =>
        setForm((prev) => ({
            ...prev,
            role_ids: checked ? [...prev.role_ids, roleId] : prev.role_ids.filter((id) => id !== roleId),
        }));

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (form.role_ids.length === 0) {
            setError('Choose at least one role.');
            return;
        }
        setError(null);
        setSaving(true);
        try {
            await apiRequest(`/users/${person.id}`, {
                method: 'PUT',
                body: JSON.stringify({
                    ...(form.name !== person.name ? { name: form.name } : {}),
                    ...(form.email !== (person.email ?? '') ? { email: form.email } : {}),
                    phone: form.phone || null,
                    designation: form.designation || null,
                    role_ids: form.role_ids,
                }),
            });
            onSaved();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to save the changes.');
            setSaving(false);
        }
    };

    const loginFields = [
        { key: 'name', label: 'Full Name *', type: 'text' },
        { key: 'email', label: 'Work Email *', type: 'email' },
    ] as const;

    const companyFields = [
        { key: 'designation', label: `Designation in ${companyName}` },
        { key: 'phone', label: 'Phone' },
    ] as const;

    return (
        <Dialog title="Edit Person" subtitle={`${person.name} in ${companyName}`} onClose={onClose}>
            {error && (
                <div role="alert" className="alert alert--bad">
                    {error}
                </div>
            )}
            <form onSubmit={handleSubmit} className="space-y-3">
                {!person.can_manage_login && (
                    <p id="edit-person-login" className="alert alert--info">
                        This person manages their own login. Ask them to change the name, email or password, or ask the server
                        operator to reset it.
                    </p>
                )}
                {loginFields.map((field) => (
                    <div key={field.key}>
                        <label className="field-label" htmlFor={`edit-person-${field.key}`}>
                            {field.label}
                        </label>
                        <input
                            id={`edit-person-${field.key}`}
                            type={field.type}
                            required
                            disabled={!person.can_manage_login}
                            aria-describedby={person.can_manage_login ? undefined : 'edit-person-login'}
                            value={form[field.key]}
                            onChange={(e) => setForm({ ...form, [field.key]: e.target.value })}
                            className="input w-full"
                        />
                    </div>
                ))}
                {companyFields.map((field) => (
                    <div key={field.key}>
                        <label className="field-label" htmlFor={`edit-person-${field.key}`}>
                            {field.label}
                        </label>
                        <input
                            id={`edit-person-${field.key}`}
                            value={form[field.key]}
                            onChange={(e) => setForm({ ...form, [field.key]: e.target.value })}
                            className="input w-full"
                        />
                    </div>
                ))}
                <fieldset>
                    <legend className="field-label">Roles *</legend>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                        {roles.map((role) => (
                            <label key={role.id} className="inline-flex items-center gap-2 text-sm font-medium">
                                <input
                                    type="checkbox"
                                    checked={form.role_ids.includes(role.id)}
                                    onChange={(e) => toggleRole(role.id, e.target.checked)}
                                />
                                {role.name}
                            </label>
                        ))}
                    </div>
                </fieldset>
                <div className="flex justify-end gap-2 pt-2">
                    <button type="button" onClick={onClose} className="btn btn--sm">
                        Cancel
                    </button>
                    <button type="submit" disabled={saving} className="btn btn--sm btn--primary">
                        {saving ? 'Saving...' : 'Save Changes'}
                    </button>
                </div>
            </form>
        </Dialog>
    );
}
