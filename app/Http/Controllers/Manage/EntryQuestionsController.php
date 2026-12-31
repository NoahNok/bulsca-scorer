<?php

namespace App\Http\Controllers\Manage;

use App\Helpers\CompetitionHeader;
use App\Http\Controllers\Controller;
use App\Http\Requests\Entries\SaveEntryQuestionRequest;
use App\Models\Competition;
use App\Models\EntryForm;
use App\Models\EntryFormQuestion;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Questions on a competition's Entry form (Svelte, in CompetitionLayout, Organisers only), each saved on
 * its own from a dialog. The form has to have been saved once first.
 */
class EntryQuestionsController extends Controller
{
    public function index(Competition $comp): Response
    {
        $form = $this->form($comp);

        return Inertia::render('Manage/Competition/EntryQuestions', [
            'competition' => CompetitionHeader::for($comp),
            'questions' => $form->questions()->whereNull('archived_at')->get()->map(fn (EntryFormQuestion $question) => [
                ...$question->shape(),
                'unitPriceInput' => Money::toInput($question->unit_price),
                'choices' => collect($question->choices)->map(fn ($choice) => [...$choice, 'priceInput' => Money::toInput($choice['price'])]),
            ]),
            // who it can be asked about, for this form
            'levels' => $form->levels(),
            // what a Question asks, and who about, is fixed from then
            'sent' => $form->hasBeenSent(),
            'most' => EntryFormQuestion::MOST,
        ]);
    }

    public function store(Competition $comp, SaveEntryQuestionRequest $request): RedirectResponse
    {
        $form = $this->form($comp);

        if ($form->questions()->whereNull('archived_at')->count() >= EntryFormQuestion::MOST) {
            throw ValidationException::withMessages(['label' => 'A form can have ' . EntryFormQuestion::MOST . ' questions. Remove one first.']);
        }

        $form->questions()->create([...$request->columns(), 'position' => $form->questions()->max('position') + 1]);

        return back()->with('success', 'Question added');
    }

    public function update(Competition $comp, EntryFormQuestion $question, SaveEntryQuestionRequest $request): RedirectResponse
    {
        $this->authorizeQuestion($comp, $question);
        $question->fill($request->columns());

        // now a different question, so answers to the one on the template don't belong to it
        if ($question->isDirty(['scope', 'type'])) {
            $question->template_key = null;
        }
        $question->save();

        return back()->with('success', 'Question saved');
    }

    /** Kept, but not asked any more, once anything's been sent that might answer it */
    public function destroy(Competition $comp, EntryFormQuestion $question): RedirectResponse
    {
        $this->authorizeQuestion($comp, $question);

        $question->form->hasBeenSent()
            ? $question->forceFill(['archived_at' => now()])->save()
            : $question->delete();

        return back()->with('success', 'Question removed');
    }

    public function reorder(Request $request, Competition $comp): RedirectResponse
    {
        $ids = $request->validate(['questions' => ['required', 'array'], 'questions.*' => ['integer']])['questions'];

        foreach (array_values($ids) as $position => $id) {
            $this->form($comp)->questions()->whereKey($id)->update(['position' => $position + 1]);
        }

        return back();
    }

    private function form(Competition $comp): EntryForm
    {
        return $comp->entryForm ?? abort(404);
    }

    private function authorizeQuestion(Competition $comp, EntryFormQuestion $question): void
    {
        abort_unless($question->archived_at === null && $question->entry_form === $this->form($comp)->id, 404);
    }
}
