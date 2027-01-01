/** The server writes this tag into the page only while its operator lets people sign up. */
export const signupIsOpen = document.querySelector('meta[name="company-signup"]') !== null;

const trialTag = document.querySelector<HTMLMetaElement>('meta[name="cloud-trial-days"]');

/** Null unless this server is a cloud service, where each new company needs an approval and accepted terms. */
export const cloudTrialDays: number | null = trialTag ? Number(trialTag.content) : null;
