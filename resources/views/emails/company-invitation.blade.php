<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Invitation</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f6f4f1; color: #1c1517; padding: 24px; margin: 0;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #e5dedd; border-radius: 12px; overflow: hidden;">
        <div style="background: #d4502a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 12px; text-transform: uppercase; letter-spacing: 0.08em; opacity: 0.9;">
                Invitation
            </div>
            <h1 style="margin: 6px 0 0; font-size: 20px; font-weight: 700;">
                {{ $payload['company_name'] }}
            </h1>
        </div>

        <div style="padding: 24px; font-size: 14px; line-height: 1.55;">
            <p style="margin-top: 0;">
                <strong>{{ $payload['company_name'] }}</strong> invites you to work in its books{{ $payload['designation'] ? " as {$payload['designation']}" : '' }}, with the login you already have: {{ $payload['email'] }}.
            </p>
            <p>
                You need your current password, and you choose a new one. You are then signed out on all your devices. This keeps people who know your current password out of this company.
            </p>

            <div style="margin: 18px 0;">
                <a href="{{ $payload['invitation_url'] }}" style="display: inline-block; background: #d4502a; color: #ffffff; text-decoration: none; font-weight: 600; padding: 10px 18px; border-radius: 8px;">
                    View Invitation
                </a>
            </div>

            <p style="font-size: 12px; color: #685b5f; margin-bottom: 0;">
                This link works once, until {{ $payload['expires_at'] }}. If you did not expect this invitation, ignore this message.
            </p>
        </div>
    </div>
</body>
</html>
