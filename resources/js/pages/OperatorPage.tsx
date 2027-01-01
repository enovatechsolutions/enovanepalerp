import { useState } from 'react';
import { Navigate } from 'react-router-dom';
import { OperatorCompanies } from '../components/OperatorCompanies';
import { OperatorPayments } from '../components/OperatorPayments';
import { OperatorSettings } from '../components/OperatorSettings';
import { PageHeader } from '../components/PageHeader';
import { Tabs } from '../components/Tabs';
import { useAuth } from '../context/AuthContext';

const TABS = [
    { key: 'companies', label: 'Companies' },
    { key: 'payments', label: 'Deposit Slips' },
    { key: 'settings', label: 'Payment Details' },
] as const;

export function OperatorPage() {
    const { isOperator } = useAuth();
    const [tab, setTab] = useState<(typeof TABS)[number]['key']>('companies');

    if (!isOperator) {
        return <Navigate to="/" replace />;
    }

    return (
        <div className="space-y-6">
            <PageHeader
                title="Cloud Operator"
                subtitle="New companies, payments and prices of this server. The books of a company are never shown here."
            />
            <Tabs items={TABS} value={tab} onChange={setTab} ariaLabel="Cloud operator" />
            {tab === 'companies' && <OperatorCompanies />}
            {tab === 'payments' && <OperatorPayments />}
            {tab === 'settings' && <OperatorSettings />}
        </div>
    );
}
