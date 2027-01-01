import React from 'react';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { AuthProvider, useAuth } from './context/AuthContext';
import { Layout } from './components/Layout';
import { LoginPage } from './pages/LoginPage';
import { DashboardPage } from './pages/DashboardPage';
import { CompanySettingsPage } from './pages/CompanySettingsPage';
import { FiscalYearsPage } from './pages/FiscalYearsPage';
import { TaxConfigPage } from './pages/TaxConfigPage';
import { UsersPage } from './pages/UsersPage';
import { ClientsPage } from './pages/ClientsPage';
import { VendorsPage } from './pages/VendorsPage';
import { ItemsPage } from './pages/ItemsPage';
import { AccountsPage } from './pages/AccountsPage';
import { AttendancePage } from './pages/AttendancePage';
import { EmployeesPage } from './pages/EmployeesPage';
import { IrdFilingPage } from './pages/IrdFilingPage';
import { JournalsPage } from './pages/JournalsPage';
import { PayrollPage } from './pages/PayrollPage';
import { SalesPage } from './pages/SalesPage';
import { PurchasesPage } from './pages/PurchasesPage';
import { PaymentsPage } from './pages/PaymentsPage';
import { ReimbursementsPage } from './pages/ReimbursementsPage';
import { BankReconciliationPage } from './pages/BankReconciliationPage';
import { FixedAssetsPage } from './pages/FixedAssetsPage';
import { VatReportsPage } from './pages/VatReportsPage';
import { FinancialReportsPage } from './pages/FinancialReportsPage';
import { AuditLogsPage } from './pages/AuditLogsPage';
import { BillsArchivePage } from './pages/BillsArchivePage';
import { SharedBillPublicPage } from './pages/SharedBillPublicPage';

function ProtectedRoute({ children }: { children: React.ReactNode }) {
    const { user, loading } = useAuth();
    if (loading) {
        return (
            <div
                className="min-h-screen flex items-center justify-center text-sm font-medium"
                style={{ background: 'var(--bg)', color: 'var(--muted)' }}
            >
                Loading Enova ERP…
            </div>
        );
    }
    if (!user) {
        return <Navigate to="/login" replace />;
    }
    return <>{children}</>;
}

export function App() {
    return (
        <AuthProvider>
            <BrowserRouter>
                <Routes>
                    <Route path="/login" element={<LoginPage />} />
                    <Route path="/shared-bill/:token" element={<SharedBillPublicPage />} />
                    <Route
                        path="/"
                        element={
                            <ProtectedRoute>
                                <Layout />
                            </ProtectedRoute>
                        }
                    >
                        <Route index element={<DashboardPage />} />
                        <Route path="clients" element={<ClientsPage />} />
                        <Route path="vendors" element={<VendorsPage />} />
                        <Route path="items" element={<ItemsPage />} />
                        <Route path="accounts" element={<AccountsPage />} />
                        <Route path="company-settings" element={<CompanySettingsPage />} />
                        <Route path="fiscal-years" element={<FiscalYearsPage />} />
                        <Route path="tax-config" element={<TaxConfigPage />} />
                        <Route path="users" element={<UsersPage />} />
                        <Route path="sales" element={<SalesPage />} />
                        <Route path="purchases" element={<PurchasesPage />} />
                        <Route path="bills" element={<BillsArchivePage />} />
                        <Route path="payments" element={<PaymentsPage />} />
                        <Route path="reimbursements" element={<ReimbursementsPage />} />
                        <Route path="bank-reconciliation" element={<BankReconciliationPage />} />
                        <Route path="fixed-assets" element={<FixedAssetsPage />} />
                        <Route path="journals" element={<JournalsPage />} />
                        <Route path="vat-reports" element={<VatReportsPage />} />
                        <Route path="ird-filing" element={<IrdFilingPage />} />
                        <Route path="financial-reports" element={<FinancialReportsPage />} />
                        <Route path="employees" element={<EmployeesPage />} />
                        <Route path="attendance" element={<AttendancePage />} />
                        <Route path="payroll" element={<PayrollPage />} />
                        <Route path="audit-logs" element={<AuditLogsPage />} />
                    </Route>
                </Routes>
            </BrowserRouter>
        </AuthProvider>
    );
}
