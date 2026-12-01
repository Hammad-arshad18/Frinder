@extends('site.layout')

@section('title', $title.' · Frinder')
@section('description', 'Frinder '.$title.'.')

@push('styles')
<style>
    .doc { max-width: 720px; padding-block: clamp(24px, 5vw, 56px) 0; }
    .doc .back { color: var(--muted); text-decoration: none; font-size: 15px; }
    .doc .back:hover { color: var(--text); }
    .doc h1 { margin-top: 20px; font-size: clamp(40px, 7vw, 64px); }
    .doc .version { margin-top: 12px; color: var(--muted); font-size: 15px; }
    .prose { margin-top: 36px; color: #D6D6DC; }
    .prose h2 { font-size: 26px; letter-spacing: -0.02em; line-height: 1.15; margin: 40px 0 12px; color: var(--text); }
    .prose h3 { font-size: 20px; letter-spacing: -0.01em; margin: 28px 0 8px; color: var(--text); }
    .prose p, .prose ul, .prose ol { margin: 0 0 16px; }
    .prose ul, .prose ol { padding-left: 1.3em; }
    .prose li { margin-bottom: 6px; }
    .prose strong { color: var(--text); }
    .prose a { color: var(--text); text-underline-offset: 3px; }
    .prose blockquote { margin: 0 0 24px; padding: 14px 18px; border-radius: var(--r-md); background: var(--sun); color: var(--ink); }
    .prose blockquote p { margin: 0; }
    .prose blockquote strong { color: var(--ink); }
</style>
@endpush

@section('content')
<article class="wrap doc">
    <a class="back" href="{{ route('home') }}">&larr; Back to Frinder</a>
    <h1>{{ $title }}</h1>
    <p class="version">Version {{ $version }}</p>
    <div class="prose">{!! $body !!}</div>
</article>
@endsection
