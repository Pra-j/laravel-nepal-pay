<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Redirecting to {{ $gatewayName }}…</title>
</head>
<body>
    <form id="nepal-pay-form" method="POST" action="{{ $action }}">
        @foreach ($fields as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <p>Redirecting to {{ $gatewayName }}…</p>
        <button type="submit">Continue to {{ $gatewayName }}</button>
    </form>
    <script @if ($nonce) nonce="{{ $nonce }}" @endif>document.getElementById('nepal-pay-form').submit();</script>
</body>
</html>
