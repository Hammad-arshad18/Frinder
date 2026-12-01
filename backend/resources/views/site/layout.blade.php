<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Frinder: free dating, nothing locked')</title>
    <meta name="description" content="@yield('description', 'Frinder is a free dating app. Swiping, matching, chat and every filter, with no paywall and no ads. Download it for Android.')">
    <meta name="theme-color" content="#000000">
    <meta name="color-scheme" content="dark">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Frinder">
    <meta property="og:title" content="@yield('title', 'Frinder: free dating, nothing locked')">
    <meta property="og:description" content="@yield('description', 'Frinder is a free dating app. Swiping, matching, chat and every filter, with no paywall and no ads.')">
    <meta property="og:url" content="{{ url()->current() }}">
    <link rel="icon" type="image/png" sizes="48x48" href="{{ asset('images/favicon-48.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/apple-touch-icon.png') }}">
    <link rel="preload" href="{{ asset('fonts/BricolageGrotesque_800ExtraBold.ttf') }}" as="font" type="font/ttf" crossorigin>
    <style>
        /* Bricolage Grotesque, SIL Open Font License (fonts/OFL.txt). Self-hosted: no third-party requests. */
        @font-face { font-family: "Bricolage"; font-weight: 500; font-display: swap; src: url("{{ asset('fonts/BricolageGrotesque_500Medium.ttf') }}") format("truetype"); }
        @font-face { font-family: "Bricolage"; font-weight: 700; font-display: swap; src: url("{{ asset('fonts/BricolageGrotesque_700Bold.ttf') }}") format("truetype"); }
        @font-face { font-family: "Bricolage"; font-weight: 800; font-display: swap; src: url("{{ asset('fonts/BricolageGrotesque_800ExtraBold.ttf') }}") format("truetype"); }

        /* Same tokens as mobile/src/theme.ts: stickers on black. Colour is always a solid block with ink on top. */
        :root {
            --bg: #000000;
            --card: #141416;
            --card-alt: #222226;
            --border: #26262B;
            --text: #FFFFFF;
            --muted: #A6A6B0;
            --ink: #0A0A0A;
            --pink: #FF5C8A;
            --sun: #FFD43B;
            --lilac: #B8A1FF;
            --mint: #4ADE9C;
            --display: "Bricolage", ui-sans-serif, system-ui, sans-serif;
            --body: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
            --r-sm: 12px;
            --r-md: 16px;
            --r-lg: 22px;
            --r-xl: 32px;
            --wrap: 1120px;
            --gutter: clamp(20px, 5vw, 40px);
        }

        *, *::before, *::after { box-sizing: border-box; }
        html { -webkit-text-size-adjust: 100%; scroll-behavior: smooth; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 17px/1.55 var(--body); -webkit-font-smoothing: antialiased; }
        img, svg { display: block; }
        a { color: inherit; }
        h1, h2, h3 { font-family: var(--display); font-weight: 800; margin: 0; letter-spacing: -0.035em; line-height: 1; text-wrap: balance; }
        p { margin: 0; text-wrap: pretty; }

        :focus-visible { outline: 3px solid var(--text); outline-offset: 3px; border-radius: 6px; }
        .skip { position: absolute; left: 12px; top: -60px; z-index: 10; background: var(--text); color: var(--ink); padding: 10px 16px; border-radius: 999px; font-weight: 700; text-decoration: none; }
        .skip:focus { top: 12px; }
        .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

        .wrap { max-width: var(--wrap); margin: 0 auto; padding: 0 var(--gutter); }

        /* Header */
        .top { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding-block: 20px; }
        .wordmark { display: inline-flex; align-items: center; gap: 4px; text-decoration: none; font-family: var(--display); font-weight: 800; font-size: 28px; letter-spacing: -0.05em; line-height: 1; }
        .wordmark .flame { width: 28px; height: 28px; color: var(--pink); }

        /* Buttons: white is for the thing you should tap next. */
        .btn { display: inline-flex; align-items: center; justify-content: center; gap: 10px; min-height: 48px; padding: 0 22px; border-radius: 999px; font: 700 16px/1 var(--body); text-decoration: none; white-space: nowrap; transition: transform .16s ease, background-color .16s ease; }
        .btn svg { width: 20px; height: 20px; flex: none; }
        .btn-primary { background: var(--text); color: var(--ink); }
        .btn-primary:hover { background: var(--sun); }
        .btn-primary:active { transform: scale(.97); }
        .btn-lg { min-height: 60px; padding: 0 30px; font-size: 18px; }
        .btn-quiet { background: var(--card-alt); color: var(--text); }
        .btn-quiet:hover { background: #2E2E33; }

        /* Footer */
        .foot { border-top: 1px solid var(--border); margin-top: clamp(72px, 12vw, 140px); padding-block: 36px 48px; color: var(--muted); font-size: 15px; }
        .foot-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 20px 32px; }
        .foot nav ul { display: flex; flex-wrap: wrap; gap: 8px 24px; list-style: none; margin: 0; padding: 0; }
        .foot nav a { text-decoration: none; }
        .foot nav a:hover { color: var(--text); text-decoration: underline; text-underline-offset: 4px; }
        .foot .wordmark { font-size: 22px; color: var(--text); }
        .foot .wordmark .flame { width: 22px; height: 22px; }

        @media (prefers-reduced-motion: reduce) {
            html { scroll-behavior: auto; }
            *, *::before, *::after { transition: none !important; animation: none !important; }
        }
    </style>
    @stack('styles')
</head>
<body>
    <a class="skip" href="#main">Skip to content</a>

    <header class="wrap top">
        <a class="wordmark" href="{{ route('home') }}" aria-label="Frinder home">
            @include('site.partials.flame', ['class' => 'flame'])<span aria-hidden="true">frinder</span>
        </a>
        @yield('header-action')
    </header>

    <main id="main">
        @yield('content')
    </main>

    <footer class="wrap foot">
        <div class="foot-row">
            <a class="wordmark" href="{{ route('home') }}" aria-label="Frinder home">
                @include('site.partials.flame', ['class' => 'flame'])<span aria-hidden="true">frinder</span>
            </a>
            <nav aria-label="Legal">
                <ul>
                    <li><a href="{{ route('legal', 'terms') }}">Terms</a></li>
                    <li><a href="{{ route('legal', 'privacy') }}">Privacy</a></li>
                    <li><a href="{{ route('legal', 'guidelines') }}">Community guidelines</a></li>
                    <li><a href="{{ route('legal', 'safety') }}">Safety tips</a></li>
                </ul>
            </nav>
        </div>
        <p style="margin-top: 20px">&copy; {{ date('Y') }} Frinder. Free to use, with no ads.</p>
    </footer>
</body>
</html>
