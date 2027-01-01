import React, { useId, useLayoutEffect, useRef } from 'react';

interface DialogProps {
    title: string;
    subtitle?: React.ReactNode;
    onClose: () => void;
    children: React.ReactNode;
}

/**
 * The browser keeps the focus inside, closes it with Escape and gives the focus back afterwards. The first
 * field or button of the content gets the focus, so each dialog ends with its own Cancel or Close button.
 */
export function Dialog({ title, subtitle, onClose, children }: DialogProps) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();

    useLayoutEffect(() => {
        const dialog = dialogRef.current;
        dialog?.showModal();

        return () => dialog?.close();
    }, []);

    return (
        <dialog
            ref={dialogRef}
            aria-labelledby={titleId}
            onCancel={(e) => {
                e.preventDefault();
                onClose();
            }}
            className="fixed inset-0 m-0 flex h-full max-h-none w-full max-w-none overflow-y-auto bg-black/50 p-4 text-left text-sm font-normal whitespace-normal backdrop:bg-transparent no-print"
            style={{ color: 'var(--ink)' }}
        >
            <div className="card m-auto w-full max-w-md space-y-4">
                <div className="min-w-0">
                    <h3 id={titleId} className="text-base font-semibold">
                        {title}
                    </h3>
                    {subtitle && (
                        <p className="text-xs break-words" style={{ color: 'var(--muted)' }}>
                            {subtitle}
                        </p>
                    )}
                </div>
                {children}
            </div>
        </dialog>
    );
}
