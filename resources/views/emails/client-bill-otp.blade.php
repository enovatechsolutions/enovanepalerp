<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>One-Time Password</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f6f4f1; color: #1c1517; padding: 24px; margin: 0;">
    <div style="max-width: 520px; margin: 0 auto; background: #ffffff; border: 1px solid #e5dedd; border-radius: 12px; overflow: hidden;">
        <div style="background: #d4502a; color: #ffffff; padding: 18px 24px;">
            <h1 style="margin: 0; font-size: 18px; font-weight: 700;">
                {{ $payload['company_legal_name'] }}
            </h1>
        </div>
        <div style="padding: 24px; font-size: 14px; line-height: 1.55;">
            <p style="margin-top: 0;">
                Use the one-time verification code below to view <strong>{{ $payload['title'] }}</strong>:
            </p>
            <div style="background: #f9f6f5; border: 1px solid #e5dedd; border-radius: 10px; padding: 14px 16px; text-align: center; margin: 16px 0;">
                <span style="font-size: 26px; font-family: monospace; font-weight: 700; letter-spacing: 0.16em;">
                    {{ $payload['otp_code'] }}
                </span>
            </div>
            <p style="font-size: 12px; color: #685b5f; margin-bottom: 0;">
                This code is valid for 10 minutes and can be used once. If you did not request this, you can safely ignore this email.
            </p>
        </div>
    </div>
</body>
</html>
