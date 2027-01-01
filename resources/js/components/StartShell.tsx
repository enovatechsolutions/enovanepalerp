import React from 'react';
import { usePageTitle } from '../lib/usePageTitle';

interface StartShellProps {
    icon: React.ReactNode;
    title: string;
    subtitle: string;
    children: React.ReactNode;
}

/** The frame of the pages that are shown before a company is open, and of pages opened from a link. */
export function StartShell({ icon, title, subtitle, children }: StartShellProps) {
    usePageTitle(title);

    return (
        <main className="min-h-screen flex items-center justify-center p-4" style={{ background: 'var(--bg)' }}>
            <div className="w-full max-w-md card p-8">
                <div className="flex items-center gap-3 mb-6">
                    <div className="brand-mark">{icon}</div>
                    <div className="min-w-0">
                        <h1 className="text-[20px] font-bold tracking-tight break-words" style={{ color: 'var(--ink)' }}>
                            {title}
                        </h1>
                        <p className="text-[12.5px] font-medium break-words" style={{ color: 'var(--muted)' }}>
                            {subtitle}
                        </p>
                    </div>
                </div>
                {children}
            </div>
        </main>
    );
}

export function StartMessage({ children }: { children: React.ReactNode }) {
    return (
        <div
            className="min-h-screen flex items-center justify-center text-sm font-medium"
            style={{ background: 'var(--bg)', color: 'var(--muted)' }}
            role="status"
        >
            {children}
        </div>
    );
}
