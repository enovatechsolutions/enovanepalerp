import { useState } from 'react';
import { apiRequest, ApiError } from './api';

interface Notice {
    kind: 'good' | 'warn' | 'bad';
    text: string;
}

/** Sends one decision of the operator, and says whether it worked and whether the company got its email. */
export function useOperatorAction(onDone: () => void) {
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState<Notice | null>(null);

    const act = async (path: string, method: 'POST' | 'PUT', body: object, done: string) => {
        setBusy(true);
        setNotice(null);
        try {
            const answer = await apiRequest<{ email_sent?: boolean } | undefined>(path, {
                method,
                body: JSON.stringify(body),
            });
            setNotice(
                answer?.email_sent === false
                    ? { kind: 'warn', text: `${done} The email could not be sent. Tell the company yourself.` }
                    : { kind: 'good', text: done }
            );
        } catch (err) {
            setNotice({
                kind: 'bad',
                text: err instanceof ApiError ? err.message : 'The server cannot be reached. Check your connection.',
            });
        } finally {
            setBusy(false);
            onDone();
        }
    };

    return { busy, notice, act };
}
