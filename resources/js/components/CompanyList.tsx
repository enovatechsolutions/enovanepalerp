import { useAuth } from '../context/AuthContext';

/** One button for each company of the signed-in person. */
export function CompanyList({ onChoose }: { onChoose: (companyId: string) => void }) {
    const { company, companies } = useAuth();

    return (
        <ul className="space-y-2">
            {companies.map((option) => {
                const isOpen = option.id === company?.id;
                return (
                    <li key={option.id}>
                        <button
                            type="button"
                            onClick={() => onChoose(option.id)}
                            aria-current={isOpen ? 'true' : undefined}
                            className="btn w-full justify-between!"
                        >
                            <span className="truncate">{option.name}</span>
                            {isOpen ? (
                                <span className="pill pill--good shrink-0">Open now</span>
                            ) : (
                                option.designation && (
                                    <span className="text-xs font-medium truncate" style={{ color: 'var(--muted)' }}>
                                        {option.designation}
                                    </span>
                                )
                            )}
                        </button>
                    </li>
                );
            })}
        </ul>
    );
}
