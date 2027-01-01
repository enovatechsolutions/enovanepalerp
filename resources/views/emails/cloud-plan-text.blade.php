{!! implode("\n\n", $payload['paragraphs']) !!}

{!! $payload['button'] !!}: {!! $payload['url'] !!}
@if ($payload['contact_email'])

Questions? Write to {!! $payload['contact_email'] !!}.
@endif
