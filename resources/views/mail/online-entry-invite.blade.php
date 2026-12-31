<x-mail::message>
# Help with an entry

{{-- the name is whatever they typed, so it goes in as HTML and isn't read as Markdown --}}
<p>{{ $from }} has asked you to help with their entry for {{ $competition->name }} ({{ $competition->when->format('j F Y') }}).</p>

You'll be able to see it, change it, send it and withdraw it. You need an account with the email this was sent to, {{ $email }}. If you don't have one, you can make it on the way.

<x-mail::button :url="$url">
    View invite
</x-mail::button>

If you don't know them, ignore this email.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
