import React from 'react';
import { BrowserRouter, Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { AuthProvider, useAuth } from './context/AuthContext';
import { Layout } from './components/Layout';
import { StartMessage } from './components/StartShell';
import { ChooseCompanyPage } from './pages/ChooseCompanyPage';
import { ConfirmSignupPage } from './pages/ConfirmSignupPage';
import { InvitationPage } from './pages/InvitationPage';
import { LoginPage } from './pages/LoginPage';
import { NewCompanyPage } from './pages/NewCompanyPage';
import { PlanClosedPage } from './pages/PlanClosedPage';
import { SessionErrorPage } from './pages/SessionErrorPage';
import { SignupPage } from './pages/SignupPage';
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
import { BillingPage } from './pages/BillingPage';
import { OperatorPage } from './pages/OperatorPage';
import { BillsArchivePage } from './pages/BillsArchivePage';
import { SharedBillPublicPage } from './pages/SharedBillPublicPage';

interface ProtectedRouteProps {
    children: React.ReactNode;
    /** False for the pages that choose or create a company. */
    needsCompany?: boolean;
}

function ProtectedRoute({ children, needsCompany = true }: ProtectedRouteProps) {
    const { user, company, loading, sessionError } = useAuth();
    const location = useLocation();

    if (loading) {
        return <StartMessage>Loading…</StartMessage>;
    }
    if (sessionError) {
        return <SessionErrorPage message={sessionError} />;
    }

    // The pages on the way pass the wanted address on, so that a link from an email survives signing in.
    const wantedPath = location.state?.from ?? `${location.pathname}${location.search}${location.hash}`;
    if (!user) {
        return <Navigate to="/login" replace state={{ from: wantedPath }} />;
    }
    if (needsCompany && !company) {
        return <Navigate to="/choose-company" replace state={{ from: wantedPath }} />;
    }
    if (needsCompany && (company?.plan?.state === 'waiting' || company?.plan?.state === 'refused')) {
        return <PlanClosedPage />;
    }
    return <>{children}</>;
}

export function App() {
    return (
        <AuthProvider>
            <BrowserRouter>
                <Routes>
                    <Route path="/login" element={<LoginPage />} />
                    <Route path="/signup" element={<SignupPage />} />
                    <Route path="/signup/confirm" element={<ConfirmSignupPage />} />
                    <Route path="/shared-bill/:token" element={<SharedBillPublicPage />} />
                    <Route path="/invitation/:token" element={<InvitationPage />} />
                    <Route
                        path="/choose-company"
                        element={
                            <ProtectedRoute needsCompany={false}>
                                <ChooseCompanyPage />
                            </ProtectedRoute>
                        }
                    />
                    <Route
                        path="/companies/new"
                        element={
                            <ProtectedRoute needsCompany={false}>
                                <NewCompanyPage />
                            </ProtectedRoute>
                        }
                    />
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
                        <Route path="billing" element={<BillingPage />} />
                        <Route path="operator" element={<OperatorPage />} />
                    </Route>
                </Routes>
            </BrowserRouter>
        </AuthProvider>
    );
}
