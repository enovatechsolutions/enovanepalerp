import { useEffect, useRef } from 'react';
import { movePill } from '../lib/motion';

export interface TabOption<T extends string> {
    key: T;
    label: string;
    count?: number;
}

interface TabsProps<T extends string> {
    items: readonly TabOption<T>[];
    value: T;
    onChange: (value: T) => void;
    ariaLabel?: string;
}

export function Tabs<T extends string>({ items, value, onChange, ariaLabel }: TabsProps<T>) {
    const listRef = useRef<HTMLDivElement>(null);
    const lineRef = useRef<HTMLDivElement>(null);
    const mountedRef = useRef(false);

    useEffect(() => {
        const sync = (animate: boolean) => {
            const active = listRef.current?.querySelector<HTMLElement>('.tabs__item[aria-selected="true"]') ?? null;
            movePill(lineRef.current, active, { radius: 2, lineMode: true, animate });
        };

        sync(mountedRef.current);
        mountedRef.current = true;

        document.fonts?.ready.then(() => sync(false));
        const ro =
            typeof ResizeObserver !== 'undefined' && listRef.current
                ? new ResizeObserver(() => sync(false))
                : null;
        if (ro && listRef.current) ro.observe(listRef.current);

        return () => ro?.disconnect();
    }, [value, items.length]);

    return (
        <div ref={listRef} className="tabs" role="tablist" aria-label={ariaLabel}>
            <div ref={lineRef} className="tabs__line" />
            {items.map((item) => {
                const active = item.key === value;
                return (
                    <button
                        key={item.key}
                        type="button"
                        role="tab"
                        aria-selected={active}
                        onClick={() => onChange(item.key)}
                        className="tabs__item"
                    >
                        <span>{item.label}</span>
                        {item.count !== undefined && <span className="tabs__count">{item.count}</span>}
                    </button>
                );
            })}
        </div>
    );
}
