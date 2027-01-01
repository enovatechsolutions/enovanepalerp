import { useState } from 'react';
import { ChevronsUpDown, Plus } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { CompanyList } from './CompanyList';
import { Dialog } from './Dialog';

/** Names the open company. It is a button only when there is another company to open or the right to create one. */
export function CompanySwitcher() {
    const { company, companies, canCreateCompany, switchCompany } = useAuth();
    const navigate = useNavigate();
    const [open, setOpen] = useState(false);

    if (!company) return null;

    if (companies.length < 2 && !canCreateCompany) {
        return (
            <span className="truncate max-w-[220px]" style={{ color: 'var(--ink)' }} title={company.company_name}>
                {company.company_name}
            </span>
        );
    }

    return (
        <>
            <button
                type="button"
                onClick={() => setOpen(true)}
                aria-haspopup="dialog"
                aria-label={`Company: ${company.company_name}. Change company`}
                title={company.company_name}
                className="btn btn--sm min-w-0 max-w-[220px]"
            >
                <span className="truncate">{company.company_name}</span>
                <ChevronsUpDown className="w-3.5 h-3.5 shrink-0" />
            </button>

            {open && (
                <Dialog
                    title="Change Company"
                    subtitle="The app loads again with the company you choose. Anything you have not saved on this page is lost."
                    onClose={() => setOpen(false)}
                >
                    <CompanyList
                        onChoose={(companyId) => (companyId === company.id ? setOpen(false) : switchCompany(companyId))}
                    />
                    <div className="flex justify-end gap-2 pt-2">
                        {canCreateCompany && (
                            <button type="button" onClick={() => navigate('/companies/new')} className="btn btn--sm">
                                <Plus className="w-3.5 h-3.5" /> New Company
                            </button>
                        )}
                        <button type="button" onClick={() => setOpen(false)} className="btn btn--sm">
                            Cancel
                        </button>
                    </div>
                </Dialog>
            )}
        </>
    );
}
