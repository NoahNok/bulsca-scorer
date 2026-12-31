<x-mail::message>
# {{ $total }} {{ $total === 1 ? 'entry' : 'entries' }} to review

**{{ $competition->name }}**, {{ $competition->when->format('j F Y') }}

@if ($waiting['new'])
- **New:** {{ $waiting['new'] }}
@endif
@if ($waiting['changed'])
- **Changes to accepted entries:** {{ $waiting['changed'] }}
@endif
@if ($waiting['withdrawn'])
- **Withdrawn, to take out of the competition:** {{ $waiting['withdrawn'] }}
@endif

<x-mail::button :url="$url">
    Review entries
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}

<x-slot:subcopy>
You're getting this because you can manage entries for this competition. It's sent once a day at most, when something new
arrives. An Organiser can turn it off on the Entry form.
</x-slot:subcopy>
</x-mail::message>
