<!DOCTYPE html>
<html
    lang="{{ str_replace('_', '-', app()->getLocale()) }}"
    @class(['dark' => ($appearance ?? '') === 'dark', 'win95' => ($appearance ?? '') === 'win95'])
>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                {{-- A page in a window of the Windows 95 desktop, see resources/js/lib/framed.ts --}}
                document.documentElement.classList.toggle('framed', !!window.frameElement);

                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }

                {{-- The window of the Windows 95 desktop starts where it was left, see Desktop95.vue --}}
                if (appearance === 'win95' && !window.frameElement) {
                    try {
                        const place = JSON.parse(localStorage.getItem('win95-place'));
                        if (place?.screen === `${window.innerWidth}x${window.innerHeight}`) {
                            const { dataset, style } = document.documentElement;
                            dataset.w95Place = '';
                            for (const key of ['x', 'y', 'w', 'h']) {
                                style.setProperty(`--w95-${key}`, `${Number(place[key])}px`);
                            }
                        }
                    } catch {}
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(0.965 0.007 80.7);
            }

            html.dark {
                background-color: oklch(0.21 0.012 215);
            }

            html.win95 {
                background-color: #008080;
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @fonts

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        {{-- What Clippy changed about this page, before anything is drawn; see composables/usePageChanges.ts --}}
        @foreach ($page['props']['pageChanges'] ?? [] as $change)
            @if ($change['css'] !== null && in_array($change['component'], [null, $page['component']], true))
                <style data-page-change="{{ $change['id'] }}">{!! str_replace('</', '<\/', $change['css']) !!}</style>
            @endif
        @endforeach
        <x-inertia::head>
            <title>{{ config('app.name', 'Jobs Tracker') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
