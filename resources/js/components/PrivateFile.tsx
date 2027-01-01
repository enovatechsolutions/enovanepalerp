import { useEffect, useState } from 'react';
import { ApiError, fetchFile } from '../lib/api';

interface PrivateFileProps {
    /** The address in the API. The file is read with the sign-in, which a plain image address cannot send. */
    path: string;
    /** Says what the picture or document is. */
    title: string;
    className?: string;
}

export function PrivateFile({ path, title, className = '' }: PrivateFileProps) {
    const [file, setFile] = useState<{ url: string; isPdf: boolean } | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        let isCurrent = true;
        let url: string | null = null;
        setFile(null);
        setError(null);

        fetchFile(path)
            .then((blob) => {
                if (!isCurrent) return;
                url = URL.createObjectURL(blob);
                setFile({ url, isPdf: blob.type === 'application/pdf' });
            })
            .catch((err) => {
                if (isCurrent) setError(err instanceof ApiError ? err.message : 'The file could not be loaded.');
            });

        return () => {
            isCurrent = false;
            if (url) URL.revokeObjectURL(url);
        };
    }, [path]);

    if (error) {
        return (
            <div role="alert" className="alert alert--bad">
                {error}
            </div>
        );
    }
    if (!file) {
        return (
            <p className="text-sm" style={{ color: 'var(--muted)' }}>
                Loading…
            </p>
        );
    }
    if (file.isPdf) {
        return <iframe src={file.url} title={title} className={`w-full h-[60vh] rounded-lg bg-white ${className}`} />;
    }

    return <img src={file.url} alt={title} className={`rounded-lg ${className}`} />;
}
