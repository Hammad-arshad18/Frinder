@extends('site.layout')

@php
    $apkMeta = collect(['Version '.$apkVersion, $apkSize, 'Android '.$minAndroid.' or newer'])->filter()->implode(' · ');
@endphp

@push('styles')
<style>
    /* Hero */
    .hero { display: grid; gap: clamp(48px, 7vw, 72px); align-items: center; padding-block: clamp(32px, 6vw, 72px) clamp(56px, 9vw, 112px); }
    @media (min-width: 920px) { .hero { grid-template-columns: 1.15fr .85fr; } }
    .hero h1 { font-size: clamp(48px, 9vw, 96px); line-height: .94; }
    .tag { display: inline-block; background: var(--pink); color: var(--ink); padding: 0 .14em .04em; border-radius: .14em; transform: rotate(-2deg); }
    .lede { margin-top: 24px; max-width: 34ch; font-size: clamp(18px, 2.2vw, 21px); color: var(--muted); }
    .lede strong { color: var(--text); font-weight: 600; }
    .cta { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin-top: 36px; }
    .meta { margin-top: 14px; font-size: 14px; color: var(--muted); }

    /* Card stack: a drawing of the app's deck, not a screenshot. */
    .deck { position: relative; width: min(100%, 360px); margin-inline: auto; padding-top: 18px; }
    .deck-card { border-radius: var(--r-xl); }
    .deck-back { position: absolute; inset: 18px 0 92px; }
    .deck-back.lilac { background: var(--lilac); transform: rotate(-7deg) translate(-14px, 6px); }
    .deck-back.sun { background: var(--sun); transform: rotate(5deg) translate(14px, -4px); }
    .deck-front { position: relative; background: var(--card); padding: 18px; box-shadow: 0 24px 60px rgba(0, 0, 0, .6); }
    .card-top { display: flex; justify-content: space-between; align-items: center; gap: 8px; font-size: 14px; color: var(--muted); }
    .online { display: inline-flex; align-items: center; gap: 7px; }
    .online::before { content: ""; width: 9px; height: 9px; border-radius: 50%; background: var(--mint); }
    .prompt { margin-top: 14px; background: var(--pink); color: var(--ink); border-radius: var(--r-lg); padding: 22px 20px 24px; min-height: 220px; display: flex; flex-direction: column; justify-content: flex-end; }
    .prompt small { font-size: 14px; font-weight: 600; opacity: .72; }
    .prompt p { margin-top: 8px; font: 700 27px/1.08 var(--display); letter-spacing: -0.03em; }
    .chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; padding: 0; list-style: none; }
    .chips li { background: var(--card-alt); border-radius: 999px; padding: 7px 13px; font-size: 14px; font-weight: 600; }
    .sticker { position: absolute; z-index: 2; font: 800 22px/1 var(--display); letter-spacing: .02em; color: var(--ink); padding: 9px 14px 10px; border-radius: 12px; box-shadow: 0 8px 20px rgba(0, 0, 0, .45); }
    .sticker.like { background: var(--pink); top: 0; right: -10px; transform: rotate(10deg); }
    .sticker.super { background: var(--sun); bottom: 104px; right: -14px; transform: rotate(-8deg); }
    .actions { display: flex; justify-content: center; gap: 18px; margin-top: 22px; }
    .act { display: grid; place-items: center; width: 60px; height: 60px; border-radius: 50%; background: var(--card-alt); }
    .act svg { width: 26px; height: 26px; }
    .act.nope { color: var(--text); }
    .act.super { background: var(--sun); color: var(--ink); width: 52px; height: 52px; margin-top: 4px; }
    .act.like { background: var(--pink); color: var(--ink); }

    /* Sections */
    .section { padding-top: clamp(64px, 10vw, 120px); }
    .section h2 { font-size: clamp(36px, 6vw, 64px); max-width: 16ch; }
    .section .intro { margin-top: 18px; max-width: 52ch; color: var(--muted); font-size: 18px; }
    .section .intro a { color: var(--text); text-underline-offset: 4px; }

    .blocks { display: grid; gap: 16px; margin-top: 40px; }
    @media (min-width: 720px) { .blocks { grid-template-columns: 1fr 1fr; } }
    .block { color: var(--ink); border-radius: var(--r-xl); padding: clamp(26px, 4vw, 36px); min-height: 250px; display: flex; flex-direction: column; }
    .block svg { width: 40px; height: 40px; }
    .block h3 { margin-top: auto; padding-top: 36px; font-size: clamp(28px, 3.6vw, 36px); }
    .block p { margin-top: 10px; font-size: 17px; max-width: 40ch; }
    .b-pink { background: var(--pink); } .b-sun { background: var(--sun); } .b-lilac { background: var(--lilac); } .b-mint { background: var(--mint); }

    .safety { display: grid; gap: 14px; margin-top: 40px; padding: 0; list-style: none; }
    @media (min-width: 640px) { .safety { grid-template-columns: 1fr 1fr; } }
    @media (min-width: 1000px) { .safety { grid-template-columns: repeat(3, 1fr); } }
    .safety li { background: var(--card); border-radius: var(--r-lg); padding: 24px; }
    .safety .tick { display: grid; place-items: center; width: 34px; height: 34px; border-radius: 50%; background: var(--mint); color: var(--ink); }
    .safety .tick svg { width: 18px; height: 18px; }
    .safety h3 { margin-top: 18px; font-size: 22px; letter-spacing: -0.02em; line-height: 1.15; }
    .safety p { margin-top: 6px; color: var(--muted); font-size: 16px; }

    .steps { display: grid; gap: 14px; margin-top: 40px; padding: 0; list-style: none; counter-reset: step; }
    @media (min-width: 820px) { .steps { grid-template-columns: repeat(3, 1fr); } }
    .steps li { background: var(--card); border-radius: var(--r-lg); padding: 24px; }
    .num { display: grid; place-items: center; width: 44px; height: 44px; border-radius: 50%; color: var(--ink); font: 800 22px/1 var(--display); }
    .steps h3 { margin-top: 18px; font-size: 22px; letter-spacing: -0.02em; line-height: 1.15; }
    .steps p { margin-top: 6px; color: var(--muted); font-size: 16px; }

    .final { margin-top: 16px; background: var(--card); border-radius: var(--r-xl); padding: clamp(28px, 5vw, 48px); display: grid; gap: 24px; align-items: center; }
    @media (min-width: 820px) { .final { grid-template-columns: 1fr auto; } }
    .final h3 { font-size: clamp(28px, 4vw, 40px); }
    .final p { margin-top: 10px; color: var(--muted); }

    @media (max-width: 520px) {
        .top .btn { min-height: 44px; padding: 0 16px; font-size: 15px; }
        .cta .btn { width: 100%; }
    }
</style>
@endpush

@section('header-action')
    <a class="btn btn-primary" href="{{ $apkUrl }}" download>
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0-5-5m5 5 5-5M5 20h14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
        Download<span class="sr-only"> Frinder for Android</span>
    </a>
@endsection

@section('content')
<div class="wrap">
    <section class="hero" aria-labelledby="hero-title">
        <div>
            <h1 id="hero-title">Dating with <span class="tag">nothing</span> locked.</h1>
            <p class="lede">Frinder is a free dating app. <strong>Swiping, matching, chat and every filter</strong>, with no paywall and no ads.</p>
            <div class="cta">
                <a class="btn btn-primary btn-lg" href="{{ $apkUrl }}" download>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0-5-5m5 5 5-5M5 20h14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    Download for Android
                </a>
                <a class="btn btn-quiet btn-lg" href="#install">How to install</a>
            </div>
            <p class="meta">{{ $apkMeta }}</p>
        </div>

        <div class="deck" aria-hidden="true">
            <div class="deck-card deck-back lilac"></div>
            <div class="deck-card deck-back sun"></div>
            <span class="sticker like">LIKE</span>
            <span class="sticker super">SUPER</span>
            <div class="deck-card deck-front">
                <div class="card-top"><span>3 km away</span><span class="online">Active today</span></div>
                <div class="prompt">
                    <small>My ideal Sunday</small>
                    <p>Chai, a long walk and absolutely no plans after 4.</p>
                </div>
                <ul class="chips"><li>Coffee</li><li>Road trips</li><li>Books</li><li>Long-term</li></ul>
            </div>
            <div class="actions">
                <span class="act nope"><svg viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"/></svg></span>
                <span class="act super"><svg viewBox="0 0 24 24"><path d="M12 2.8l2.8 5.8 6.3.8-4.6 4.4 1.2 6.3L12 17l-5.7 3.1 1.2-6.3-4.6-4.4 6.3-.8z" fill="currentColor"/></svg></span>
                <span class="act like"><svg viewBox="0 0 24 24"><path d="M12 20.5s-7.6-4.6-9.5-9.3C1.1 7.7 3.3 4 7 4c2.1 0 3.6 1.1 5 2.9C13.4 5.1 14.9 4 17 4c3.7 0 5.9 3.7 4.5 7.2-1.9 4.7-9.5 9.3-9.5 9.3z" fill="currentColor"/></svg></span>
            </div>
        </div>
    </section>

    <section class="section" aria-labelledby="free-title">
        <h2 id="free-title">Everything is free. Actually everything.</h2>
        <p class="intro">No subscriptions, no boosts, no paid swipes and no ads. It says so in our <a href="{{ route('legal', 'terms') }}">Terms</a>.</p>
        <div class="blocks">
            <article class="block b-pink">
                <svg viewBox="0 0 40 40" aria-hidden="true"><rect x="9" y="6" width="22" height="28" rx="6" fill="none" stroke="currentColor" stroke-width="3"/><path d="M3 20h4m26 0h4M5 16l-3 4 3 4m30-8 3 4-3 4" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <h3>Swipe</h3>
                <p>Drag right to like, left to pass, up to super-like. A free super-like and a free rewind every day.</p>
            </article>
            <article class="block b-sun">
                <svg viewBox="0 0 40 40" aria-hidden="true"><path d="M7 9h26a3 3 0 0 1 3 3v14a3 3 0 0 1-3 3H17l-8 6v-6H7a3 3 0 0 1-3-3V12a3 3 0 0 1 3-3z" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"/><circle cx="14" cy="19" r="2" fill="currentColor"/><circle cx="20" cy="19" r="2" fill="currentColor"/><circle cx="26" cy="19" r="2" fill="currentColor"/></svg>
                <h3>Match &amp; chat</h3>
                <p>Match and the chat opens. Messages, typing and read receipts arrive live.</p>
            </article>
            <article class="block b-lilac">
                <svg viewBox="0 0 40 40" aria-hidden="true"><path d="M5 11h30M5 20h30M5 29h30" stroke="currentColor" stroke-width="3" stroke-linecap="round"/><circle cx="14" cy="11" r="4" fill="var(--lilac)" stroke="currentColor" stroke-width="3"/><circle cx="26" cy="20" r="4" fill="var(--lilac)" stroke="currentColor" stroke-width="3"/><circle cx="17" cy="29" r="4" fill="var(--lilac)" stroke="currentColor" stroke-width="3"/></svg>
                <h3>Every filter</h3>
                <p>Age, distance, height, interests, relationship goals and more. No filter costs anything.</p>
            </article>
            <article class="block b-mint">
                <svg viewBox="0 0 40 40" aria-hidden="true"><path d="M20 34s-13-7.8-16.2-15.8C1.4 12.3 5.1 6 11.4 6c3.6 0 6.2 1.9 8.6 5 2.4-3.1 5-5 8.6-5 6.3 0 10 6.3 7.6 12.2C33 26.2 20 34 20 34z" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"/></svg>
                <h3>See who likes you</h3>
                <p>Your Likes list is right there in the app, free like everything else.</p>
            </article>
        </div>
    </section>

    <section class="section" aria-labelledby="safety-title">
        <h2 id="safety-title">Safe by default.</h2>
        <p class="intro">The protections are on from the first swipe. You don't have to go looking for them.</p>
        <ul class="safety">
            @foreach ([
                ['Verified emails', 'Every account confirms its email address before it can see anyone.'],
                ['Approximate location', 'People see how far away you are, like "3 km away". Never where you are.'],
                ['Reviewed photos', 'Photos are checked before others see them, and location data is stripped from them.'],
                ['Report or block anywhere', 'From every card, profile and chat. Reports are anonymous.'],
                ['Incognito', 'Turn it on and only the people you like can see you.'],
                ['App lock', 'Open Frinder with your fingerprint, face or passcode.'],
            ] as [$heading, $text])
                <li>
                    <span class="tick" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                    <h3>{{ $heading }}</h3>
                    <p>{{ $text }}</p>
                </li>
            @endforeach
        </ul>
    </section>

    <section class="section" id="install" aria-labelledby="install-title">
        <h2 id="install-title">Install in a minute.</h2>
        <p class="intro">Frinder is available for Android as a direct download. Your phone may warn you about apps from outside the Play Store. That's expected for a direct download.</p>
        <ol class="steps">
            <li>
                <span class="num" style="background: var(--pink)" aria-hidden="true">1</span>
                <h3>Download the app</h3>
                <p>Tap the download button on your Android phone.</p>
            </li>
            <li>
                <span class="num" style="background: var(--sun)" aria-hidden="true">2</span>
                <h3>Allow the install</h3>
                <p>Open the file. If Android asks, allow installs from your browser, then tap Install.</p>
            </li>
            <li>
                <span class="num" style="background: var(--lilac)" aria-hidden="true">3</span>
                <h3>Sign up and verify</h3>
                <p>Create your account and enter the 6-digit code we email you. Then start swiping.</p>
            </li>
        </ol>
        <div class="final">
            <div>
                <h3>Ready when you are.</h3>
                <p>{{ $apkMeta }}</p>
            </div>
            <a class="btn btn-primary btn-lg" href="{{ $apkUrl }}" download>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0-5-5m5 5 5-5M5 20h14" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                Download for Android
            </a>
        </div>
    </section>
</div>
@endsection
