import { CloudOff } from 'lucide-react';
import { StartShell } from '../components/StartShell';
import { useAuth } from '../context/AuthContext';

/** Keeps the sign-in when the server answers with an error or not at all. Only a 401 signs somebody out. */
export function SessionErrorPage({ message }: { message: string }) {
    const { logout } = useAuth();

    return (
        <StartShell icon={<CloudOff className="w-4 h-4" />} title="Unable to Open the App" subtitle="You are still signed in">
            <div className="space-y-4">
                <div role="alert" className="alert alert--bad">
                    {message}
                </div>
                <button type="button" onClick={() => window.location.reload()} className="btn btn--primary w-full">
                    Try Again
                </button>
                <button type="button" onClick={() => logout()} className="btn w-full">
                    Sign Out
                </button>
            </div>
        </StartShell>
    );
}
