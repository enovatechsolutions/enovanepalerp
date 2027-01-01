const COMPANY_PARAMETER = 'company';

const ANY_ORIGIN = 'http://localhost';

/** Keeps a remembered address inside this app. Anything else, such as "//other.example", becomes the start page. */
export function localPath(path: unknown): string {
    return typeof path === 'string' && /^\/(?![/\\])/.test(path) ? path : '/';
}

/** The company a link was made for, for example in a reminder email. It is only ever shown, never opened by itself. */
export function linkedCompanyId(path: string): string | null {
    return new URL(localPath(path), ANY_ORIGIN).searchParams.get(COMPANY_PARAMETER) || null;
}

export function withoutLinkedCompany(path: string): string {
    const url = new URL(localPath(path), ANY_ORIGIN);
    url.searchParams.delete(COMPANY_PARAMETER);

    return `${url.pathname}${url.search}${url.hash}`;
}
