<x-mail::message>
# Your entry has been sent

The Organisers of {{ $competition->name }} ({{ $competition->when->format('j F Y') }}) have your entry. {{ $inCompetition ? 'What they accepted before stands until they accept this.' : "You're not in the competition until they accept it." }}

You can see it, or change it until entries close, under My entries.

@if ($payment)
@include('mail.partials.payment')
@endif

<x-mail::button :url="$url">
    View your entry
</x-mail::button>

@include('mail.partials.contact')

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
