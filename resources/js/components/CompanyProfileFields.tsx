import { useId } from 'react';

const FIELDS = [
    { key: 'company_name', label: 'Company Display Name *', placeholder: 'e.g. Himal Traders', required: true },
    { key: 'legal_name', label: 'Legal Registered Name', placeholder: 'e.g. Himal Traders Pvt. Ltd.', required: false },
    { key: 'pan_number', label: 'PAN Number (9 digits)', placeholder: '9 digits', required: false },
    { key: 'city', label: 'City *', placeholder: 'e.g. Pokhara', required: true },
    { key: 'province', label: 'Province *', placeholder: 'e.g. Gandaki', required: true },
] as const;

export type CompanyProfile = Record<(typeof FIELDS)[number]['key'], string>;

export const EMPTY_COMPANY_PROFILE: CompanyProfile = {
    company_name: '',
    legal_name: '',
    pan_number: '',
    city: '',
    province: '',
};

interface CompanyProfileFieldsProps {
    values: CompanyProfile;
    onChange: (values: CompanyProfile) => void;
}

/** What the server needs to know about a new company, whoever creates it. */
export function CompanyProfileFields({ values, onChange }: CompanyProfileFieldsProps) {
    const id = useId();

    return (
        <>
            {FIELDS.map((field) => (
                <div key={field.key}>
                    <label className="field-label" htmlFor={`${id}-${field.key}`}>
                        {field.label}
                    </label>
                    <input
                        id={`${id}-${field.key}`}
                        required={field.required}
                        placeholder={field.placeholder}
                        value={values[field.key]}
                        onChange={(e) => onChange({ ...values, [field.key]: e.target.value })}
                        className={`input w-full ${field.key === 'pan_number' ? 'font-mono' : ''}`}
                    />
                </div>
            ))}
        </>
    );
}
