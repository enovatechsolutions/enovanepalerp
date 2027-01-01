@extends('legal.layout')

@section('title', 'Terms of Service')

@section('content')
    <p>
        These terms are an agreement between you and {{ $operator }} ("we") about the use of {{ config('app.name') }} on this
        server. You accept them when you create a company. You accept them for the company too, so you must be allowed to act
        for it.
    </p>

    <h2>What the service is</h2>
    <p>
        The service keeps records of sales, purchases, payments, salaries and taxes, and helps you to prepare your filings. It
        is not approved by the Inland Revenue Department of Nepal. It does not file anything for you and it does not replace an
        accountant. You are responsible for your bills, your books and your filings, and for checking every figure before you
        use it.
    </p>

    <h2>Your account</h2>
    <ul>
        <li>Give correct details about yourself and your company.</li>
        <li>Keep your password secret. Tell us at once when somebody else may know it.</li>
        <li>The administrators of a company decide who can open its books, and are responsible for these people.</li>
    </ul>

    <h2>Approval, free trial and payment</h2>
    <ul>
        <li>We check each new company before it can be used, and we can refuse one.</li>
        <li>An approved company can use everything for {{ $trialDays }} days for free.</li>
        <li>After that you pay in advance for a month or a year, at the prices shown under Billing. You pay by bank transfer and upload the deposit slip. The time counts when we have approved the slip.</li>
        <li>Time that is paid for is not paid back, unless the law requires it.</li>
        <li>We can change the prices. A new price never applies to time that you have already paid for.</li>
    </ul>

    <h2>When your time ends</h2>
    <p>
        You can still sign in, read your books and export them, but not add or change records. We do not delete your records
        because a payment is missing. You can stop using the service at any time.
    </p>

    <h2>Your records</h2>
    <p>
        Your records belong to you. We use them only to run the service, as the <a href="/privacy" class="underline">Privacy
        Policy</a> explains. We make backups, but no backup is perfect: export your reports regularly and keep the documents
        that the law requires you to keep.
    </p>

    <h2>What is not allowed</h2>
    <ul>
        <li>Records of somebody else's business without their permission, or records that are meant to deceive.</li>
        <li>Attempts to open the books of another company, or to disturb the service.</li>
        <li>Files that contain viruses or break the law.</li>
    </ul>
    <p>We can close a company that breaks these rules. Where we can, we tell you first and let you export your records.</p>

    <h2>Liability</h2>
    <p>
        We work carefully, but we do not promise that the service is always available or free of mistakes. As far as the law
        allows, we are not liable for lost profit, penalties or other indirect damage, and never for more than you paid us in
        the last twelve months.
    </p>

    <h2>Changes and law</h2>
    <p>
        When we change these terms, we tell the administrators of each company before the change applies. These terms follow the
        law of Nepal.
    </p>
@endsection
