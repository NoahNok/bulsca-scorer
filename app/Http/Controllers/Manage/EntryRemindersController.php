<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Models\OnlineEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Turning reminder emails about Online entries off and on again. Opened from a signed link in each reminder,
 * so it works signed out and only for the person it was sent to. Opening it changes nothing, as email
 * scanners open links too.
 */
class EntryRemindersController extends Controller
{
    public function show(Request $request, OnlineEntry $entry, User $user): Response
    {
        $account = $entry->accounts()->findOrFail($user->id);

        return Inertia::render('Manage/Auth/EntryReminders', [
            'competition' => $entry->getCompetition->name,
            'reminders' => match (true) {
                !$account->entry_reminders => 'all_off',
                !$account->pivot->reminders => 'off',
                default => 'on',
            },
            // with its signature
            'url' => $request->getRequestUri(),
        ]);
    }

    public function update(Request $request, OnlineEntry $entry, User $user): RedirectResponse
    {
        $entry->accounts()->findOrFail($user->id);
        $reminders = $request->validate(['reminders' => ['required', Rule::in(['on', 'off', 'all_off'])]])['reminders'];

        if ($reminders !== 'all_off') {
            $entry->accounts()->updateExistingPivot($user->id, ['reminders' => $reminders === 'on']);
        }

        if ($reminders !== 'off') {
            $user->forceFill(['entry_reminders' => $reminders === 'on'])->save();
        }

        return redirect()->to($request->getRequestUri());
    }
}
