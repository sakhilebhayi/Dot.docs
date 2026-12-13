@php
    /*
     * A template drawn as a document, for the gallery's preview frame (T5). The page is only the paper: the
     * gallery around the frame carries the name and the Use it button. The template's own Document Style, in
     * 'share' mode, styles everything inside .paper; the shell's tokens style the desk. The paper is scaled to
     * the frame's width (template-preview in shell.css), because a frame is narrower than an A4 sheet.
     */
    $cookieTheme = request()->cookie('theme');
    $theme = $cookieTheme === 'dark' ? 'dark' : ($cookieTheme === 'light' ? 'light' : 'system');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dot-roboto {{ $theme === 'system' ? '' : $theme }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="{{ $theme === 'dark' ? 'dark light' : 'light dark' }}">
    <meta name="robots" content="noindex">
    <title>{{ $template->name }} · {{ config('app.name') }}</title>
    <link rel="stylesheet" href="{{ asset('dot-ui/css/dot-roboto.min.css') }}">
    <link rel="stylesheet" href="{{ asset('dot-ui/css/dot-type.min.css') }}">
    @vite(['resources/css/app.css', 'resources/css/paper.css'])
</head>
<body class="template-preview">
    <main class="canvas" aria-label="Preview of {{ $template->name }}">
        <style id="doc-style">{!! $styleCss !!}</style>
        <article class="paper">
            {!! $body !!}
        </article>
    </main>
</body>
</html>
