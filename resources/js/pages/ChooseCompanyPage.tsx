import { Building2, LogOut, Plus } from 'lucide-react';
import { Link, useLocation } from 'react-router-dom';
import { CompanyList } from '../components/CompanyList';
import { StartShell } from '../components/StartShell';
import { useAuth } from '../context/AuthContext';
import { linkedCompanyId, localPath } from '../lib/links';

export function ChooseCompanyPage() {
    const { user, companies, canCreateCompany, companyLost, switchCompany, logout } = useAuth();
    const location = useLocation();

    const wantedPath = localPath(location.state?.from);
    const linkedId = linkedCompanyId(wantedPath);
    const linkedCompany = companies.find((option) => option.id === linkedId);

    return (
        <StartShell
            icon={<Building2 className="w-4 h-4" />}
            title="Choose a Company"
            subtitle={`Signed in as ${user?.name} (${user?.email})`}
        >
            <div className="space-y-4">
                {companyLost && (
                    <div role="alert" className="alert alert--warn">
                        You can no longer open the company you had open. Ask an administrator of that company if this is a
                        mistake.
                    </div>
                )}
                {linkedCompany && (
                    <div role="status" className="alert alert--info">
                        The link you opened is for <strong>{linkedCompany.name}</strong>.
                    </div>
                )}

                <CompanyList onChoose={(companyId) => switchCompany(companyId, wantedPath)} />

                {canCreateCompany && (
                    <Link to="/companies/new" className="btn w-full">
                        <Plus className="w-4 h-4" /> New Company
                    </Link>
                )}
                <button type="button" onClick={() => logout()} className="btn w-full">
                    <LogOut className="w-4 h-4" /> Sign Out
                </button>
            </div>
        </StartShell>
    );
}
