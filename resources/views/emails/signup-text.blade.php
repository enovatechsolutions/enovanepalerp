@if ($payload['signup_url'])
Confirm this email address to create your company in {{ config('app.name') }}. Open this link within {{ $payload['valid_hours'] }} hours:

{!! $payload['signup_url'] !!}
@else
Somebody asked to sign up for {{ config('app.name') }} with this email address, but it already has a login. Sign in with it instead:

{!! $payload['login_url'] !!}

If you do not know the password, ask the administrator of your company to reset it.
@endif

If you did not ask for this, ignore this message. Nothing was created or changed.
