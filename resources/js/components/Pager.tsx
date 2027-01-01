import { Page } from '../types';

interface PagerProps {
    page: Page<unknown>;
    onChange: (page: number) => void;
}

/** Nothing when everything fits on one page. */
export function Pager({ page, onChange }: PagerProps) {
    if (page.last_page < 2) return null;

    return (
        <div className="flex items-center justify-between gap-3 p-4 text-sm" style={{ color: 'var(--muted)' }}>
            <button
                type="button"
                disabled={page.current_page <= 1}
                onClick={() => onChange(page.current_page - 1)}
                className="btn btn--sm"
            >
                Previous
            </button>
            <span>
                Page {page.current_page} of {page.last_page}
            </span>
            <button
                type="button"
                disabled={page.current_page >= page.last_page}
                onClick={() => onChange(page.current_page + 1)}
                className="btn btn--sm"
            >
                Next
            </button>
        </div>
    );
}
