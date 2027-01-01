const TOKEN_KEY = 'enova_auth_token';

/** Fired when the server refuses the saved sign-in, for example after a password change on another device. */
export const SIGNED_OUT_EVENT = 'enova:signed-out';

export class ApiError extends Error {
    status: number;
    errors?: Record<string, string[]>;

    constructor(message: string, status: number, errors?: Record<string, string[]>) {
        super(message);
        this.status = status;
        this.errors = errors;
    }
}

export function getAuthToken(): string | null {
    return localStorage.getItem(TOKEN_KEY);
}

export function setAuthToken(token: string | null): void {
    if (token) {
        localStorage.setItem(TOKEN_KEY, token);
    } else {
        localStorage.removeItem(TOKEN_KEY);
    }
}

export async function apiRequest<T>(path: string, options: RequestInit = {}): Promise<T> {
    const token = getAuthToken();
    const isFormData = options.body instanceof FormData;

    const headers: Record<string, string> = {
        Accept: 'application/json',
        ...(isFormData ? {} : { 'Content-Type': 'application/json' }),
        ...(options.headers as Record<string, string> | undefined),
    };

    if (token) {
        headers.Authorization = `Bearer ${token}`;
    }

    const response = await fetch(`/api/v1${path}`, {
        ...options,
        headers,
    });

    if (response.status === 204) {
        return undefined as T;
    }

    const data = await response.json().catch(() => ({}));

    if (!response.ok) {
        if (response.status === 401) {
            setAuthToken(null);
            window.dispatchEvent(new Event(SIGNED_OUT_EVENT));
        }
        throw new ApiError(
            data.message || `Request failed (${response.status})`,
            response.status,
            data.errors
        );
    }

    return data as T;
}

export function formatMoney(value: string | number | null | undefined, currency = 'NPR'): string {
    const num = Number(value ?? 0);
    if (Number.isNaN(num)) return `${currency} 0.00`;
    return `${currency} ${num.toLocaleString('en-IN', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`;
}
