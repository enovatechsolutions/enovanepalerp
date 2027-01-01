import { Link } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { bothCalendars, whenItEnds } from '../lib/plan';

const WARN_DAYS_BEFORE = 7;

/** Above every page when the plan of the open company has ended, and for administrators in its last days. */
export function PlanNotice() {
    const { company, isAdmin } = useAuth();
    const plan = company?.plan;

    if (!plan?.ends_on || plan.days_left === null) return null;

    const hasEnded = plan.state === 'ended';
    if (!hasEnded && (!isAdmin || plan.days_left > WARN_DAYS_BEFORE)) return null;

    return (
        <div
            role="status"
            className={`alert ${hasEnded ? 'alert--warn' : 'alert--info'} mb-6 flex flex-wrap items-center justify-between gap-3 no-print`}
        >
            <p className="min-w-0">
                {hasEnded ? (
                    <>
                        The plan of <strong>{company?.company_name}</strong> ended on {bothCalendars(plan.ends_on)}. You can read
                        and export everything, but not add or change records.
                        {!isAdmin && ' Ask an administrator of your company to pay.'}
                    </>
                ) : (
                    <>
                        The plan of <strong>{company?.company_name}</strong> ends {whenItEnds(plan.days_left)}, on{' '}
                        {bothCalendars(plan.ends_on)}.
                    </>
                )}
            </p>
            {isAdmin && (
                <Link to="/billing" className="btn btn--sm">
                    Open Billing
                </Link>
            )}
        </div>
    );
}
