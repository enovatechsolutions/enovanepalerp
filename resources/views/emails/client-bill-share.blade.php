<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Shared Bill</title>
</head>
<body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f6f4f1; color: #1c1517; padding: 24px; margin: 0;">
    <div style="max-width: 600px; margin: 0 auto; background: #ffffff; border: 1px solid #e5dedd; border-radius: 12px; overflow: hidden;">
        <div style="background: #d4502a; color: #ffffff; padding: 20px 24px;">
            <div style="font-size: 12px; text-transform: uppercase; letter-spacing: 0.08em; opacity: 0.9;">
                Secure Document Share
            </div>
            <h1 style="margin: 6px 0 0; font-size: 20px; font-weight: 700;">
                {{ $payload['company_legal_name'] }}
            </h1>
        </div>

        <div style="padding: 24px; font-size: 14px; line-height: 1.55;">
            <p style="margin-top: 0;">
                Hello {{ $payload['recipient_name'] ?? 'Client' }},
            </p>
            <p>
                A bill document has been shared with you from <strong>{{ $payload['company_name'] }}</strong>:
            </p>

            <div style="background: #f9f6f5; border: 1px solid #e5dedd; border-radius: 10px; padding: 14px 16px; margin: 16px 0;">
                <div style="font-weight: 700; margin-bottom: 6px;">{{ $payload['title'] }}</div>
                @if(!empty($payload['reference_no']))
                    <div style="font-size: 13px; color: #685b5f;">Reference #: <strong>{{ $payload['reference_no'] }}</strong></div>
                @endif
                @if(!empty($payload['bs_date']))
                    <div style="font-size: 13px; color: #685b5f;">Date: <strong>{{ $payload['bs_date'] }} BS</strong> ({{ $payload['bill_date'] ?? '' }})</div>
                @endif
                @if(!empty($payload['amount_npr']))
                    <div style="font-size: 13px; color: #685b5f;">Amount: <strong>NPR {{ $payload['amount_npr'] }}</strong></div>
                @endif
                <div style="font-size: 13px; color: #685b5f;">File: {{ $payload['file_name'] }}</div>
            </div>

            <div style="margin: 18px 0;">
                <a href="{{ $payload['share_url'] }}" style="display: inline-block; background: #d4502a; color: #ffffff; text-decoration: none; font-weight: 600; padding: 10px 18px; border-radius: 8px;">
                    View Bill Online
                </a>
            </div>

            @if(!empty($payload['require_email_otp']))
                <p style="background: #fff8eb; border: 1px solid #f5d89a; border-radius: 8px; padding: 10px 12px; font-size: 13px;">
                    <strong>Email Verification Required:</strong> Every time you open the link above, click <em>"Send Verification Code"</em> to receive a fresh one-time password at this email address.
                </p>
            @elseif(!empty($payload['plain_password']))
                <div style="background: #fff8eb; border: 1px solid #f5d89a; border-radius: 8px; padding: 12px 14px;">
                    <div style="font-size: 12px; color: #685b5f;">Access Password:</div>
                    <div style="font-size: 20px; font-family: monospace; font-weight: 700; letter-spacing: 0.1em; color: #1c1517;">
                        {{ $payload['plain_password'] }}
                    </div>
                </div>
            @endif

            @if(!empty($payload['expires_at']))
                <p style="font-size: 12px; color: #685b5f; margin-bottom: 0;">
                    This link expires on {{ $payload['expires_at'] }}.
                </p>
            @endif
        </div>
    </div>
</body>
</html>
