import { cloudTrialDays } from '../lib/signup';

interface AcceptTermsFieldProps {
    checked: boolean;
    onChange: (checked: boolean) => void;
}

/** Nothing on a server that is not a cloud service. The links open beside the form, so that no entry is lost. */
export function AcceptTermsField({ checked, onChange }: AcceptTermsFieldProps) {
    if (cloudTrialDays === null) return null;

    return (
        <label className="flex items-start gap-2 text-sm cursor-pointer" style={{ color: 'var(--ink-2)' }}>
            <input
                type="checkbox"
                required
                checked={checked}
                onChange={(e) => onChange(e.target.checked)}
                className="mt-1 shrink-0"
            />
            <span>
                I accept the{' '}
                <a href="/terms" target="_blank" className="underline">
                    Terms of Service
                </a>{' '}
                and the{' '}
                <a href="/privacy" target="_blank" className="underline">
                    Privacy Policy
                </a>
                .
            </span>
        </label>
    );
}
