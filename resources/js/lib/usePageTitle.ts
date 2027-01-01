import { useEffect } from 'react';

/** Browsers print the title above each page and use it as the name of a PDF, so it must name the right company. */
export function usePageTitle(title: string): void {
    useEffect(() => {
        document.title = title;
    }, [title]);
}
