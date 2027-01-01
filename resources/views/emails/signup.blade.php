<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Sign Up</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f6f4f1; color: #1c1517; padding: 24px; margin: 0;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #e5dedd; border-radius: 12px; overflow: hidden;">
        <div style="background: #d4502a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 12px; text-transform: uppercase; letter-spacing: 0.08em; opacity: 0.9;">
                Sign Up
            </div>
            <h1 style="margin: 6px 0 0; font-size: 20px; font-weight: 700;">
                {{ config('app.name') }}
            </h1>
        </div>

        <div style="padding: 24px; font-size: 14px; line-height: 1.55;">
            @if ($payload['signup_url'])
                <p style="margin-top: 0;">
                    Confirm this email address to create your company. You then choose a password and enter the name and address of the company.
                </p>
            @else
                <p style="margin-top: 0;">
                    Somebody asked to sign up with this email address, but it already has a login. Sign in with it instead. If you do not know the password, ask the administrator of your company to reset it.
                </p>
            @endif

            <div style="margin: 18px 0;">
                <a href="{{ $payload['signup_url'] ?? $payload['login_url'] }}" style="display: inline-block; background: #d4502a; color: #ffffff; text-decoration: none; font-weight: 600; padding: 10px 18px; border-radius: 8px;">
                    {{ $payload['signup_url'] ? 'Confirm Email' : 'Sign In' }}
                </a>
            </div>

            <p style="font-size: 12px; color: #685b5f; margin-bottom: 0;">
                @if ($payload['signup_url'])
                    This link works for {{ $payload['valid_hours'] }} hours.
                @endif
                If you did not ask for this, ignore this message. Nothing was created or changed.
            </p>
        </div>
    </div>
</body>
</html>
