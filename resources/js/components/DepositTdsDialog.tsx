import React, { useState } from 'react';
import { apiRequest, ApiError, formatMoney } from '../lib/api';
import { BankAccount } from '../types';
import { Dialog } from './Dialog';

interface DepositTdsDialogProps {
    tds: { id: number; bs_period: string; tds_amount_npr: string; party?: { name: string } | null };
    banks: BankAccount[];
    depositDate: string;
    onClose: () => void;
    onDeposited: () => void;
}

export function DepositTdsDialog({ tds, banks, depositDate, onClose, onDeposited }: DepositTdsDialogProps) {
    const nprAccounts = banks.filter((b) => b.currency_code === 'NPR' && b.is_active);
    const [bankId, setBankId] = useState(nprAccounts.length === 1 ? String(nprAccounts[0].id) : '');
    const [voucherNo, setVoucherNo] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);

    const close = () => {
        if (!saving) onClose();
    };

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);
        setSaving(true);
        try {
            await apiRequest(`/tds-entries/${tds.id}/settle`, {
                method: 'POST',
                body: JSON.stringify({
                    bank_account_id: Number(bankId),
                    settlement_date: depositDate,
                    voucher_no: voucherNo,
                }),
            });
            onDeposited();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : 'Failed to settle TDS');
            setSaving(false);
        }
    };

    return (
        <Dialog
            title="Deposit TDS to IRD"
            subtitle={`${formatMoney(tds.tds_amount_npr)} withheld from ${tds.party?.name ?? 'the party'}, BS period ${tds.bs_period}`}
            onClose={close}
        >
            {error && (
                <div role="alert" className="alert alert--bad">
                    {error}
                </div>
            )}
            <form onSubmit={handleSubmit} className="space-y-3">
                <div>
                    <label className="label" htmlFor="tds-deposit-account">
                        Paid From NPR Bank / Cash Account *
                    </label>
                    <select
                        id="tds-deposit-account"
                        className="select w-full"
                        value={bankId}
                        onChange={(e) => setBankId(e.target.value)}
                        required
                    >
                        <option value="">{nprAccounts.length > 0 ? 'Select NPR Bank / Cash' : 'No active NPR account'}</option>
                        {nprAccounts.map((b) => (
                            <option key={b.id} value={b.id}>
                                {b.account_name} {b.is_cash ? '(Cash)' : ''}
                            </option>
                        ))}
                    </select>
                </div>
                <div>
                    <label className="label" htmlFor="tds-deposit-voucher">
                        IRD e-TDS Deposit Voucher Number *
                    </label>
                    <input
                        id="tds-deposit-voucher"
                        className="input w-full font-mono"
                        value={voucherNo}
                        onChange={(e) => setVoucherNo(e.target.value)}
                        maxLength={100}
                        required
                    />
                </div>
                <div className="flex justify-end gap-2 pt-2">
                    <button type="button" onClick={close} disabled={saving} className="btn btn--sm">
                        Cancel
                    </button>
                    <button type="submit" disabled={saving} className="btn btn--sm btn--primary">
                        {saving ? 'Saving...' : 'Deposit to IRD'}
                    </button>
                </div>
            </form>
        </Dialog>
    );
}
