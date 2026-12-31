<?php

namespace App\Http\Controllers\Manage;

use App\Helpers\RouteHelpers;
use App\Http\Controllers\Controller;
use App\Mail\OnlineEntryReceivedMail;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\OnlineEntry;
use App\Models\User;
use App\Services\OnlineEntries\EntryBalance;
use App\Services\OnlineEntries\EntryContent;
use App\Services\OnlineEntries\EntryCopy;
use App\Services\OnlineEntries\EntryList;
use App\Services\OnlineEntries\EntryPrices;
use App\Services\OnlineEntries\EntryReminders;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My entries (Svelte): the Online entries of whoever's signed in, any kind of account, and a Basic account's
 * home on app. The draft saves as it's filled in; nothing reaches the Organisers until it's sent.
 */
class MyEntriesController extends Controller
{
    public function index(Request $request): Response
    {
        $entries = $request->user()->onlineEntries()->with('getCompetition', 'latestRevision', 'acceptedRevision', 'payments', 'accounts')->get()
            ->sortByDesc(fn (OnlineEntry $entry) => $entry->getCompetition->when)
            ->map(fn (OnlineEntry $entry) => [
                'id' => $entry->id,
                'competition' => $entry->getCompetition->name,
                'when' => $entry->getCompetition->when->toDateString(),
                'status' => $entry->status,
                'unsentChanges' => $entry->hasUnsentChanges(),
                'toPay' => (new EntryBalance($entry))->toPay(),
                // whose they're helping with. Null for their own
                'helping' => ($owner = $entry->accounts->firstWhere('pivot.role', 'owner')) && !$owner->is($request->user()) ? $owner->name : null,
                'url' => route('manage.my_entries.show', $entry),
            ])
            ->values();

        return Inertia::render('Manage/MyEntries', [
            'entries' => $entries,
            'judgeUrl' => RouteHelpers::externalRoute('judge', 'judge.index'),
        ]);
    }

    /**
     * Where the public page's Enter button leads, once they're signed in: asks for the Entry code if there is
     * one. Someone who's already started goes to their entry.
     */
    public function start(Request $request, Competition $comp): Response|RedirectResponse
    {
        $form = $this->form($comp);

        if ($entry = $this->existing($request->user(), $comp)) {
            return redirect()->route('manage.my_entries.show', $entry);
        }

        return Inertia::render('Manage/Entering/Start', [
            'competition' => $this->competition($comp),
            'needsCode' => $form->needsCode(),
            'past' => $form->isOpen() ? $this->past($request->user()) : [],
            'status' => $form->status(),
        ]);
    }

    public function store(Request $request, Competition $comp): RedirectResponse
    {
        $form = $this->form($comp);
        $user = $request->user();

        if ($entry = $this->existing($user, $comp)) {
            return redirect()->route('manage.my_entries.show', $entry);
        }

        if (!$form->isOpen()) {
            throw ValidationException::withMessages(['code' => "Entries aren't open."]);
        }

        $this->checkCode($request, $form, $comp);

        $copy = $request->filled('copy') ? $this->copy($request, $form, $comp) : null;

        $entry = DB::transaction(function () use ($user, $comp, $form, $copy) {
            $entry = new OnlineEntry(['competition' => $comp->id, 'draft' => $copy->items ?? (new EntryContent($form, $comp))->blank()]);
            $entry->answers = $copy?->answers ?: null;
            $entry->save();
            // refused by the table if they've another for this competition, from a double click
            $entry->accounts()->attach($user->id, ['role' => 'owner', 'competition' => $comp->id]);

            return $entry;
        });

        return redirect()->route('manage.my_entries.show', $entry)
            ->with('copied', $copy ? ['lost' => $copy->lost] : null);
    }

    /** Their own sent entries that have something to copy, latest competition first */
    private function past(User $user): Collection
    {
        return $user->onlineEntries()->with('getCompetition', 'latestRevision', 'acceptedRevision')->get()
            ->filter(fn (OnlineEntry $entry) => EntryCopy::canCopy($entry))
            ->sortByDesc(fn (OnlineEntry $entry) => $entry->getCompetition->when)
            ->map(fn (OnlineEntry $entry) => [
                'id' => $entry->id,
                'competition' => $entry->getCompetition->name,
                'when' => $entry->getCompetition->when->toDateString(),
                'title' => $entry->title(),
            ])
            ->values();
    }

    private function copy(Request $request, EntryForm $form, Competition $comp): EntryCopy
    {
        $id = $request->input('copy');
        $from = is_string($id) ? $request->user()->onlineEntries()->whereKey($id)->first() : null;

        if (!$from || !EntryCopy::canCopy($from)) {
            throw ValidationException::withMessages(['copy' => "That entry can't be copied."]);
        }

        return new EntryCopy($from, $form, $comp);
    }

    public function show(Request $request, OnlineEntry $entry): Response
    {
        $this->authorizeEntry($request, $entry);

        $comp = $entry->getCompetition;
        $form = $comp->entryForm;
        $isOwner = $entry->isOwnedBy($request->user());

        return Inertia::render('Manage/Entering/Edit', [
            ...self::formProps($form, $comp),
            'entry' => [
                'id' => $entry->id,
                'reference' => $entry->reference,
                'version' => $entry->draftVersion(),
                'isOwner' => $isOwner,
                'status' => $entry->status,
                'note' => $entry->note,
                'inCompetition' => $entry->accepted_revision !== null,
                'canEdit' => $entry->canEdit(),
                'canWithdraw' => $entry->canWithdraw(),
                'changesAllowed' => $entry->changes_allowed_at !== null,
                'over' => $comp->isOver(),
                'answersDeleted' => $entry->answers_deleted_at !== null,
                'namesRemoved' => $entry->names_removed_at !== null,
                'canRemoveNames' => $isOwner && $entry->canRemoveNames(),
                'unsentChanges' => $entry->hasUnsentChanges(),
                'sentAt' => $entry->latestRevision ? EntryForm::inWords($entry->latestRevision->created_at) : null,
                // only when it could have been someone else
                'sentBy' => $entry->accounts->count() > 1 ? User::find($entry->latestRevision?->user)?->name : null,
            ],
            'items' => $entry->draft,
            'answers' => $entry->answers ?? [],
            'sent' => $this->standing($entry),
            'payment' => $this->payment($entry),
            'people' => EntryPeopleController::props($entry, $request->user()),
            // only straight after copying a past entry into it
            'copied' => session('copied'),
            'remindersUrl' => EntryReminders::settingsUrl($entry, $request->user()),
            'preview' => false,
        ]);
    }

    /** What the Organiser has or accepted, as it was asked and priced then. Null when it's never been sent */
    private function standing(OnlineEntry $entry): ?array
    {
        $revision = $entry->standingRevision();

        return $revision ? [
            'questions' => $revision->askedQuestions()->map->shape()->values(),
            'prices' => $revision->prices ?? [],
        ] : null;
    }

    /** What they've to pay and have paid, once it's been sent and there's anything to say. Not the Organiser's notes */
    private function payment(OnlineEntry $entry): ?array
    {
        $balance = new EntryBalance($entry);

        if ($entry->status === 'draft' || ($balance->total === 0 && $entry->payments->isEmpty())) {
            return null;
        }

        return [
            ...$balance->shape(),
            'accepted' => $balance->accepted !== null,
            'payments' => $entry->payments->whereNull('reversed_at')
                ->map(fn ($payment) => ['id' => $payment->id, 'amount' => $payment->amount, 'paidOn' => $payment->paid_on->toDateString()])->values(),
        ];
    }

    /** What the page needs to draw a competition's form, for an entry or an Organiser's preview */
    public static function formProps(EntryForm $form, Competition $comp): array
    {
        $content = new EntryContent($form, $comp);

        return [
            'competition' => self::competition($comp),
            'form' => [
                'levels' => $content->levels(),
                'leagues' => $form->ask_leagues ? $comp->getLeagues()->orderBy('name')->get(['id', 'name']) : [],
                'events' => $content->events(),
                'questions' => $content->questions()->map->shape(),
                'fees' => ['club' => $form->club_price, 'team' => $form->team_price, 'competitor' => $form->competitor_price],
                'howToPay' => $form->how_to_pay,
                'contact' => $form->contact_email,
                'payBy' => $form->pay_by?->toDateString(),
                'answersDeletedOn' => $form->answersDeletedOn()->format('j F Y'),
                'closes' => $form->closes_at ? EntryForm::inWords($form->closes_at) : null,
                'status' => $form->status(),
            ],
        ];
    }

    /** Saves the draft as it's filled in. Answers with JSON, so the page isn't disturbed */
    public function update(Request $request, OnlineEntry $entry)
    {
        $this->authorizeEntry($request, $entry);

        DB::transaction(function () use ($request, $entry) {
            $entry = $this->lockForEditing($entry);
            abort_if($this->changedElsewhere($request, $entry), 409);
            $content = $this->content($entry);
            $entry->draft_editor = $this->editor($request);
            $entry->draft = $content->clean($request->input('items'));
            $entry->answers = $content->cleanAnswers($request->input('answers'));
            $entry->unsent_since = $entry->hasUnsentChanges() ? ($entry->unsent_since ?? now()) : null;
            $entry->save();
        });

        return response()->json(['saved' => true]);
    }

    /**
     * What a pasted list or CSV would make of the entry, to check before it's used. Saves nothing: the page puts
     * it in the draft, which then saves like anything typed. Answers with JSON.
     */
    public function readList(Request $request, OnlineEntry $entry)
    {
        $this->authorizeEntry($request, $entry);
        abort_unless($entry->canEdit(), 403);

        // from the body as it was sent: input() has been trimmed, which loses an empty first cell
        $text = json_decode($request->getContent(), true)['text'] ?? null;

        if (!is_string($text) || trim($text) === '') {
            throw ValidationException::withMessages(['text' => 'Paste a list, or choose a file.']);
        }

        if (mb_strlen($text) > EntryList::LONGEST) {
            throw ValidationException::withMessages(['text' => 'That\'s too long. One entry can have ' . EntryContent::MAX_ITEMS . ' teams and competitors.']);
        }

        $header = $request->input('header');
        $columns = $request->input('columns');
        $current = $request->input('items');

        return response()->json((new EntryList($this->content($entry), $entry->getCompetition))->read(
            $text,
            is_bool($header) ? $header : null,
            is_array($columns) ? $columns : null,
            is_array($current) ? $current : [],
            $request->boolean('replace'),
        ));
    }

    public function send(Request $request, OnlineEntry $entry): RedirectResponse
    {
        $this->authorizeEntry($request, $entry);
        $request->validate(['confirmed' => ['accepted']], [
            'confirmed.accepted' => 'Tick this to send your entry.',
        ]);

        $sent = DB::transaction(function () use ($request, $entry) {
            $entry = $this->lockForEditing($entry);
            $content = $this->content($entry);

            if ($this->changedElsewhere($request, $entry)) {
                throw ValidationException::withMessages(['changed' => 'This entry has been changed somewhere else since you opened it.']);
            }

            // the page sends what it shows, so a save still on its way can't be missed
            $items = $content->clean($request->input('items'));
            $answers = $content->cleanAnswers($request->input('answers'));

            if ($problems = $content->problems($items, $answers)) {
                throw ValidationException::withMessages($problems);
            }

            $entry->draft = $items;
            $entry->draft_editor = $this->editor($request);
            $entry->answers = $answers;

            // already sent exactly this, from a double click, or accepted as it is
            if (in_array($entry->status, ['sent', 'accepted']) && !$entry->hasUnsentChanges()) {
                return false;
            }

            $prices = $content->prices($items, $answers);
            $total = EntryPrices::total($prices);

            // the page's total came from prices that have since changed: show them the new one before they agree to it
            if ($total !== $request->integer('total')) {
                throw ValidationException::withMessages([
                    'total' => 'The prices have changed since you opened this. The total is now ' . Money::format($total) . '. Check it, then send again.',
                ]);
            }

            $entry->revisions()->create([
                'user' => $request->user()->id,
                'content' => $items,
                'answers' => $answers,
                'questions' => $content->questions()->map->snapshot()->all(),
                'prices' => $prices,
                'total' => $total,
            ]);
            $entry->status = 'sent';
            $entry->unsent_since = null;
            $entry->waiting_since = now();
            $entry->changes_allowed_at = null;
            $entry->note = null;
            $entry->save();

            $entry->getCompetition->recordActivity('ONLINE_ENTRY_SENT', 'Sent an online entry', related: $entry->getCompetition);

            return true;
        });

        if ($sent) {
            foreach ($entry->accounts as $user) {
                Mail::to($user)->send(new OnlineEntryReceivedMail($entry));
            }
        }

        return back()->with('success', 'Entry sent');
    }

    public function withdraw(Request $request, OnlineEntry $entry): RedirectResponse
    {
        $this->authorizeEntry($request, $entry);

        DB::transaction(function () use ($entry) {
            $entry = $this->lockForEditing($entry);
            abort_unless($entry->canWithdraw(), 403);

            $entry->status = 'withdrawn';
            $entry->waiting_since = now();
            $entry->changes_allowed_at = null;
            $entry->note = null;
            $entry->save();
            $entry->getCompetition->recordActivity('ONLINE_ENTRY_WITHDRAWN', 'Withdrew an online entry', related: $entry->getCompetition);
        });

        return back()->with('success', 'Entry withdrawn');
    }

    /** Back to what was last sent */
    public function revert(Request $request, OnlineEntry $entry): RedirectResponse
    {
        $this->authorizeEntry($request, $entry);

        DB::transaction(function () use ($entry) {
            $entry = $this->lockForEditing($entry);
            $standing = $entry->standingRevision() ?? abort(404);

            $entry->restoreDraft($standing);
            $entry->unsent_since = null;
            $entry->save();
        });

        return back()->with('success', 'Changes discarded');
    }

    /** Takes competitors' names out of one that's over, so they aren't kept for longer than they're needed */
    public function removeNames(Request $request, OnlineEntry $entry): RedirectResponse
    {
        $this->authorizeEntry($request, $entry);

        DB::transaction(function () use ($request, $entry) {
            $entry = OnlineEntry::lockForUpdate()->findOrFail($entry->id);
            abort_unless($entry->isOwnedBy($request->user()) && $entry->canRemoveNames(), 403);
            $entry->removeNames();
        });

        return back()->with('success', 'Names removed');
    }

    /** Only a draft that's never been sent: anything else is withdrawn, so the Organisers still know of it */
    public function destroy(Request $request, OnlineEntry $entry): RedirectResponse
    {
        $this->authorizeEntry($request, $entry);

        DB::transaction(function () use ($request, $entry) {
            $entry = OnlineEntry::lockForUpdate()->findOrFail($entry->id);
            abort_unless($entry->isOwnedBy($request->user()) && $entry->status === 'draft', 403);
            $entry->delete();
        });

        return redirect()->route('manage.my_entries.index')->with('success', 'Draft deleted');
    }

    /** Not found, rather than forbidden: nobody else needs to know it exists */
    private function authorizeEntry(Request $request, OnlineEntry $entry): void
    {
        abort_unless($entry->belongsToUser($request->user()), 404);
    }

    /**
     * Whether someone else, or another tab, has saved the draft since this page was opened, so saving would undo
     * what they did. `editor` is this page's own id: if it saved last, nobody has.
     */
    private function changedElsewhere(Request $request, OnlineEntry $entry): bool
    {
        $editor = $this->editor($request);

        return $request->filled('version') && $request->input('version') !== $entry->draftVersion()
            && ($editor === null || $editor !== $entry->draft_editor);
    }

    private function editor(Request $request): ?string
    {
        $editor = $request->input('editor');

        return is_string($editor) && strlen($editor) <= 32 ? $editor : null;
    }

    private function lockForEditing(OnlineEntry $entry): OnlineEntry
    {
        $entry = OnlineEntry::lockForUpdate()->findOrFail($entry->id);

        abort_unless($entry->canEdit(), 403, "Entries have closed, so this can't be changed.");

        return $entry;
    }

    private function content(OnlineEntry $entry): EntryContent
    {
        return new EntryContent($entry->getCompetition->entryForm, $entry->getCompetition);
    }

    private function form(Competition $comp): EntryForm
    {
        $form = $comp->entryForm;
        abort_if($form === null || $form->status() === 'off', 404);

        return $form;
    }

    private function existing(User $user, Competition $comp): ?OnlineEntry
    {
        return $user->onlineEntries()->where('online_entries.competition', $comp->id)->first();
    }

    /** Wrong codes are limited for the account and for the competition, as an Organiser's own may be easy to guess */
    private function checkCode(Request $request, EntryForm $form, Competition $comp): void
    {
        if (!$form->needsCode()) {
            return;
        }

        $limits = ["entry-code:{$comp->id}:{$request->user()->id}" => 5, "entry-code:{$comp->id}" => 200];

        foreach ($limits as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $minutes = ceil(RateLimiter::availableIn($key) / 60);
                throw ValidationException::withMessages(['code' => "Too many wrong codes. Try again in {$minutes} minute(s)."]);
            }
        }

        $code = $request->input('code');

        if ($form->acceptsCode(is_string($code) ? $code : null)) {
            return;
        }

        foreach (array_keys($limits) as $key) {
            RateLimiter::hit($key, 10 * 60);
        }

        throw ValidationException::withMessages(['code' => "That code isn't right. Check it with the Organiser."]);
    }

    private static function competition(Competition $comp): array
    {
        return [
            'id' => $comp->id,
            'name' => $comp->name,
            'when' => $comp->when->toDateString(),
            'where' => $comp->where,
            'url' => RouteHelpers::mainRoute('landing.competition.enter', $comp->getSlug()),
        ];
    }
}
