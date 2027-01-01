import React from 'react';
import { Dialog } from './Dialog';
import { PrivateFile } from './PrivateFile';

interface SlipDialogProps {
    path: string;
    subtitle: string;
    onClose: () => void;
    /** What the operator can do with the slip. */
    children?: React.ReactNode;
}

export function SlipDialog({ path, subtitle, onClose, children }: SlipDialogProps) {
    return (
        <Dialog title="Deposit Slip" subtitle={subtitle} onClose={onClose}>
            <PrivateFile path={path} title={`Deposit slip: ${subtitle}`} className="w-full" />
            {children}
            <div className="flex justify-end">
                <button type="button" onClick={onClose} className="btn btn--sm">
                    Close
                </button>
            </div>
        </Dialog>
    );
}
