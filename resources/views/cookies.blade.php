{{-- EA-5 (U-01): a legal page is a public page, with its own title and h1, not the sign-in screen. --}}
<x-public-layout title="Cookie policy" section="legal.cookies" description="The cookies Dot.Analytics sets, what each one is for and how long it lasts. The public library sets none.">
    <div class="wrap page-head">
        <h1>Cookie policy</h1>
    </div>
    <div class="wrap section"><div class="prose">{!! $cookies !!}</div></div>
</x-public-layout>
