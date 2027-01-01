<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $payload['subject'] }}</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f6f4f1; color: #1c1517; padding: 24px; margin: 0;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #e5dedd; border-radius: 12px; overflow: hidden;">
        <div style="background: #d4502a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 12px; text-transform: uppercase; letter-spacing: 0.08em; opacity: 0.9;">
                {{ config('app.name') }}
            </div>
            <h1 style="margin: 6px 0 0; font-size: 20px; font-weight: 700;">
                {{ $payload['subject'] }}
            </h1>
        </div>

        <div style="padding: 24px; font-size: 14px; line-height: 1.55;">
            @foreach ($payload['paragraphs'] as $paragraph)
                <p style="margin-top: 0; white-space: pre-line;">{{ $paragraph }}</p>
            @endforeach

            <div style="margin: 18px 0 0;">
                <a href="{{ $payload['url'] }}" style="display: inline-block; background: #d4502a; color: #ffffff; text-decoration: none; font-weight: 600; padding: 10px 18px; border-radius: 8px;">
                    {{ $payload['button'] }}
                </a>
            </div>

            @if ($payload['contact_email'])
                <p style="font-size: 12px; color: #685b5f; margin: 18px 0 0;">
                    Questions? Write to {{ $payload['contact_email'] }}.
                </p>
            @endif
        </div>
    </div>
</body>
</html>
