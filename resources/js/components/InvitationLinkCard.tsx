import { useEffect, useRef, useState } from 'react';
import { Check, Copy } from 'lucide-react';
import { NewInvitation } from '../types';

/** The link is shown once, right after the invitation was made. */
export function InvitationLinkCard({ invitation, onClose }: { invitation: NewInvitation; onClose: () => void }) {
    const linkRef = useRef<HTMLInputElement>(null);
    const [copyResult, setCopyResult] = useState<'copied' | 'failed' | null>(null);

    useEffect(() => {
        setCopyResult(null);
        linkRef.current?.focus();
    }, [invitation]);

    const copyLink = async () => {
        linkRef.current?.select();
        try {
            await navigator.clipboard.writeText(invitation.url);
            setCopyResult('copied');
        } catch {
            // The clipboard is not available on a plain http address. The link stays selected for Ctrl + C.
            setCopyResult('failed');
        }
    };

    return (
        <section className="card space-y-3" aria-labelledby="invitation-link-title">
            <div className="chead mb-0">
                <h2 id="invitation-link-title">Invitation for {invitation.email} (link shown once)</h2>
                <p>
                    This email already has a login, so the person must accept the invitation first. The name and password you
                    entered were not used.{' '}
                    {invitation.email_sent
                        ? 'The link was also sent by email.'
                        : 'The email could not be sent. Give the link to the person yourself.'}{' '}
                    It works until {new Date(invitation.expires_at).toLocaleString()}.
                </p>
            </div>
            <label className="field-label" htmlFor="invitation-link">
                Invitation Link
            </label>
            <div className="flex flex-wrap gap-2">
                <input
                    ref={linkRef}
                    id="invitation-link"
                    readOnly
                    value={invitation.url}
                    onFocus={(e) => e.target.select()}
                    className="input font-mono flex-1 min-w-[220px]"
                />
                <button type="button" onClick={copyLink} className="btn btn--primary">
                    {copyResult === 'copied' ? <Check className="w-4 h-4" /> : <Copy className="w-4 h-4" />}
                    {copyResult === 'copied' ? 'Copied' : 'Copy Link'}
                </button>
                <button type="button" onClick={onClose} className="btn">
                    Close
                </button>
            </div>
            <p role="status" className="text-xs" style={{ color: 'var(--muted)' }}>
                {copyResult === 'failed' && 'The browser did not allow copying. The link is selected: press Ctrl + C.'}
            </p>
        </section>
    );
}
