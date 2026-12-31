<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Mail\OnlineEntryInviteMail;
use App\Models\OnlineEntry;
use App\Models\OnlineEntryInvite;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sharing an Online entry. Its owner invites helpers by email, removes them, or hands it over to one. A helper
 * can do everything else but delete it or take the names out, and can leave.
 */
class EntryPeopleController extends Controller
{
    /** What the entry's page shows, for one of the people on it */
    public static function props(OnlineEntry $entry, User $user): array
    {
        $manages = $entry->isOwnedBy($user);

        return [
            'accounts' => $entry->accounts->map(fn (User $account) => [
                'id' => $account->id,
                'name' => $account->name,
                'email' => $account->email,
                'owner' => $account->pivot->role === 'owner',
                'you' => $account->is($user),
            ])->values(),
            'invites' => $manages ? $entry->invites()->oldest()->get(['id', 'email']) : [],
            'manages' => $manages,
            'canInvite' => $manages && $entry->canShare(),
        ];
    }

    public function invite(Request $request, OnlineEntry $entry): RedirectResponse
    {
        $this->authorizeOwner($request, $entry);
        $email = mb_strtolower($request->validate(['email' => ['required', 'email', 'max:255']], [
            'email.*' => 'Enter an email address, like name@example.com.',
        ])['email']);

        [$invite, $token] = $this->locked($entry, function (OnlineEntry $entry) use ($request, $email) {
            abort_unless($entry->canShare(), 403);
            $refuse = fn (string $why) => throw ValidationException::withMessages(['email' => $why]);

            if ($entry->accounts->contains(fn (User $account) => mb_strtolower($account->email) === $email)) {
                $refuse('They can already change this entry.');
            }

            // sent again if they've lost it, which stops the first link working
            $invite = $entry->invites()->firstWhere('email', $email);

            if (!$invite && $entry->accounts->count() + $entry->invites()->count() >= OnlineEntry::MOST_PEOPLE) {
                $refuse('An entry can have ' . OnlineEntry::MOST_PEOPLE . ' people at most, counting invites.');
            }

            $invite ??= $entry->invites()->make(['email' => $email]);
            $invite->invited_by = $request->user()->id;
            $token = $invite->generateToken();
            $invite->save();

            return [$invite, $token];
        });

        Mail::to($email)->send(new OnlineEntryInviteMail($invite, $token));

        return back()->with('success', 'Invite sent');
    }

    public function cancelInvite(Request $request, OnlineEntry $entry, string $invite): RedirectResponse
    {
        $this->authorizeOwner($request, $entry);
        $entry->invites()->whereKey($invite)->delete();

        return back()->with('success', 'Invite cancelled');
    }

    /** The owner removing a helper, or a helper leaving */
    public function remove(Request $request, OnlineEntry $entry, User $user): RedirectResponse
    {
        $leaving = $user->is($request->user());
        abort_unless($entry->belongsToUser($request->user()), 404);

        $this->locked($entry, function (OnlineEntry $entry) use ($request, $user, $leaving) {
            abort_unless($leaving || $entry->isOwnedBy($request->user()), 403);
            // there's always an owner: they hand it over first
            abort_if($entry->isOwnedBy($user), 403);
            $entry->accounts()->detach($user->id);
        });

        return $leaving
            ? redirect()->route('manage.my_entries.index')->with('success', "You've left the entry")
            : back()->with('success', 'Removed');
    }

    /** Makes a helper the owner, and its owner a helper */
    public function handOver(Request $request, OnlineEntry $entry, User $user): RedirectResponse
    {
        $this->authorizeOwner($request, $entry);

        $this->locked($entry, function (OnlineEntry $entry) use ($request, $user) {
            abort_unless($entry->isOwnedBy($request->user()), 403);
            $entry->accounts()->findOrFail($user->id);
            $entry->accounts()->updateExistingPivot($request->user()->id, ['role' => 'helper']);
            $entry->accounts()->updateExistingPivot($user->id, ['role' => 'owner']);
        });

        return back()->with('success', 'Entry handed over');
    }

    // Answering an invite, from the link in its email

    public function show(Request $request, OnlineEntryInvite $invite): Response|RedirectResponse
    {
        if ($refused = $this->refuse($request, $invite)) {
            return $refused;
        }

        $own = $this->otherEntry($request->user(), $invite);

        return Inertia::render('Manage/Auth/EntryInvite', [
            'invite' => ['id' => $invite->id, 'from' => $invite->invitedBy?->name],
            'token' => $request->input('token'),
            'competition' => $invite->entry->getCompetition->name,
            // an account can only be on one entry for a competition
            'own' => $own ? ['url' => route('manage.my_entries.show', $own), 'draft' => $own->status === 'draft', 'helping' => !$own->isOwnedBy($request->user())] : null,
        ]);
    }

    public function accept(Request $request, OnlineEntryInvite $invite): RedirectResponse
    {
        if ($refused = $this->refuse($request, $invite)) {
            return $refused;
        }

        DB::transaction(function () use ($request, $invite) {
            $entry = OnlineEntry::lockForUpdate()->findOrFail($invite->online_entry);
            // cancelled, or accepted by a double click, while this waited
            abort_unless($entry->invites()->whereKey($invite->id)->exists(), 404);

            if ($this->otherEntry($request->user(), $invite)) {
                throw ValidationException::withMessages(['invite' => "You're already on an entry for this competition."]);
            }

            $entry->accounts()->attach($request->user()->id, ['role' => 'helper', 'competition' => $entry->competition]);
            $invite->delete();
        });

        return redirect()->route('manage.my_entries.show', $invite->online_entry)->with('success', 'You can now help with this entry');
    }

    public function decline(Request $request, OnlineEntryInvite $invite): RedirectResponse
    {
        if ($refused = $this->refuse($request, $invite)) {
            return $refused;
        }

        $invite->delete();

        return redirect()->route('manage.my_entries.index')->with('success', 'Invite declined');
    }

    /** Accepted, declined or cancelled. Also the routes' `missing` handler */
    public static function noLongerValid(): RedirectResponse
    {
        return redirect()->route('manage.my_entries.index')->with('alert-error', 'That invite is no longer valid.');
    }

    private function refuse(Request $request, OnlineEntryInvite $invite): ?RedirectResponse
    {
        if (!$invite->hasToken($request->input('token')) || !$invite->entry->canShare()) {
            return self::noLongerValid();
        }

        if (!$invite->isFor($request->user())) {
            return redirect()->route('manage.my_entries.index')
                ->with('alert-error', 'That invite is for a different account. Sign in with the email it was sent to.');
        }

        return null;
    }

    private function otherEntry(User $user, OnlineEntryInvite $invite): ?OnlineEntry
    {
        return $user->onlineEntries()->where('online_entries.competition', $invite->entry->competition)->first();
    }

    private function authorizeOwner(Request $request, OnlineEntry $entry): void
    {
        abort_unless($entry->belongsToUser($request->user()), 404);
        abort_unless($entry->isOwnedBy($request->user()), 403);
    }

    private function locked(OnlineEntry $entry, Closure $change): mixed
    {
        return DB::transaction(fn () => $change(OnlineEntry::lockForUpdate()->findOrFail($entry->id)));
    }
}
