<?php

namespace App\Http\Controllers\Manage;

use App\Helpers\CompetitionHeader;
use App\Helpers\RouteHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Entries\SaveEntryFormRequest;
use App\Models\Competition;
use App\Models\EntryForm;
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
                ...$form->only(['enabled', 'enters', 'ask_competitors', 'ask_leagues', 'ask_seeds', 'intro', 'club_limit', 'team_limit', 'competitor_limit', 'code']),
                'opens_at' => EntryForm::toLocalInput($form->opens_at),
                'closes_at' => EntryForm::toLocalInput($form->closes_at),
            ],
            'status' => $form->status(),
            'link' => RouteHelpers::mainRoute('landing.competition.enter', $comp->getSlug()),
            // reloaded on its own to generate another
            'newCode' => EntryForm::generateCode(),
            'usesSeeds' => (bool) $comp->use_seeds,
            'hasLeagues' => $comp->getLeagues()->exists(),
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
