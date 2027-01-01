@extends('legal.layout')

@section('title', 'Privacy Policy')

@section('content')
    <p>This page explains what {{ $operator }} ("we") stores about you on this server, why, and who can see it.</p>

    <h2>What we store</h2>
    <ul>
        <li>Your name, your email address, and your password in a form that cannot be read back.</li>
        <li>The details of your company, and everything you and your colleagues enter or upload: customers, suppliers, bills, salaries, tax figures and files.</li>
        <li>A log of who did what and when, with the IP address and the browser that was used. It lets a company see who changed its books.</li>
        <li>The deposit slips you send us, and when you accepted the terms.</li>
    </ul>

    <h2>What we use it for</h2>
    <p>
        Only to run the service: to show you your books, to send you emails about your account, your filings and your plan, to
        check payments and to keep the server safe. We do not sell anything, and we show no advertising.
    </p>

    <h2>Who can see it</h2>
    <ul>
        <li>The people whom the administrators of your company let in. Companies cannot see each other.</li>
        <li>On our own page we see the name, PAN and city of your company, its administrators, its end date and its deposit slips. That page shows nothing from your books.</li>
        <li>We run the server and its backups, so we could technically reach the database. We look at your books only to solve a problem that you reported, or when the law requires it.</li>
        <li>The companies that provide the server and deliver the emails, as far as their work needs it.</li>
        <li>Anybody to whom you give the link and the password of a shared bill.</li>
    </ul>

    <h2>Your browser</h2>
    <p>
        The app keeps your sign-in, the company you opened last and your display settings in your browser. It uses no cookies for
        advertising or tracking. The pages load their font from Google, which therefore receives your IP address.
    </p>

    <h2>How long we keep it</h2>
    <p>
        As long as your company has an account here, also when its plan has ended. Ask us when you want your account or your
        company deleted. Copies can stay in our backups for some time after that. Export your records first: the law can require
        you to keep them.
    </p>

    <h2>Your rights</h2>
    <p>
        You can see, correct and export your records in the app at any time. Write to us for everything else: what we store about
        you, a correction, or deletion. If you work for a company that uses this service, ask its administrator first.
    </p>
@endsection
