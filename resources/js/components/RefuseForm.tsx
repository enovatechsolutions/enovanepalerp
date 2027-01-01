import React, { useId, useState } from 'react';

interface RefuseFormProps {
    label: string;
    disabled: boolean;
    onRefuse: (reason: string) => void;
}

/** The reason goes to the company by email and stays visible to it. */
export function RefuseForm({ label, disabled, onRefuse }: RefuseFormProps) {
    const id = useId();
    const [reason, setReason] = useState('');

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        onRefuse(reason);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-3">
            <div>
                <label className="field-label" htmlFor={id}>
                    Reason (the company can read it) *
                </label>
                <textarea
                    id={id}
                    required
                    maxLength={1000}
                    rows={3}
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                    className="textarea w-full"
                />
            </div>
            <button type="submit" disabled={disabled} className="btn btn--sm btn--danger">
                {label}
            </button>
        </form>
    );
}
