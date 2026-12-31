<?php

namespace App\Http\Controllers\Manage;

use App\Helpers\CompetitionHeader;
use App\Http\Controllers\Controller;
use App\Jobs\SendOnlineEntryReminder;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryPayment;
use App\Services\OnlineEntries\EntryBalance;
use App\Services\OnlineEntries\EntryReminders;
use App\Services\OnlineEntries\Finance;
use App\Support\Csv;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Finance (Svelte, in CompetitionLayout): what a competition's Online entries come to, recording what's been
 * paid, and chasing the rest. Its own access, for a treasurer, so it doesn't rely on any other page.
 */
class FinanceController extends Controller
{
    public function index(Competition $comp, EntryReminders $reminders): Response
    {
        $finance = new Finance($comp);

        return Inertia::render('Manage/Competition/Finance', [
            'competition' => CompetitionHeader::for($comp),
            'overview' => $finance->overview(),
            'items' => $finance->items(),
            'entries' => $finance->entries->map(fn ($row) => [
                'id' => $row['entry']->id,
                'title' => $row['entry']->title(),
                'reference' => $row['entry']->reference,
                'from' => $row['entry']->accounts->pluck('name')->join(', '),
                'entryStatus' => $row['entry']->status,
                'accepted' => $row['balance']->accepted !== null,
                'payment' => $row['balance']->shape(),
                'url' => route('manage.competitions.finance.show', [$comp, $row['entry']]),
            ]),
            'remind' => [
                'people' => self::people($finance->toRemind($reminders), $reminders),
                'owing' => $finance->entries->filter(fn ($row) => $row['balance']->canAsk())->count(),
                'now' => EntryReminders::inSendingHours(),
            ],
            'payBy' => $comp->entryForm?->pay_by?->toDateString(),
            // only an Organiser can open it
            'entryFormUrl' => Gate::allows('access', [$comp, 'admin']) ? route('manage.competitions.entry_form', $comp) : null,
            'csvUrl' => route('manage.competitions.finance.csv', $comp),
        ]);
    }

    public function show(Competition $comp, OnlineEntry $entry, EntryReminders $reminders): Response
    {
        abort_if($entry->status === 'draft', 404);

        $balance = new EntryBalance($entry);

        return Inertia::render('Manage/Competition/FinanceEntry', [
            'competition' => CompetitionHeader::for($comp),
            'entry' => [
                'id' => $entry->id,
                'title' => $entry->title(),
                'reference' => $entry->reference,
                'status' => $entry->status,
                'accounts' => $entry->accounts->map(fn ($user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]),
                'reviewUrl' => Gate::allows('access', [$comp, 'teams']) ? route('manage.competitions.online_entries.show', [$comp, $entry]) : null,
            ],
            'payment' => $balance->shape(),
            // null when nothing's accepted
            'acceptedTotal' => $balance->accepted,
            'withdrawing' => $balance->withdrawing(),
            'lines' => $balance->revision->prices ?? [],
            'payments' => $entry->payments()->with('recordedBy', 'reversedBy')->get()->map(fn (OnlineEntryPayment $payment) => [
                'id' => $payment->id,
                'amount' => $payment->amount,
                'paidOn' => $payment->paid_on->toDateString(),
                'note' => $payment->note,
                'recorded' => self::byWhom($payment->recordedBy?->name, $payment->created_at),
                'reversed' => $payment->reversed_at ? self::byWhom($payment->reversedBy?->name, $payment->reversed_at) : null,
            ]),
            'remind' => [
                'people' => self::people(collect([$entry])->filter(fn ($entry) => $reminders->canAskForPayment($entry)), $reminders),
                'last' => Finance::lastReminded($entry),
                'now' => EntryReminders::inSendingHours(),
                'asks' => $balance->canAsk(),
            ],
            'today' => now(EntryForm::TIMEZONE)->toDateString(),
        ]);
    }

    /**
     * Mark as paid (no amount: whatever's left) or Part paid. The page says what it thought was left, so a
     * second click, or someone else recording the same payment, isn't counted twice.
     */
    public function store(Request $request, Competition $comp, OnlineEntry $entry): RedirectResponse
    {
        $values = $request->validate([
            'balance' => ['required', 'integer'],
            'amount' => ['nullable', 'regex:' . Money::FORMAT],
            'paid_on' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:' . now(EntryForm::TIMEZONE)->toDateString()],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'amount.regex' => 'Enter an amount like 10 or 10.50.',
            'paid_on.before_or_equal' => "This can't be in the future.",
            'paid_on.*' => 'Enter the date you were paid.',
        ]);

        $amount = null;

        if ($request->has('amount') && !($amount = Money::toPence($values['amount'] ?? null))) {
            throw ValidationException::withMessages(['amount' => 'Enter how much you were paid.']);
        }

        DB::transaction(function () use ($request, $comp, $entry, $values, $amount) {
            $entry = $this->lock($entry);
            $balance = (new EntryBalance($entry))->balance();

            if ($balance !== (int) $values['balance'] || ($amount === null && $balance <= 0)) {
                throw ValidationException::withMessages(['balance' => 'What they owe has changed since you opened this. Check it again.']);
            }

            $entry->payments()->create([
                'amount' => $amount ?? $balance,
                'paid_on' => $values['paid_on'] ?? now(EntryForm::TIMEZONE)->toDateString(),
                'note' => $values['note'] ?? null,
                'recorded_by' => $request->user()->id,
            ]);
            // not whose, or how much
            $comp->recordActivity('PAYMENT_RECORDED', 'Recorded a payment for an online entry', related: $comp);
        });

        return back()->with('success', 'Payment recorded');
    }

    /** Money given back, kept as a Payment below nothing. The page says what it thought was paid, as store() does */
    public function refund(Request $request, Competition $comp, OnlineEntry $entry): RedirectResponse
    {
        $values = $request->validate([
            'paid' => ['required', 'integer'],
            'amount' => ['required', 'regex:' . Money::FORMAT],
            'paid_on' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:' . now(EntryForm::TIMEZONE)->toDateString()],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'amount.required' => 'Enter how much you gave back.',
            'amount.regex' => 'Enter an amount like 10 or 10.50.',
            'paid_on.before_or_equal' => "This can't be in the future.",
            'paid_on.*' => 'Enter the date you gave it back.',
        ]);

        $amount = Money::toPence($values['amount']) ?? throw ValidationException::withMessages(['amount' => 'Enter how much you gave back.']);

        DB::transaction(function () use ($request, $comp, $entry, $values, $amount) {
            $entry = $this->lock($entry);
            $paid = (new EntryBalance($entry))->paid;

            if ($paid !== (int) $values['paid']) {
                throw ValidationException::withMessages(['balance' => "What they've paid has changed since you opened this. Check it again."]);
            }

            if ($amount > $paid) {
                throw ValidationException::withMessages(['amount' => "They've only paid " . Money::format($paid) . '.']);
            }

            $entry->payments()->create([
                'amount' => -$amount,
                'paid_on' => $values['paid_on'],
                'note' => $values['note'] ?? null,
                'recorded_by' => $request->user()->id,
            ]);
            $comp->recordActivity('REFUND_RECORDED', 'Recorded a refund for an online entry', related: $comp);
        });

        return back()->with('success', 'Refund recorded');
    }

    public function reverse(Request $request, Competition $comp, OnlineEntry $entry, int $payment): RedirectResponse
    {
        DB::transaction(function () use ($request, $comp, $entry, $payment) {
            $entry = $this->lock($entry);
            $payment = $entry->payments()->findOrFail($payment);

            if ($payment->reversed_at) {
                return; // already, from a double click
            }

            // it would leave more given back than was ever paid
            if ((new EntryBalance($entry))->paid < $payment->amount) {
                throw ValidationException::withMessages(['payment' => 'Some of it has been refunded. Reverse the refund first.']);
            }

            $payment->update(['reversed_at' => now(), 'reversed_by' => $request->user()->id]);
            $comp->recordActivity('PAYMENT_REVERSED', 'Reversed a ' . ($payment->isRefund() ? 'refund' : 'payment') . ' for an online entry', related: $comp);
        });

        return back()->with('success', 'Reversed');
    }

    /** Everyone who owes, but for anyone reminded in the last few days */
    public function remindAll(Competition $comp, EntryReminders $reminders): RedirectResponse
    {
        return $this->ask((new Finance($comp))->toRemind($reminders), $reminders);
    }

    public function remind(Competition $comp, OnlineEntry $entry, EntryReminders $reminders): RedirectResponse
    {
        abort_if($entry->status === 'draft', 404);

        return $this->ask(collect([$entry])->filter(fn ($entry) => $reminders->canAskForPayment($entry)), $reminders);
    }

    /** One row for each entry, to check against a bank statement */
    public function csv(Competition $comp): StreamedResponse
    {
        $pounds = fn (int $pence) => ($pence < 0 ? '-' : '') . Money::toInput(abs($pence));
        $statuses = ['unpaid' => 'Unpaid', 'part_paid' => 'Part paid', 'paid' => 'Paid', 'overpaid' => 'Overpaid', 'nothing' => 'Nothing to pay'];

        $rows = (new Finance($comp))->entries->map(fn ($row) => [
            $row['entry']->title(),
            $row['entry']->reference,
            $row['entry']->accounts->pluck('name')->join(', '),
            $row['entry']->accounts->pluck('email')->join(', '),
            $row['balance']->accepted !== null ? 'Yes' : 'No',
            // numbers, so a balance below nothing isn't taken for a formula and kept as text
            (float) $pounds($row['balance']->total),
            (float) $pounds($row['balance']->paid),
            (float) $pounds($row['balance']->balance()),
            $statuses[$row['balance']->status()],
            $row['entry']->payments->whereNull('reversed_at')->where('amount', '>', 0)->max('paid_on')?->toDateString(),
        ]);

        return Csv::download(Str::slug($comp->name) . '-finance.csv', ['Entry', 'Reference', 'Sent by', 'Email', 'Accepted', 'Total', 'Paid', 'Balance', 'Status', 'Last paid'], $rows);
    }

    /** @param  Collection<int, OnlineEntry>  $entries */
    private function ask(Collection $entries, EntryReminders $reminders): RedirectResponse
    {
        if (!EntryReminders::inSendingHours()) {
            throw ValidationException::withMessages(['remind' => 'Reminders only go out between 09:00 and 20:00, UK time.']);
        }

        if ($entries->isEmpty()) {
            throw ValidationException::withMessages(['remind' => "There's nobody to remind. Anyone reminded in the last 3 days is left out."]);
        }

        $people = self::people($entries, $reminders);
        $entries->each(fn (OnlineEntry $entry) => SendOnlineEntryReminder::dispatch($entry->id, asked: true));

        return back()->with('success', "Reminding {$people} " . Str::plural('person', $people));
    }

    /** @param  Collection<int, OnlineEntry>  $entries */
    private static function people(Collection $entries, EntryReminders $reminders): int
    {
        return $entries->flatMap(fn (OnlineEntry $entry) => $reminders->recipients($entry)->pluck('id'))->unique()->count();
    }

    private static function byWhom(?string $name, $when): string
    {
        return ($name ? "by {$name}, " : '') . EntryForm::inWords($when);
    }

    private function lock(OnlineEntry $entry): OnlineEntry
    {
        $entry = OnlineEntry::lockForUpdate()->findOrFail($entry->id);
        abort_if($entry->status === 'draft', 404);

        return $entry;
    }
}
