<?php

namespace App\Http\Controllers\Manage;

use App\Helpers\CompetitionHeader;
use App\Helpers\RouteHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Entries\SaveEntryFormRequest;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Services\OnlineEntries\EntryContent;
use Inertia\Inertia;

/**
 * Setting up a competition's Entry form (Svelte, in CompetitionLayout, Organisers only). It's made the first
 * time it's saved.
 */
class EntryFormController extends Controller
{
    public function edit(Competition $comp)
    {
        $form = $comp->entryForm ?? new EntryForm();

        return Inertia::render('Manage/Competition/EntryForm', [
            'competition' => CompetitionHeader::for($comp),
            'form' => [
                ...$form->only(['enabled', 'enters', 'ask_competitors', 'ask_leagues', 'ask_seeds', 'intro', 'club_limit', 'team_limit', 'competitor_limit', 'code', 'remind_unsent', 'remind_sent_back', 'remind_closed']),
                'opens_at' => EntryForm::toLocalInput($form->opens_at),
                'closes_at' => EntryForm::toLocalInput($form->closes_at),
            ],
            'status' => $form->status(),
            'link' => RouteHelpers::mainRoute('landing.competition.enter', $comp->getSlug()),
            // reloaded on its own to generate another
            'newCode' => EntryForm::generateCode(),
            'usesSeeds' => (bool) $comp->use_seeds,
            // who enters can't change under entries already being filled in
            'started' => $comp->onlineEntries()->exists(),
            'previewUrl' => $form->exists ? route('manage.competitions.entry_form.preview', $comp) : null,
            'hasLeagues' => $comp->getLeagues()->exists(),
        ]);
    }

    /** The saved form as an Entrant fills it in, with nothing kept */
    public function preview(Competition $comp)
    {
        $form = $comp->entryForm ?? abort(404);

        return Inertia::render('Manage/Entering/Edit', [
            ...MyEntriesController::formProps($form, $comp),
            'entry' => ['id' => '', 'status' => 'draft', 'note' => null, 'inCompetition' => false, 'canEdit' => true, 'canWithdraw' => false, 'namesRemoved' => false, 'canRemoveNames' => false, 'unsentChanges' => false, 'sentAt' => null],
            'items' => (new EntryContent($form, $comp))->blank(),
            'remindersUrl' => null,
            'preview' => true,
        ]);
    }

    public function update(Competition $comp, SaveEntryFormRequest $request)
    {
        $form = $comp->entryForm ?? new EntryForm();
        $form->fill($request->columns());
        $form->competition = $comp->id;
        $form->save();

        return back()->with('success', 'Entry form saved');
    }
}
