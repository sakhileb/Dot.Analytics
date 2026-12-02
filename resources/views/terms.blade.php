{{-- EA-5 (U-01): a legal page is a public page, with its own title and h1, not the sign-in screen. --}}
<x-public-layout title="Terms of service" section="legal.terms" description="The terms for using Dot.Analytics and the Dot platforms you sign in to through it.">
    <div class="wrap page-head">
        <h1>Terms of service</h1>
    </div>
    <div class="wrap section"><div class="prose">{!! $terms !!}</div></div>
</x-public-layout>
