{{--
    Entering a competition online: what an Organiser's Entry form asks for and when it's open. The link they
    share, so it isn't one of the tabs or indexed. Entering itself is on app., where people sign in.
--}}
@extends('landing.competition.layout')

@section('title', 'Enter ' . $comp->name)

@section('v2-meta')
    <meta name="robots" content="noindex">
@endsection

@section('comp-content')
    @php $money = App\Support\Money::format(...); @endphp
    <div class="grid gap-10 md:grid-cols-[2fr_1fr]">
        <section aria-labelledby="enter-title">
            <div class="v2-section-head">
                <h2 id="enter-title">Enter</h2>
            </div>

            @if ($form->status() === 'closed')
                <p class="v2-empty">Entries closed on {{ $form::inWords($form->closes_at) }}. Contact the Organiser if you still
                    want to enter{!! $form->contact_email ? ', at <a href="mailto:' . e($form->contact_email) . '" class="v2-link">' . e($form->contact_email) . '</a>' : '' !!}.</p>
                <p class="mt-3"><a href="{{ route('manage.my_entries.index') }}" class="v2-link">See your entries</a></p>
            @elseif ($form->status() === 'scheduled')
                <p class="v2-empty">Entries open on {{ $form::inWords($form->opens_at) }}. Come back to this page then.</p>
            @endif

            @if ($form->isOpen())
                <a href="{{ route('manage.my_entries.start', $comp->id) }}" class="v2-btn v2-btn-primary">Enter now</a>
                <p class="mt-3 text-sm" style="color: var(--v2-muted)">You'll need an account, which takes a minute to make. Already
                    started? This takes you back to your entry.</p>
            @endif

            @if ($form->intro)
                <div class="v2-prose mt-6">
                    <p>{!! nl2br(e($form->intro)) !!}</p>
                </div>
            @endif

            @if ($questions->isNotEmpty())
                <h3 class="mt-10 mb-3 text-lg font-extrabold uppercase">You'll also be asked</h3>
                <dl class="v2-details">
                    @foreach ($questions as $question)
                        <dt>{{ $question->label }}</dt>
                        <dd>
                            @if ($question->type === 'choice')
                                {{ collect($question->choices)->map(fn($choice) => $choice['label'] . ($choice['price'] ? ' (' . $money($choice['price']) . ')' : ''))->join(', ') }}
                            @else
                                {{ ['text' => 'In words', 'number' => 'A number', 'tick' => 'Yes or no', 'date' => 'A date', 'quantity' => 'How many'][$question->type] }}{{ $question->unit_price ? ', ' . $money($question->unit_price) . ($question->type === 'quantity' ? ' each' : '') : '' }}
                            @endif
                            {{ ['entry' => '', 'team' => 'for each team', 'competitor' => 'for each competitor'][$question->scope] }}{{ $question->required ? '' : ' (optional)' }}
                        </dd>
                    @endforeach
                </dl>
            @endif

            @if ($form->how_to_pay)
                <h3 class="mt-10 mb-3 text-lg font-extrabold uppercase">How to pay</h3>
                <div class="v2-prose">
                    <p>{!! nl2br(e($form->how_to_pay)) !!}</p>
                </div>
            @endif
            @if ($form->pay_by)
                <p class="mt-3 font-semibold">Pay by {{ $form->pay_by->format('j F Y') }}.</p>
            @endif
        </section>

        <section aria-labelledby="enter-details">
            <div class="v2-section-head">
                <h2 id="enter-details">What you need</h2>
            </div>
            <dl class="v2-details">
                <dt>Who enters</dt>
                <dd>{{ $who }}</dd>
                <dt>Have ready</dt>
                <dd>{{ $needs }}</dd>
                @foreach ($fees as $what => $fee)
                    <dt>{{ $what }}</dt>
                    <dd>{{ $money($fee) }}</dd>
                @endforeach
                @if ($form->needsCode())
                    <dt>Entry code</dt>
                    <dd>You'll need the code from the Organiser.</dd>
                @endif
                @if ($form->status() === 'scheduled')
                    <dt>Opens</dt>
                    <dd>{{ $form::inWords($form->opens_at) }}</dd>
                @endif
                <dt>Closes</dt>
                <dd>{{ $form::inWords($form->closes_at) }} (UK time)</dd>
                @if ($form->contact_email)
                    <dt>Questions?</dt>
                    <dd><a href="mailto:{{ $form->contact_email }}" class="v2-link wrap-anywhere">{{ $form->contact_email }}</a></dd>
                @endif
            </dl>
        </section>
    </div>
@endsection
