{{--
    What's left to pay for an Online entry, from EntryBalance::forEmail(). How to pay is what the Organiser typed, so it
    goes in as HTML, a line at a time, and isn't read as Markdown.
--}}
You have **{{ $payment['toPay'] }}** left to pay{{ $payment['paid'] ? ", after the {$payment['paid']} the Organiser has recorded" : '' }}.
@if ($payment['payBy'])
{{ $payment['late'] ? 'It was due by' : 'Pay by' }} **{{ $payment['payBy'] }}**.
@endif

@if ($payment['howToPay'])
**How to pay**

<p>{!! implode("<br>\n", preg_split('/\R/', e(trim($payment['howToPay'])))) !!}</p>
@endif

Use the reference **{{ $payment['reference'] }}** when you pay, so the Organiser can tell it's yours.

We don't take payments, so if you've paid already, the Organiser may not have recorded it yet.
@unless ($payment['accepted'])
The Organiser hasn't accepted your entry yet, and paying doesn't guarantee a place.
@endunless
