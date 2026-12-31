<x-mail::message>
# Entries have closed

**{{ $competition->name }}**, {{ $competition->when->format('j F Y') }}

@if ($waiting)
{{ $waiting }} {{ $waiting === 1 ? 'entry is' : 'entries are' }} waiting for you to review.
@else
There's nothing waiting for you to review.
@endif

- **Accepted:** {{ $accepted }}
- **Waiting for review:** {{ $waiting }}
- **Sent back, and not sent again yet:** {{ $sentBack }}
- **Started but never sent:** {{ $unsent }}

<x-mail::button :url="$url">
    View online entries
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}

<x-slot:subcopy>
You're getting this because you can manage entries for this competition. An Organiser can turn it off on the Entry form.
</x-slot:subcopy>
</x-mail::message>
