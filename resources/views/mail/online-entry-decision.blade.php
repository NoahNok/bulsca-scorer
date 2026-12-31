@php
    [$heading, $text] = match ($decision) {
        'accepted' => ['Your entry has been accepted', "You're in. What you sent is now part of the competition."],
        'sent_back' => ['Your entry needs changes', "The Organiser has asked you to change something. Their note is on your entry. Change it, then send it again."],
        'changes_allowed' => ['You can change your entry', "The Organiser is letting you change your entry, or withdraw it, even though entries have closed. If you change it, send it again. What was accepted stands until the Organiser accepts your changes."],
        'declined' => ['Your entry has been declined', "You're not in the competition. Contact the Organiser if you have questions."],
        'change_declined' => ['Your changes were declined', "Your entry stays as it was last accepted. Contact the Organiser if you have questions."],
        'removed' => ['Your entry has been withdrawn', "The Organiser has taken your entry out of the competition, as you asked."],
    };
@endphp
<x-mail::message>
# {{ $heading }}

**{{ $competition->name }}**, {{ $competition->when->format('j F Y') }}

{{ $text }}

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
