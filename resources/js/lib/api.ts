const TOKEN_KEY = 'enova_auth_token';
const COMPANY_KEY = 'enova:company';
const COMPANY_LOST_KEY = 'enova:company-lost';
const TAB_USER_KEY = 'enova:tab-user';

/** Fired when the server refuses the saved sign-in, for example after a password change on another device. */
export const SIGNED_OUT_EVENT = 'enova:signed-out';

/** Fired when the server refuses the open company, or needs one and none is open. */
export const COMPANY_LOST_EVENT = 'enova:company-lost';

export class ApiError extends Error {
    status: number;
    errors?: Record<string, string[]>;
    code?: string;

    constructor(message: string, status: number, errors?: Record<string, string[]>, code?: string) {
        super(message);
        this.status = status;
        this.errors = errors;
        this.code = code;
    }
}

/**
 * The sign-in and the company this page was loaded with. They are read from storage once and then kept in
 * memory, because another tab can change the storage at any moment. What is on screen is therefore always
 * sent back to the company it came from. Only a new page load can open another company.
 */
let authToken: string | null = localStorage.getItem(TOKEN_KEY);
let activeCompanyId: string | null = companyWasLost()
    ? null
    : (sessionStorage.getItem(COMPANY_KEY) ?? localStorage.getItem(COMPANY_KEY));
if (activeCompanyId) {
    sessionStorage.setItem(COMPANY_KEY, activeCompanyId);
}

export function getAuthToken(): string | null {
    return authToken;
}

export function setAuthToken(token: string | null): void {
    authToken = token;
    if (token) {
        localStorage.setItem(TOKEN_KEY, token);
    } else {
        localStorage.removeItem(TOKEN_KEY);
    }
}

export function getActiveCompanyId(): string | null {
    return activeCompanyId;
}

export function setActiveCompanyId(companyId: string | null): void {
    activeCompanyId = companyId;
    rememberCompany(companyId);
}

/**
 * Chooses the company for the next page load and leaves this page on the company it shows.
 * sessionStorage keeps the choice of this tab; localStorage is only the default for a new tab.
 */
export function rememberCompany(companyId: string | null): void {
    rememberInTab(companyId);
    if (companyId) {
        localStorage.setItem(COMPANY_KEY, companyId);
    } else {
        localStorage.removeItem(COMPANY_KEY);
    }
}

function rememberInTab(companyId: string | null): void {
    sessionStorage.removeItem(COMPANY_LOST_KEY);
    if (companyId) {
        sessionStorage.setItem(COMPANY_KEY, companyId);
    } else {
        sessionStorage.removeItem(COMPANY_KEY);
    }
}

/**
 * Opens the company the server has answered with. The default for new tabs stays, because a tab in the
 * background can get its answer after somebody has chosen another company elsewhere.
 */
export function openCompanyInTab(companyId: string | null): void {
    activeCompanyId = companyId;
    rememberInTab(companyId);
}

/** Closes a company that is no longer available. This tab then opens no other one until somebody chooses. */
export function loseActiveCompany(): void {
    setActiveCompanyId(null);
    sessionStorage.setItem(COMPANY_LOST_KEY, '1');
}

export function companyWasLost(): boolean {
    return sessionStorage.getItem(COMPANY_LOST_KEY) !== null;
}

/**
 * Notes who uses this tab. False when it was somebody else before: their company, and the notice that it is
 * no longer available, then mean nothing to this person.
 */
export function claimTab(userId: number): boolean {
    const previous = sessionStorage.getItem(TAB_USER_KEY);
    sessionStorage.setItem(TAB_USER_KEY, String(userId));

    return previous === null || previous === String(userId);
}

/** A tab opened from this one, for example with Ctrl and a click, starts in the company of this tab. */
export function makeActiveCompanyTheDefault(): void {
    if (activeCompanyId && !signInChangedElsewhere()) {
        localStorage.setItem(COMPANY_KEY, activeCompanyId);
    }
}

/** True when somebody signed in or out in another tab after this page was loaded. */
export function signInChangedElsewhere(): boolean {
    return localStorage.getItem(TOKEN_KEY) !== authToken;
}

/** True when this tab has moved to another company, and the browser shows this page again with "Back". */
export function companyChangedSinceLoad(): boolean {
    return sessionStorage.getItem(COMPANY_KEY) !== activeCompanyId;
}

function requestHeaders(options: RequestInit): Record<string, string> {
    return {
        Accept: 'application/json',
        ...(typeof options.body === 'string' ? { 'Content-Type': 'application/json' } : {}),
        ...(options.headers as Record<string, string> | undefined),
    };
}

async function toApiError(response: Response): Promise<ApiError> {
    const data = await response.json().catch(() => ({}));

    return new ApiError(data.message || `Request failed (${response.status})`, response.status, data.errors, data.code);
}

/** Every signed-in request goes through here, so that none can miss the sign-in token or the company. */
async function signedInFetch(path: string, options: RequestInit = {}): Promise<Response> {
    const headers = requestHeaders(options);
    const sentToken = authToken;
    if (sentToken) {
        headers.Authorization = `Bearer ${sentToken}`;
    }
    if (activeCompanyId) {
        headers['X-Company'] = activeCompanyId;
    }

    const response = await fetch(`/api/v1${path}`, { ...options, headers });
    if (response.ok) {
        return response;
    }

    const error = await toApiError(response);
    // A late answer to an old token must not remove the newer one that another tab has just saved.
    if (error.status === 401 && localStorage.getItem(TOKEN_KEY) === sentToken) {
        setAuthToken(null);
        window.dispatchEvent(new Event(SIGNED_OUT_EVENT));
    }
    if (error.code === 'company_required' || error.code === 'company_unavailable') {
        window.dispatchEvent(new Event(COMPANY_LOST_EVENT));
    }
    throw error;
}

export async function apiRequest<T>(path: string, options: RequestInit = {}): Promise<T> {
    const response = await signedInFetch(path, options);
    if (response.status === 204) {
        return undefined as T;
    }

    return (await response.json().catch(() => ({}))) as T;
}

/** For pages opened from a link. The link decides which company is meant, so neither the sign-in nor the company is sent. */
export async function publicRequest<T>(path: string, options: RequestInit = {}): Promise<T> {
    const response = await fetch(`/api/v1${path}`, { ...options, headers: requestHeaders(options) });
    if (!response.ok) {
        throw await toApiError(response);
    }

    return (await response.json().catch(() => ({}))) as T;
}

export async function fetchFile(path: string): Promise<Blob> {
    const response = await signedInFetch(path);

    return response.blob();
}

export function fetchAttachment(attachmentId: number, action: 'view' | 'download'): Promise<Blob> {
    return fetchFile(`/attachments/${attachmentId}/${action}`);
}

export async function downloadAttachment(attachmentId: number, fileName: string): Promise<void> {
    const url = URL.createObjectURL(await fetchAttachment(attachmentId, 'download'));
    const link = document.createElement('a');
    link.href = url;
    link.download = fileName;
    link.click();
    URL.revokeObjectURL(url);
}

export function formatMoney(value: string | number | null | undefined, currency = 'NPR'): string {
    const num = Number(value ?? 0);
    if (Number.isNaN(num)) return `${currency} 0.00`;
    return `${currency} ${num.toLocaleString('en-IN', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`;
}
