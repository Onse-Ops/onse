<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>{{ $name }}</title>
<style>
:root { color-scheme: light dark; }
body { margin: 0; min-height: 100vh; min-height: 100dvh; display: grid; place-items: center; font: 1rem/1.5 system-ui, sans-serif; }
main { max-width: 22rem; padding: 1.5rem; text-align: center; }
h1 { font-size: 1.25rem; margin: 0 0 .5rem; }
p { margin: 0 0 1.5rem; opacity: .75; }
button { font: inherit; font-weight: 500; min-height: 2.75rem; padding: 0 1.25rem; border: 1px solid; border-radius: .5rem; background: none; color: inherit; }
</style>
</head>
<body>
<main>
<h1>{{ __('No connection') }}</h1>
<p>{{ __(':name can’t be reached. Check your internet connection, and the VPN if you use one.', ['name' => $name]) }}</p>
<button type="button" onclick="location.reload()">{{ __('Try again') }}</button>
</main>
<script>addEventListener('online', () => location.reload());</script>
</body>
</html>
