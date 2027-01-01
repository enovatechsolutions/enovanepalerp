import React, { useState } from 'react';
import { Building2 } from 'lucide-react';
import { Link, Navigate } from 'react-router-dom';
import { AcceptTermsField } from '../components/AcceptTermsField';
import { CompanyProfileFields, EMPTY_COMPANY_PROFILE } from '../components/CompanyProfileFields';
import {
    EMPTY_REPLACE_PASSWORD,
    ReplacePasswordFields,
    replacePasswordProblem,
} from '../components/ReplacePasswordFields';
import { StartShell } from '../components/StartShell';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError } from '../lib/api';
import { SignedInSession } from '../types';

export function NewCompanyPage() {
    const { user, company, canCreateCompany, enterCompany } = useAuth();
    const [form, setForm] = useState(EMPTY_COMPANY_PROFILE);
    const [acceptTerms, setAcceptTerms] = useState(false);
    const [passwords, setPasswords] = useState(EMPTY_REPLACE_PASSWORD);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    if (!user || !canCreateCompany) {
        return <Navigate to="/" replace />;
    }

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        const problem = replacePasswordProblem(passwords);
        setError(problem);
        if (problem) return;

        setSaving(true);
        try {
            enterCompany(
                await apiRequest<SignedInSession>('/companies', {
                    method: 'POST',
                    body: JSON.stringify({
                        ...form,
                        legal_name: form.legal_name || null,
                        pan_number: form.pan_number || null,
                        accept_terms: acceptTerms,
                        current_password: passwords.current,
                        new_password: passwords.next,
                        new_password_confirmation: passwords.confirm,
                    }),
                })
            );
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'The company could not be created. Try again.');
            setSaving(false);
        }
    };

    return (
        <StartShell
            icon={<Building2 className="w-4 h-4" />}
            title="New Company"
            subtitle="Separate books, staff and settings. You become its administrator."
        >
            <form onSubmit={handleSubmit} className="space-y-4">
                {error && (
                    <div role="alert" className="alert alert--bad">
                        {error}
                    </div>
                )}
                <CompanyProfileFields values={form} onChange={setForm} />

                <div className="pt-4 border-t space-y-4" style={{ borderColor: 'var(--line)' }}>
                    <p className="text-sm" style={{ color: 'var(--ink-2)' }}>
                        Choose a new password as well. Whoever created your login may still know the current one, and only you
                        should be able to open the new company. The new password is then used for all your companies, and all
                        your other devices are signed out.
                    </p>
                    <ReplacePasswordFields email={user.email} values={passwords} onChange={setPasswords} />
                </div>
                <AcceptTermsField checked={acceptTerms} onChange={setAcceptTerms} />

                <button type="submit" disabled={saving} className="btn btn--primary w-full mt-2">
                    {saving ? 'Creating…' : 'Create Company'}
                </button>
                <Link to={company ? '/' : '/choose-company'} className="btn w-full">
                    Cancel
                </Link>
            </form>
        </StartShell>
    );
}
