import React, { useLayoutEffect, useRef } from 'react';
import { splitAndAnimateTitle } from '../lib/motion';

interface PageHeaderProps {
    title: string;
    subtitle?: React.ReactNode;
    actions?: React.ReactNode;
}

export function PageHeader({ title, subtitle, actions }: PageHeaderProps) {
    const h1Ref = useRef<HTMLHeadingElement>(null);

    useLayoutEffect(() => {
        splitAndAnimateTitle(h1Ref.current, title);
    }, [title]);

    return (
        <header className="phead">
            <div className="min-w-0">
                <h1 ref={h1Ref} data-text={title} aria-label={title}>
                    {title}
                </h1>
                {subtitle && <p>{subtitle}</p>}
            </div>
            {actions && <div className="phead__actions">{actions}</div>}
        </header>
    );
}
