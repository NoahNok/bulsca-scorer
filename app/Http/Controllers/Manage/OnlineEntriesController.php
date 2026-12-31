<?php

namespace App\Http\Controllers\Manage;

use App\Helpers\CompetitionHeader;
use App\Http\Controllers\Controller;
use App\Mail\OnlineEntryDecisionMail;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Services\CompetitionEntries;
use App\Services\OnlineEntries\EntryBalance;
use App\Services\OnlineEntries\EntryReview;
use App\Services\OnlineEntries\OrderTotals;
use App\Services\OnlineEntries\PeopleList;
use App\Support\Csv;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reviewing a competition's Online entries (Svelte, in CompetitionLayout), under Entries & Leagues with the
 * same access. Drafts are the Entrant's own: they're only counted here, until they're sent.
 */
class OnlineEntriesController extends Controller
{
    public function index(Competition $comp): Response
    {
        $entries = $comp->onlineEntries()->where('status', '!=', 'draft')->with('latestRevision', 'acceptedRevision', 'accounts', 'payments')->get()
            ->sortBy(fn (OnlineEntry $entry) => $entry->latestRevision?->created_at)
            ->values();

        // What Accept all would do
        $growth = ['club' => 0, 'team' => 0, 'competitor' => 0];
        $ready = 0;
        $unpaid = 0;
        $affectsOrders = false;

        // only for someone who can open Finance
        $seesPayments = Gate::allows('access', [$comp, 'finance']);

        $rows = $entries->map(function (OnlineEntry $entry) use ($comp, $seesPayments, &$growth, &$ready, &$unpaid, &$affectsOrders) {
            $reasons = [];

            if ($entry->status === 'sent' && $entry->needsReview()) {
                $review = new EntryReview($entry, $comp);
                $reasons = $review->reasonsToSkip();

                if ($reasons === []) {
                    $ready++;
                    $unpaid += $seesPayments && (new EntryBalance($entry))->toPay() > 0 ? 1 : 0;
                    $affectsOrders = $affectsOrders || $review->affectsOrders();
                    foreach ($review->growth() as $kind => $count) {
                        $growth[$kind] += $count;
                    }
                }
            }

            return [
                'id' => $entry->id,
                'title' => $entry->title(),
                'from' => $entry->accounts->pluck('name')->join(', '),
                'sent' => $entry->latestRevision ? EntryForm::inWords($entry->latestRevision->created_at) : null,
                'status' => $entry->status,
                'needsReview' => $entry->needsReview(),
                'namesRemoved' => $entry->names_removed_at !== null,
                'inCompetition' => $entry->accepted_revision !== null,
                'changesAllowed' => $entry->changes_allowed_at !== null,
                'reasons' => $reasons,
                'payment' => $seesPayments ? (new EntryBalance($entry))->status() : null,
                'url' => route('manage.competitions.online_entries.show', [$comp, $entry]),
            ];
        });

        return Inertia::render('Manage/Competition/OnlineEntries', [
            'competition' => CompetitionHeader::for($comp),
            'entries' => $rows,
            'drafts' => $comp->onlineEntries()->where('status', 'draft')->count(),
            'acceptAll' => [
                'ready' => $ready,
                // with something left to pay. 0 for someone who can't open Finance
                'unpaid' => $unpaid,
                'overLimits' => EntryReview::overLimits($comp, $growth),
                'affectsOrders' => $affectsOrders,
            ],
            // What the last Accept all did
            'result' => session('acceptedAll'),
            'heatsUrl' => $this->heatsUrl($comp),
            'orderTotalsUrl' => $comp->entryForm ? route('manage.competitions.online_entries.order_totals', $comp) : null,
        ]);
    }

    public function show(Competition $comp, OnlineEntry $entry): Response
    {
        abort_if($entry->status === 'draft', 404);

        $review = new EntryReview($entry, $comp);
        $needsReview = $entry->needsReview();

        return Inertia::render('Manage/Competition/OnlineEntry', [
            'competition' => CompetitionHeader::for($comp),
            'entry' => [
                'id' => $entry->id,
                'title' => $entry->title(),
                'status' => $entry->status,
                'revision' => $entry->latestRevision?->id,
                'sent' => $entry->latestRevision ? EntryForm::inWords($entry->latestRevision->created_at) : null,
                'note' => $entry->note,
                'needsReview' => $needsReview,
                'namesRemoved' => $entry->names_removed_at !== null,
                'inCompetition' => $entry->accepted_revision !== null,
                'canAllowChanges' => $entry->canAllowChanges(),
                'changesAllowed' => $entry->changes_allowed_at !== null,
                'accounts' => $entry->accounts->map(fn ($user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]),
            ],
            'items' => $review->items(),
            'entryAnswers' => $review->answers(),
            'answersDeleted' => $entry->answers_deleted_at !== null,
            'payment' => Gate::allows('access', [$comp, 'finance'])
                ? [...(new EntryBalance($entry))->shape(), 'url' => route('manage.competitions.finance.show', [$comp, $entry])] : null,
            'prices' => $review->prices(),
            'questions' => $needsReview ? $review->questions() : [],
            'notices' => $needsReview ? $review->notices() : [],
            'overLimits' => $needsReview ? EntryReview::overLimits($comp, $review->growth()) : [],
            'affectsOrders' => $needsReview && $review->affectsOrders(),
            'heatsUrl' => $this->heatsUrl($comp),
            // others to review, besides this one
            'waiting' => [
                'count' => $comp->onlineEntries()->needsReview()->whereKeyNot($entry->id)->count(),
                'url' => ($next = $this->nextWaiting($comp, $entry)) ? route('manage.competitions.online_entries.show', [$comp, $next]) : null,
            ],
        ]);
    }

    /** What everyone has asked for, accepted and pending, to place orders from */
    public function orderTotals(Competition $comp): Response
    {
        return Inertia::render('Manage/Competition/OrderTotals', [
            'competition' => CompetitionHeader::for($comp),
            'entered' => OrderTotals::entered($comp),
            'questions' => OrderTotals::for($comp),
            'waiting' => $comp->onlineEntries()->needsReview()->count(),
            'answersDeleted' => $comp->onlineEntries()->whereNotNull('answers_deleted_at')->exists(),
            'csvUrl' => route('manage.competitions.online_entries.order_totals.csv', $comp),
            'peopleCsvUrl' => route('manage.competitions.online_entries.people.csv', $comp),
        ]);
    }

    public function orderTotalsCsv(Competition $comp): StreamedResponse
    {
        $rows = collect(OrderTotals::for($comp))->flatMap(fn ($question) => array_map(
            fn ($row) => [$question['label'], $row['answer'], $row['accepted'], $row['pending'], $row['accepted'] + $row['pending'], $row['who']],
            $question['rows'],
        ));
        $entered = array_map(fn ($kind) => ['Entered', $kind['label'], $kind['accepted'], $kind['pending'], $kind['accepted'] + $kind['pending'], null], OrderTotals::entered($comp));

        return Csv::download(Str::slug($comp->name) . '-order-totals.csv', ['Question', 'Answer', 'Accepted', 'Pending', 'Total', 'Who'], [...$entered, ...$rows]);
    }

    /** Everyone in them with what they asked for, for handing it out */
    public function peopleCsv(Competition $comp): StreamedResponse
    {
        ['headings' => $headings, 'rows' => $rows] = PeopleList::for($comp);

        return Csv::download(Str::slug($comp->name) . '-online-entries.csv', $headings, $rows);
    }

    public function accept(Request $request, Competition $comp, OnlineEntry $entry): RedirectResponse
    {
        $answers = $request->input('answers');

        $removed = $this->decide($request, $comp, $entry, fn (OnlineEntry $entry) => $this->acceptNow($entry, $comp, is_array($answers) ? $answers : []));

        return $this->toNext($comp, $entry, $removed ? 'Entry removed' : 'Entry accepted');
    }

    /** Every one that has nothing to decide. The rest are left as they are, with why */
    public function acceptAll(Competition $comp): RedirectResponse
    {
        $result = ['accepted' => [], 'skipped' => [], 'affectsOrders' => false];

        foreach ($comp->onlineEntries()->where('status', 'sent')->pluck('id') as $id) {
            DB::transaction(function () use ($comp, $id, &$result) {
                // each accepted one can make a duplicate of the next, so look again every time
                $comp = Competition::lockForUpdate()->findOrFail($comp->id);
                $entry = OnlineEntry::lockForUpdate()->find($id);

                if ($entry?->status !== 'sent' || !$entry->needsReview()) {
                    return;
                }

                $review = new EntryReview($entry, $comp);

                if ($reasons = $review->reasonsToSkip()) {
                    $result['skipped'][] = ['title' => $entry->title(), 'reasons' => $reasons];
                    return;
                }

                $result['affectsOrders'] = $result['affectsOrders'] || $review->affectsOrders();
                $this->acceptNow($entry, $comp, []);
                $result['accepted'][] = $entry->title();
            });
        }

        (new CompetitionEntries($comp))->changed();

        return redirect()->route('manage.competitions.online_entries', $comp)->with('acceptedAll', $result);
    }

    public function sendBack(Request $request, Competition $comp, OnlineEntry $entry): RedirectResponse
    {
        $note = $request->validate(['note' => ['required', 'string', 'max:2000']], ['note.required' => 'Say what needs changing.'])['note'];
        $reviewing = $entry->needsReview();

        $this->decide($request, $comp, $entry, function (OnlineEntry $entry) use ($note) {
            // a declined or accepted one too, so a decision can be undone or a mistake put right
            $this->refuseUnless(in_array($entry->status, ['sent', 'accepted', 'declined']));

            $entry->update(['status' => 'sent_back', 'note' => $note, 'sent_back_at' => now(), 'changes_allowed_at' => null]);
            $this->record($entry, 'ONLINE_ENTRY_SENT_BACK', 'Sent back an online entry', 'sent_back');
        });

        // one that wasn't waiting was looked up on its own, not in a run of reviewing
        return $reviewing
            ? $this->toNext($comp, $entry, 'Entry sent back')
            : redirect()->route('manage.competitions.online_entries', $comp)->with('success', 'Entry sent back');
    }

    /**
     * Lets an Entrant change an accepted entry once, or withdraw it, after entries have closed. It stays accepted,
     * as it was, until an Organiser accepts what they send.
     */
    public function allowChanges(Request $request, Competition $comp, OnlineEntry $entry): RedirectResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:2000']])['note'] ?? null;

        $this->decide($request, $comp, $entry, function (OnlineEntry $entry) use ($note) {
            $this->refuseUnless($entry->canAllowChanges());

            $entry->update(['changes_allowed_at' => now(), 'note' => $note]);
            $this->record($entry, 'ONLINE_ENTRY_CHANGES_ALLOWED', 'Allowed changes to an online entry', 'changes_allowed');
        });

        return back()->with('success', 'Changes allowed');
    }

    /** Before they've sent any. Anything they've started stays in their draft */
    public function stopChanges(Request $request, Competition $comp, OnlineEntry $entry): RedirectResponse
    {
        $this->decide($request, $comp, $entry, function (OnlineEntry $entry) {
            $this->refuseUnless($entry->status === 'accepted' && $entry->changes_allowed_at !== null);

            $entry->update(['changes_allowed_at' => null, 'note' => null]);
            $entry->getCompetition->recordActivity('ONLINE_ENTRY_CHANGES_STOPPED', 'Stopped allowing changes to an online entry', related: $entry->getCompetition);
        });

        return back()->with('success', 'Changes stopped');
    }

    /** Declining a change to one that's in the competition leaves it there as it was accepted */
    public function decline(Request $request, Competition $comp, OnlineEntry $entry): RedirectResponse
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:2000']])['note'] ?? null;

        $this->decide($request, $comp, $entry, function (OnlineEntry $entry) use ($note) {
            $this->refuseUnless($entry->status === 'sent');

            if ($accepted = $entry->acceptedRevision) {
                // unless they've already started on something else
                if (!$entry->hasUnsentChanges()) {
                    $entry->restoreDraft($accepted);
                }
                $entry->fill(['status' => 'accepted', 'note' => $note])->save();
                $this->record($entry, 'ONLINE_ENTRY_CHANGE_DECLINED', 'Declined changes to an online entry', 'change_declined');

                return;
            }

            $entry->update(['status' => 'declined', 'note' => $note]);
            $this->record($entry, 'ONLINE_ENTRY_DECLINED', 'Declined an online entry', 'declined');
        });

        return $this->toNext($comp, $entry, 'Entry declined');
    }

    /** On to the next one to review, or back to the list when there are none */
    private function toNext(Competition $comp, OnlineEntry $entry, string $done): RedirectResponse
    {
        $next = $this->nextWaiting($comp, $entry);

        return $next
            ? redirect()->route('manage.competitions.online_entries.show', [$comp, $next])->with('success', "$done. This is the next one")
            : redirect()->route('manage.competitions.online_entries', $comp)->with('success', $done);
    }

    /** In the list's order, starting again from the top after the last */
    private function nextWaiting(Competition $comp, OnlineEntry $entry): ?OnlineEntry
    {
        $order = fn (OnlineEntry $entry) => [$entry->latestRevision?->created_at, $entry->id];
        $waiting = $comp->onlineEntries()->needsReview()->whereKeyNot($entry->id)->with('latestRevision')->get()->sortBy($order)->values();

        return $waiting->first(fn (OnlineEntry $other) => $order($other) > $order($entry)) ?? $waiting->first();
    }

    /**
     * Makes a decision on exactly what the Organiser was looking at: refused if it's been sent again or decided
     * since. Locks the competition too, so two can't be accepted at once and miss each other's names.
     */
    private function decide(Request $request, Competition $comp, OnlineEntry $entry, Closure $decision): mixed
    {
        $result = DB::transaction(function () use ($request, $comp, $entry, $decision) {
            Competition::lockForUpdate()->findOrFail($comp->id);
            $entry = OnlineEntry::lockForUpdate()->findOrFail($entry->id);
            abort_if($entry->status === 'draft', 404);
            // over, and its Entrant has taken the names out: there's nothing left to decide on
            $this->refuseUnless($entry->names_removed_at === null);

            $this->refuseUnless($entry->latestRevision?->id === $request->integer('revision') && $entry->status === $request->input('status'));

            return $decision($entry);
        });

        (new CompetitionEntries($comp))->changed();

        return $result;
    }

    private function refuseUnless(bool $allowed): void
    {
        if (!$allowed) {
            throw ValidationException::withMessages(['revision' => 'This entry has changed since you opened it. Check it again.']);
        }
    }

    /** @return bool whether it was a withdrawal, so took the entry out */
    private function acceptNow(OnlineEntry $entry, Competition $comp, array $answers): bool
    {
        $this->refuseUnless($entry->needsReview());
        $withdrawn = $entry->status === 'withdrawn';

        (new EntryReview($entry, $comp))->accept($answers);

        $entry->update([
            'status' => $withdrawn ? 'withdrawn' : 'accepted',
            'accepted_revision' => $withdrawn ? null : $entry->latestRevision->id,
            'note' => null,
        ]);

        $withdrawn
            ? $this->record($entry, 'ONLINE_ENTRY_REMOVED', 'Took out a withdrawn online entry', 'removed')
            : $this->record($entry, 'ONLINE_ENTRY_ACCEPTED', 'Accepted an online entry', 'accepted');

        return $withdrawn;
    }

    /** Activity, without what's in the entry, and an email to its Entrants once it's saved */
    private function record(OnlineEntry $entry, string $activity, string $description, string $decision): void
    {
        $entry->getCompetition->recordActivity($activity, $description, related: $entry->getCompetition);

        DB::afterCommit(function () use ($entry, $decision) {
            foreach ($entry->accounts as $user) {
                Mail::to($user)->send(new OnlineEntryDecisionMail($entry, $decision));
            }
        });
    }

    private function heatsUrl(Competition $comp): ?string
    {
        return Gate::allows('access', [$comp, 'heats_and_draws']) ? route('manage.competitions.heats_and_draws', $comp) : null;
    }
}
