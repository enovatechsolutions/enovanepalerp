import React, { useEffect, useState } from 'react';
import { apiRequest, ApiError } from '../lib/api';
import { useOperatorAction } from '../lib/useOperatorAction';
import { OperatorCompany, Page } from '../types';
import { Dialog } from './Dialog';
import { DualDateInput } from './DualDateInput';
import { Pager } from './Pager';
import { RefuseForm } from './RefuseForm';

const STATES: Record<OperatorCompany['state'], { label: string; pill: string }> = {
    waiting: { label: 'Waiting for you', pill: 'pill--warn' },
    refused: { label: 'Refused', pill: 'pill--plain' },
    open: { label: 'Active', pill: 'pill--good' },
    ended: { label: 'Ended', pill: 'pill--bad' },
};

export function OperatorCompanies() {
    const [companies, setCompanies] = useState<Page<OperatorCompany> | null>(null);
    const [search, setSearch] = useState('');
    const [query, setQuery] = useState({ search: '', page: 1 });
    const [loadError, setLoadError] = useState<string | null>(null);
    const [refusing, setRefusing] = useState<OperatorCompany | null>(null);
    const [changing, setChanging] = useState<OperatorCompany | null>(null);
    const [endDate, setEndDate] = useState('');

    const load = () =>
        apiRequest<Page<OperatorCompany>>(`/operator/companies?${new URLSearchParams({ search: query.search, page: String(query.page) })}`)
            .then((page) => {
                setCompanies(page);
                setLoadError(null);
            })
            .catch((err) => setLoadError(err instanceof ApiError ? err.message : 'The companies could not be loaded.'));

    const { busy, notice, act } = useOperatorAction(() => {
        setRefusing(null);
        setChanging(null);
        load();
    });

    useEffect(() => {
        load();
    }, [query]);

    const handleSearch = (e: React.FormEvent) => {
        e.preventDefault();
        setQuery({ search, page: 1 });
    };

    const startChanging = (company: OperatorCompany) => {
        setEndDate(company.ends_on ?? '');
        setChanging(company);
    };

    const saveEndDate = (company: OperatorCompany, endsOn: string | null) =>
        act(
            `/operator/companies/${company.id}/end-date`,
            'PUT',
            { ends_on: endsOn },
            endsOn ? `The end date of ${company.name} is now ${endsOn}.` : `${company.name} has no end date now.`
        );

    return (
        <div className="space-y-4">
            {(notice || loadError) && (
                <div role="status" className={`alert alert--${notice?.kind ?? 'bad'}`}>
                    {notice?.text ?? loadError}
                </div>
            )}

            <section className="card card--flush">
                <div className="card__head">
                    <div>
                        <h2>Companies</h2>
                        <p>Companies that wait for you come first, then those that end soonest.</p>
                    </div>
                    <form onSubmit={handleSearch} className="flex gap-2">
                        <input
                            type="search"
                            aria-label="Company name"
                            placeholder="Company name"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            className="input input--sm"
                        />
                        <button type="submit" className="btn btn--sm">
                            Search
                        </button>
                    </form>
                </div>
                <div className="table-wrap">
                    <table className="table table--stack">
                        <thead>
                            <tr>
                                <th>Company</th>
                                <th>Administrator</th>
                                <th>Status</th>
                                <th>End Date</th>
                                <th className="r">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {companies?.data.length === 0 && (
                                <tr>
                                    <td colSpan={5} className="text-center py-8 muted">
                                        {query.search ? 'No company has this name.' : 'Nobody has signed up yet.'}
                                    </td>
                                </tr>
                            )}
                            {companies?.data.map((company) => (
                                <tr key={company.id}>
                                    <td className="m-main">
                                        <div className="font-semibold break-words">{company.name}</div>
                                        <div className="text-xs" style={{ color: 'var(--muted)' }}>
                                            {company.pan_number ? `PAN ${company.pan_number}` : 'No PAN'}
                                            {company.city && ` · ${company.city}`}
                                        </div>
                                    </td>
                                    <td className="m-sub">
                                        {company.administrators.map((person) => (
                                            <div key={person.email}>
                                                {person.name}{' '}
                                                <a href={`mailto:${person.email}`} className="underline">
                                                    {person.email}
                                                </a>
                                            </div>
                                        ))}
                                    </td>
                                    <td className="m-tag">
                                        <span className={`pill ${STATES[company.state].pill}`}>{STATES[company.state].label}</span>
                                    </td>
                                    <td className="m-end">
                                        {company.ends_on ??
                                            (company.state === 'open' || company.state === 'ended'
                                                ? 'None'
                                                : `Asked on ${new Date(company.created_at).toLocaleDateString()}`)}
                                        {company.refusal_reason && (
                                            <div className="text-xs whitespace-pre-line" style={{ color: 'var(--muted)' }}>
                                                {company.refusal_reason}
                                            </div>
                                        )}
                                    </td>
                                    <td className="r m-act">
                                        <div className="flex flex-wrap justify-end gap-2">
                                            {(company.state === 'waiting' || company.state === 'refused') && (
                                                <button
                                                    type="button"
                                                    disabled={busy}
                                                    onClick={() =>
                                                        act(
                                                            `/operator/companies/${company.id}/approve`,
                                                            'POST',
                                                            {},
                                                            `${company.name} is approved. The free trial starts today.`
                                                        )
                                                    }
                                                    className="btn btn--sm btn--primary"
                                                >
                                                    Approve
                                                </button>
                                            )}
                                            {company.state === 'waiting' && (
                                                <button type="button" disabled={busy} onClick={() => setRefusing(company)} className="btn btn--sm">
                                                    Refuse
                                                </button>
                                            )}
                                            {(company.state === 'open' || company.state === 'ended') && (
                                                <button type="button" disabled={busy} onClick={() => startChanging(company)} className="btn btn--sm">
                                                    Change End Date
                                                </button>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                {companies && <Pager page={companies} onChange={(page) => setQuery({ ...query, page })} />}
            </section>

            {refusing && (
                <Dialog title="Refuse Company" subtitle={refusing.name} onClose={() => setRefusing(null)}>
                    <RefuseForm
                        label="Refuse Company"
                        disabled={busy}
                        onRefuse={(reason) =>
                            act(`/operator/companies/${refusing.id}/refuse`, 'POST', { reason }, `${refusing.name} was refused.`)
                        }
                    />
                    <div className="flex justify-end">
                        <button type="button" onClick={() => setRefusing(null)} className="btn btn--sm">
                            Cancel
                        </button>
                    </div>
                </Dialog>
            )}

            {changing && (
                <Dialog
                    title="Change End Date"
                    subtitle={`${changing.name}. The last day on which records can be changed.`}
                    onClose={() => setChanging(null)}
                >
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            saveEndDate(changing, endDate);
                        }}
                        className="space-y-4"
                    >
                        <DualDateInput value={endDate} onChange={setEndDate} required defaultMode="ad" ariaLabel="End date" />
                        <div className="flex flex-wrap justify-end gap-2">
                            <button type="button" disabled={busy} onClick={() => saveEndDate(changing, null)} className="btn btn--sm">
                                Remove End Date
                            </button>
                            <button type="button" onClick={() => setChanging(null)} className="btn btn--sm">
                                Cancel
                            </button>
                            <button type="submit" disabled={busy || !endDate} className="btn btn--sm btn--primary">
                                Save
                            </button>
                        </div>
                    </form>
                </Dialog>
            )}
        </div>
    );
}
