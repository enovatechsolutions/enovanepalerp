import React, { useEffect, useState } from 'react';
import { Building2 } from 'lucide-react';
import { Link, useLocation } from 'react-router-dom';
import { AcceptTermsField } from '../components/AcceptTermsField';
import { CompanyProfileFields, EMPTY_COMPANY_PROFILE } from '../components/CompanyProfileFields';
import { StartMessage, StartShell } from '../components/StartShell';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, getAuthToken, publicRequest } from '../lib/api';
import { signupIsOpen } from '../lib/signup';
import { ConfirmedSignup, SignedInSession } from '../types';

const PERSON_FIELDS = [
    { key: 'name', label: 'Your Name *', type: 'text', autoComplete: 'name', minLength: undefined },
    { key: 'password', label: 'Password (min 8) *', type: 'password', autoComplete: 'new-password', minLength: 8 },
    { key: 'password_confirmation', label: 'Repeat Password *', type: 'password', autoComplete: 'new-password', minLength: 8 },
] as const;

export function ConfirmSignupPage() {
    // The query is the signed proof of the email. It goes back to the server exactly as it came.
    const path = `/public/signup/confirm${useLocation().search}`;
    const { user, loading, enterCompany } = useAuth();

    const [signup, setSignup] = useState<ConfirmedSignup | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [person, setPerson] = useState({ name: '', password: '', password_confirmation: '' });
    const [profile, setProfile] = useState(EMPTY_COMPANY_PROFILE);
    const [acceptTerms, setAcceptTerms] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    // The user is not known when the session could not be read, but the sign-in in this browser may still be good.
    const endsOtherSession = getAuthToken() !== null;

    useEffect(() => {
        publicRequest<{ data: ConfirmedSignup }>(path)
            .then((res) => setSignup(res.data))
            .catch((err) =>
                setLoadError(
                    err instanceof ApiError ? err.message : 'The link could not be checked. Check your connection and try again.'
                )
            );
    }, [path]);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (person.password !== person.password_confirmation) {
            setError('Password confirmation does not match.');
            return;
        }

        setError(null);
        setSaving(true);
        try {
            const session = await publicRequest<SignedInSession>(path, {
                method: 'POST',
                body: JSON.stringify({
                    ...person,
                    ...profile,
                    legal_name: profile.legal_name || null,
                    pan_number: profile.pan_number || null,
                    accept_terms: acceptTerms,
                }),
            });
            if (endsOtherSession) {
                await apiRequest('/auth/logout', { method: 'POST' }).catch(() => {});
            }
            enterCompany(session);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'The company could not be created. Try again.');
            setSaving(false);
        }
    };

    if (!signup && !loadError) {
        return <StartMessage>Checking your link…</StartMessage>;
    }

    if (!signup || signup.has_login) {
        return (
            <StartShell
                icon={<Building2 className="w-4 h-4" />}
                title="Create an Account"
                subtitle={signup ? signup.email : 'This link cannot be used'}
            >
                <div className="space-y-4">
                    <div role="alert" className="alert alert--warn">
                        {signup ? 'This email already has a login. Sign in instead.' : loadError}
                    </div>
                    {!signup && signupIsOpen && !user && (
                        <Link to="/signup" className="btn btn--primary w-full">
                            Ask for a New Link
                        </Link>
                    )}
                    <Link to="/" className="btn w-full">
                        {user ? 'Open the App' : 'Go to Sign In'}
                    </Link>
                </div>
            </StartShell>
        );
    }

    return (
        <StartShell
            icon={<Building2 className="w-4 h-4" />}
            title="Create Your Company"
            subtitle="Your email is confirmed. You become the administrator."
        >
            <form onSubmit={handleSubmit} className="space-y-4">
                {endsOtherSession && !loading && (
                    <div className="alert alert--info">
                        {user ? `You are signed in as ${user.email}.` : 'Somebody is signed in in this browser.'} When the
                        company is created, this browser continues as {signup.email}.
                    </div>
                )}
                <div>
                    <label className="field-label" htmlFor="confirm-signup-email">
                        Your Login
                    </label>
                    <input
                        id="confirm-signup-email"
                        type="email"
                        value={signup.email}
                        readOnly
                        autoComplete="username"
                        className="input w-full"
                        style={{ color: 'var(--muted)' }}
                    />
                </div>
                {PERSON_FIELDS.map((field) => (
                    <div key={field.key}>
                        <label className="field-label" htmlFor={`confirm-signup-${field.key}`}>
                            {field.label}
                        </label>
                        <input
                            id={`confirm-signup-${field.key}`}
                            type={field.type}
                            required
                            minLength={field.minLength}
                            autoComplete={field.autoComplete}
                            value={person[field.key]}
                            onChange={(e) => setPerson({ ...person, [field.key]: e.target.value })}
                            className="input w-full"
                        />
                    </div>
                ))}

                <div className="pt-4 border-t space-y-4" style={{ borderColor: 'var(--line)' }}>
                    <CompanyProfileFields values={profile} onChange={setProfile} />
                </div>
                <AcceptTermsField checked={acceptTerms} onChange={setAcceptTerms} />

                {error && (
                    <div role="alert" className="alert alert--bad">
                        {error}
                    </div>
                )}
                <button type="submit" disabled={saving} className="btn btn--primary w-full mt-2">
                    {saving ? 'Creating…' : 'Create Company'}
                </button>
            </form>
        </StartShell>
    );
}
