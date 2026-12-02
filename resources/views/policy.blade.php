{{-- EA-5 (U-01): a legal page is a public page, with its own title and h1, not the sign-in screen. --}}
<x-public-layout title="Privacy policy" section="legal.policy" description="What Dot.Analytics collects about you, why, how long it is kept, who it is shared with and how to use your rights under POPIA.">
    <div class="wrap page-head">
        <h1>Privacy policy</h1>
    </div>
    <div class="wrap section"><div class="prose">{!! $policy !!}</div></div>
</x-public-layout>
