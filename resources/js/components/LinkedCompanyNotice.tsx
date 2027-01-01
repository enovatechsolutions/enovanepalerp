import { useEffect } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { linkedCompanyId, withoutLinkedCompany } from '../lib/links';

/** Shown when the address was made for another company, for example in a reminder email. It never switches by itself. */
export function LinkedCompanyNotice() {
    const { company, companies, switchCompany } = useAuth();
    const location = useLocation();
    const navigate = useNavigate();

    const path = `${location.pathname}${location.search}${location.hash}`;
    const linkedId = linkedCompanyId(path);
    const isOpenCompany = linkedId !== null && linkedId === company?.id;

    useEffect(() => {
        if (isOpenCompany) navigate(withoutLinkedCompany(path), { replace: true });
    }, [isOpenCompany, path]);

    if (!company || linkedId === null || isOpenCompany) return null;

    const linkedCompany = companies.find((option) => option.id === linkedId);
    const stay = () => navigate(withoutLinkedCompany(path), { replace: true });

    return (
        <div role="alert" className="alert alert--warn mb-6 flex flex-wrap items-center justify-between gap-3 no-print">
            <p className="min-w-0">
                {linkedCompany ? (
                    <>
                        This link is for <strong>{linkedCompany.name}</strong>, but you have{' '}
                        <strong>{company.company_name}</strong> open. The page below shows {company.company_name}.
                    </>
                ) : (
                    <>
                        This link is for a company you cannot open. The page below shows{' '}
                        <strong>{company.company_name}</strong>.
                    </>
                )}
            </p>
            <div className="flex flex-wrap gap-2">
                {linkedCompany && (
                    <button
                        type="button"
                        onClick={() => switchCompany(linkedCompany.id, withoutLinkedCompany(path))}
                        className="btn btn--sm btn--primary max-w-full"
                    >
                        <span className="truncate">Open {linkedCompany.name}</span>
                    </button>
                )}
                <button type="button" onClick={stay} className="btn btn--sm max-w-full">
                    <span className="truncate">Stay in {company.company_name}</span>
                </button>
            </div>
        </div>
    );
}
