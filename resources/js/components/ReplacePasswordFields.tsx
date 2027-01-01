import { useId } from 'react';

export interface ReplacePasswordValues {
    current: string;
    next: string;
    confirm: string;
}

export const EMPTY_REPLACE_PASSWORD: ReplacePasswordValues = { current: '', next: '', confirm: '' };

/** The server repeats these checks. Here they save a round trip, because each wrong attempt is counted. */
export function replacePasswordProblem({ current, next, confirm }: ReplacePasswordValues): string | null {
    if (next.length < 8) return 'New password must be at least 8 characters.';
    if (next !== confirm) return 'Password confirmation does not match.';
    if (next === current) return 'Choose a new password that is different from your current one.';
    return null;
}

interface ReplacePasswordFieldsProps {
    email: string;
    values: ReplacePasswordValues;
    onChange: (values: ReplacePasswordValues) => void;
}

/** Proves who somebody is with the current password and replaces it, before a login is connected to a company. */
export function ReplacePasswordFields({ email, values, onChange }: ReplacePasswordFieldsProps) {
    const id = useId();

    const fields: { key: keyof ReplacePasswordValues; label: string; autoComplete: string }[] = [
        { key: 'current', label: 'Current Password *', autoComplete: 'current-password' },
        { key: 'next', label: 'New Password (min 8) *', autoComplete: 'new-password' },
        { key: 'confirm', label: 'Repeat New Password *', autoComplete: 'new-password' },
    ];

    return (
        <>
            <div>
                <label className="field-label" htmlFor={`${id}-email`}>
                    Your Login
                </label>
                <input
                    id={`${id}-email`}
                    type="email"
                    value={email}
                    readOnly
                    autoComplete="username"
                    className="input w-full"
                    style={{ color: 'var(--muted)' }}
                />
            </div>
            {fields.map((field) => (
                <div key={field.key}>
                    <label className="field-label" htmlFor={`${id}-${field.key}`}>
                        {field.label}
                    </label>
                    <input
                        id={`${id}-${field.key}`}
                        type="password"
                        required
                        minLength={field.key === 'current' ? undefined : 8}
                        autoComplete={field.autoComplete}
                        value={values[field.key]}
                        onChange={(e) => onChange({ ...values, [field.key]: e.target.value })}
                        className="input w-full"
                    />
                </div>
            ))}
        </>
    );
}
