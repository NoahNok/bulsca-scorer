@php
    [$heading, $text] = match ($about) {
        null => ['Payment for your entry', null],
        'draft' => ["You haven't sent your entry", "You've started an entry but haven't sent it, so the Organiser can't see it yet."],
        'changes' => ["You have changes you haven't sent", "You've changed your entry since you sent it. The version you sent before still stands until you send it again."],
        'sent_back' => ['Your entry still needs changes', "The Organiser asked you to change something, and you haven't sent it again yet. Their note is on your entry."],
    };
@endphp
<x-mail::message>
# {{ $heading }}

**{{ $competition->name }}**, {{ $competition->when->format('j F Y') }}

@if ($text)
{{ $text }}

@if ($closes)
Entries close on **{{ $closes }}** (UK time).
@else
Entries have closed, but you can still change this one and send it again.
@endif
@endif

@if ($payment)
@include('mail.partials.payment')
@endif

<x-mail::button :url="$url">
    View your entry
</x-mail::button>

@include('mail.partials.contact')

Thanks,<br>
{{ config('app.name') }}

<x-slot:subcopy>
Don't want reminders? [Turn them off]({{ $settingsUrl }}) for this entry or all of your entries. You don't need to sign in.
</x-slot:subcopy>
</x-mail::message>
