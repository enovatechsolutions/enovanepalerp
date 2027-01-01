{{-- Terms and privacy are drafts. Have a lawyer check them before the server takes paying customers. --}}
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') — {{ config('app.name') }}</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Urbanist:wght@400;500;600;700&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css'])
</head>
<body style="background: var(--bg)">
    <main class="mx-auto max-w-2xl p-4 py-10">
        <article class="card p-8 space-y-4 text-sm leading-relaxed [&_h2]:text-base [&_h2]:font-semibold [&_h2]:pt-3 [&_ul]:list-disc [&_ul]:pl-5 [&_ul]:space-y-1" style="color: var(--ink-2)">
            <h1 class="text-xl font-bold tracking-tight" style="color: var(--ink)">@yield('title')</h1>
            @yield('content')
            <h2>Contact</h2>
            <p>
                {{ $operator }}{{ $email ? ", {$email}" : '' }}
            </p>
        </article>
        <p class="mt-4 text-center text-xs" style="color: var(--muted)">
            <a href="/terms" class="underline">Terms of Service</a> · <a href="/privacy" class="underline">Privacy Policy</a> · <a href="/login" class="underline">Sign In</a>
        </p>
    </main>
</body>
</html>
