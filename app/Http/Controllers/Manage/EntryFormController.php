<?php

namespace App\Http\Controllers\Manage;

use App\Helpers\CompetitionHeader;
use App\Helpers\RouteHelpers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Entries\SaveEntryFormRequest;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Services\OnlineEntries\EntryContent;
use App\Support\Money;
use Illuminate\Support\Facades\Gate;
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
                ...$form->only(['enabled', 'show_enter', 'enters', 'ask_competitors', 'ask_leagues', 'ask_seeds', 'intro', 'contact_email', 'club_limit', 'team_limit', 'competitor_limit', 'code', 'remind_unsent', 'remind_sent_back', 'remind_waiting', 'remind_closed', 'remind_payment', 'how_to_pay', 'keep_months']),
                'club_price' => Money::toInput($form->club_price),
                'team_price' => Money::toInput($form->team_price),
                'competitor_price' => Money::toInput($form->competitor_price),
                'pay_by' => $form->pay_by?->toDateString() ?? '',
                'opens_at' => EntryForm::toLocalInput($form->opens_at),
                'closes_at' => EntryForm::toLocalInput($form->closes_at),
            ],
            'status' => $form->status(),
            'link' => RouteHelpers::mainRoute('landing.competition.enter', $comp->getSlug()),
            // reloaded on its own to generate another
            'newCode' => EntryForm::generateCode(),
            // a private one has no public pages to put a button on
            'isPublic' => (bool) $comp->show_competition,
            'usesSeeds' => (bool) $comp->use_seeds,
            // who enters can't change under entries already being filled in
            'started' => $comp->onlineEntries()->exists(),
            // answers can't be kept for longer than people were told when they sent them
            'keepAtMost' => $form->exists && $form->hasBeenSent() ? $form->keep_months : EntryForm::KEEP_MONTHS[1],
            'questions' => $form->exists ? [
                'url' => route('manage.competitions.entry_questions', $comp),
                'count' => $form->questions()->whereNull('archived_at')->count(),
            ] : null,
            'templates' => [
                // to start from, until anyone's started an entry
                'choices' => $comp->getOrganisation?->entryFormTemplates()->get(['id', 'name']) ?? [],
                'canSave' => $form->exists && $comp->getOrganisation && Gate::allows('access', [$comp->getOrganisation, 'admin']),
            ],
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
            'entry' => ['id' => '', 'version' => '', 'sentBy' => null, 'isOwner' => true, 'reference' => EntryForm::generateCode(5), 'status' => 'draft', 'note' => null, 'inCompetition' => false, 'canEdit' => true, 'canWithdraw' => false, 'namesRemoved' => false, 'answersDeleted' => false, 'canRemoveNames' => false, 'unsentChanges' => false, 'sentAt' => null],
            'items' => (new EntryContent($form, $comp))->blank(),
            'answers' => [],
            'sent' => null,
            'payment' => null,
            'copied' => null,
            'people' => null,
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

        // Add questions, on a form that hadn't been saved
        $to = $request->input('then') === 'questions' ? redirect()->route('manage.competitions.entry_questions', $comp) : back();

        return $to->with('success', 'Entry form saved');
    }
}
