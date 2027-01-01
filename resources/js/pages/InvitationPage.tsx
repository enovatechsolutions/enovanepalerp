import React, { useEffect, useState } from 'react';
import { MailOpen } from 'lucide-react';
import { Link, useParams } from 'react-router-dom';
import {
    EMPTY_REPLACE_PASSWORD,
    ReplacePasswordFields,
    replacePasswordProblem,
} from '../components/ReplacePasswordFields';
import { StartMessage, StartShell } from '../components/StartShell';
import { useAuth } from '../context/AuthContext';
import { apiRequest, ApiError, getAuthToken, publicRequest } from '../lib/api';
import { PublicInvitation, SignedInSession } from '../types';

const CLOSED_TEXT: Record<Exclude<PublicInvitation['status'], 'open'>, string> = {
    expired: 'This invitation has expired. Ask the person who invited you for a new link.',
    used: 'This invitation has already been used. Sign in to open the company.',
    cancelled: 'This invitation was cancelled. Ask the person who invited you if this is a mistake.',
};

export function InvitationPage() {
    const { token = '' } = useParams<{ token: string }>();
    const { user, loading, enterCompany } = useAuth();
    const path = `/public/invitations/${encodeURIComponent(token)}`;

    const [invitation, setInvitation] = useState<PublicInvitation | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [passwords, setPasswords] = useState(EMPTY_REPLACE_PASSWORD);
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    // The user is not known when the session could not be read, but the sign-in in this browser may still be good.
    const endsOtherSession = getAuthToken() !== null && user?.email !== invitation?.email;

    useEffect(() => {
        publicRequest<{ data: PublicInvitation }>(path)
            .then((res) => setInvitation(res.data))
            .catch((err) => {
                if (err instanceof ApiError && err.status === 404) {
                    setLoadError(
                        'This invitation link is not known. It may be incomplete, or a newer link has replaced it. Ask the person who invited you.'
                    );
                    return;
                }
                setLoadError(
                    err instanceof ApiError ? err.message : 'The invitation could not be loaded. Check your connection and try again.'
                );
            });
    }, [path]);

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        const problem = replacePasswordProblem(passwords);
        setError(problem);
        if (problem) return;

        setSaving(true);
        try {
            const session = await publicRequest<SignedInSession>(`${path}/accept`, {
                method: 'POST',
                body: JSON.stringify({
                    password: passwords.current,
                    new_password: passwords.next,
                    new_password_confirmation: passwords.confirm,
                }),
            });
            if (endsOtherSession) {
                await apiRequest('/auth/logout', { method: 'POST' }).catch(() => {});
            }
            enterCompany(session);
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'The invitation could not be accepted. Try again.');
            setSaving(false);
        }
    };

    if (!invitation && !loadError) {
        return <StartMessage>Loading invitation…</StartMessage>;
    }

    if (!invitation || invitation.status !== 'open') {
        return (
            <StartShell
                icon={<MailOpen className="w-4 h-4" />}
                title="Invitation"
                subtitle={invitation ? invitation.company_name : 'This link cannot be opened'}
            >
                <div className="space-y-4">
                    <div role="alert" className="alert alert--warn">
                        {invitation && invitation.status !== 'open' ? CLOSED_TEXT[invitation.status] : loadError}
                    </div>
                    <Link to="/" className="btn w-full">
                        {user ? 'Open the App' : 'Go to Sign In'}
                    </Link>
                </div>
            </StartShell>
        );
    }

    return (
        <StartShell
            icon={<MailOpen className="w-4 h-4" />}
            title={`Join ${invitation.company_name}`}
            subtitle={invitation.designation ? `You are invited as ${invitation.designation}` : 'You are invited to this company'}
        >
            <form onSubmit={handleSubmit} className="space-y-4">
                {endsOtherSession && !loading && (
                    <div className="alert alert--info">
                        {user ? `You are signed in as ${user.email}.` : 'Somebody is signed in in this browser.'} This invitation is for {invitation.email}. If you accept it, this
                        browser continues as {invitation.email}.
                    </div>
                )}
                <p className="text-sm" style={{ color: 'var(--ink-2)' }}>
                    You already have a login. Enter its current password, then choose a new one. Whoever created your login may
                    still know the current password, and only you should be able to open {invitation.company_name}. The new
                    password is then used for all your companies, and all your devices are signed out.
                </p>
                {error && (
                    <div role="alert" className="alert alert--bad">
                        {error}
                    </div>
                )}
                <ReplacePasswordFields email={invitation.email} values={passwords} onChange={setPasswords} />
                <button type="submit" disabled={saving} className="btn btn--primary w-full mt-2">
                    {saving ? 'Joining…' : 'Accept Invitation'}
                </button>
                <p className="text-xs" style={{ color: 'var(--muted)' }}>
                    Forgotten your password? Ask the administrator of your present company or the server operator to reset it.
                    This link works until {new Date(invitation.expires_at).toLocaleString()}.
                </p>
            </form>
        </StartShell>
    );
}
