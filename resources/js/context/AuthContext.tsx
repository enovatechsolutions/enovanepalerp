import React, { createContext, useContext, useEffect, useState } from 'react';
import { apiRequest, getAuthToken, setAuthToken, SIGNED_OUT_EVENT } from '../lib/api';
import { User } from '../types';

interface AuthContextValue {
    user: User | null;
    loading: boolean;
    login: (email: string, password: string) => Promise<void>;
    logout: () => Promise<void>;
    hasPermission: (slug: string) => boolean;
    isAdmin: boolean;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { children: React.ReactNode }) {
    const [user, setUser] = useState<User | null>(null);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        const token = getAuthToken();
        if (!token) {
            setLoading(false);
            return;
        }
        apiRequest<{ user: User }>('/auth/me')
            .then((res) => setUser(res.user))
            .catch(() => {
                setAuthToken(null);
                setUser(null);
            })
            .finally(() => setLoading(false));
    }, []);

    useEffect(() => {
        const handleSignedOut = () => setUser(null);
        window.addEventListener(SIGNED_OUT_EVENT, handleSignedOut);
        return () => window.removeEventListener(SIGNED_OUT_EVENT, handleSignedOut);
    }, []);

    const login = async (email: string, password: string) => {
        const res = await apiRequest<{ token: string; user: User }>('/auth/login', {
            method: 'POST',
            body: JSON.stringify({ email, password, device_name: 'enova-erp-web' }),
        });
        setAuthToken(res.token);
        setUser(res.user);
    };

    const logout = async () => {
        try {
            await apiRequest('/auth/logout', { method: 'POST' });
        } finally {
            setAuthToken(null);
            setUser(null);
        }
    };

    const isAdmin = user?.roles.some((r) => r.slug === 'admin') ?? false;

    const hasPermission = (slug: string) => {
        if (!user) return false;
        if (isAdmin) return true;
        return user.permissions.includes(slug);
    };

    return (
        <AuthContext.Provider value={{ user, loading, login, logout, hasPermission, isAdmin }}>
            {children}
        </AuthContext.Provider>
    );
}

export function useAuth() {
    const ctx = useContext(AuthContext);
    if (!ctx) throw new Error('useAuth must be used inside AuthProvider');
    return ctx;
}
