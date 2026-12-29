<x-mail::message>
# Your entry has been sent

The Organisers of {{ $competition->name }} ({{ $competition->when->format('j F Y') }}) have your entry. You're not in the
competition until they accept it.

You can see it, or change it until entries close, under My entries.

<x-mail::button :url="$url">
    View your entry
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
