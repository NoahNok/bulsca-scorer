<?php

namespace App\Http\Controllers\Manage;

use App\Helpers\OrganisationHeader;
use App\Http\Controllers\Controller;
use App\Models\Competition;
use App\Models\EntryFormTemplate;
use App\Models\Organisation\Organisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * An organisation's Entry form templates (Svelte). They're saved from a competition's Entry form and copied
 * into others from there; the organisation's own page renames and deletes them.
 */
class EntryFormTemplatesController extends Controller
{
    public function index(Organisation $organisation): Response
    {
        return Inertia::render('Manage/Organisation/EntryFormTemplates', [
            'organisation' => OrganisationHeader::for($organisation),
            'templates' => $organisation->entryFormTemplates->map(fn (EntryFormTemplate $template) => [
                'id' => $template->id,
                'name' => $template->name,
                'enters' => $template->settings['enters'],
                'questions' => array_column($template->questions, 'label'),
            ]),
        ]);
    }

    public function update(Request $request, Organisation $organisation, EntryFormTemplate $template): RedirectResponse
    {
        $this->ensureOwns($organisation, $template);
        $template->update(['name' => $this->name($request, $organisation, $template)]);

        return back()->with('success', 'Template renamed');
    }

    /** Forms made from it have their own copy */
    public function destroy(Organisation $organisation, EntryFormTemplate $template): RedirectResponse
    {
        $this->ensureOwns($organisation, $template);
        $template->delete();

        return back()->with('success', "{$template->name} deleted");
    }

    /** Saves a competition's Entry form as a new template, or over one there already */
    public function store(Request $request, Competition $comp): RedirectResponse
    {
        $form = $comp->entryForm ?? abort(404);
        $organisation = $comp->getOrganisation ?? abort(404);
        // it's the organisation's, so not for someone who only has the competition
        Gate::authorize('access', [$organisation, 'admin']);

        if ($request->filled('replace')) {
            $template = $organisation->entryFormTemplates()->find($request->integer('replace'))
                ?? throw ValidationException::withMessages(['replace' => "That template isn't there any more."]);
        } else {
            $template = new EntryFormTemplate(['name' => $this->name($request, $organisation)]);
            $template->organisation = $organisation->id;
        }

        $template->copyFrom($form);

        return back()->with('success', "Saved as {$template->name}");
    }

    /** Starts a competition's Entry form from one, in place of whatever it had */
    public function apply(Request $request, Competition $comp): RedirectResponse
    {
        $template = $comp->getOrganisation?->entryFormTemplates()->find($request->integer('template'))
            ?? throw ValidationException::withMessages(['template' => 'Choose a template.']);

        DB::transaction(function () use ($comp, $template) {
            // entries already started are shaped by the form they were started on
            if (Competition::lockForUpdate()->findOrFail($comp->id)->onlineEntries()->exists()) {
                throw ValidationException::withMessages(['template' => 'People have started entries, so the form can\'t be replaced.']);
            }

            $template->copyTo($comp);
        });

        return redirect()->route('manage.competitions.entry_form', $comp)->with('success', "Started from {$template->name}");
    }

    private function name(Request $request, Organisation $organisation, ?EntryFormTemplate $template = null): string
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('entry_form_templates')->where('organisation', $organisation->id)->ignore($template)],
        ], [
            'name.required' => 'Enter a name.',
            'name.unique' => 'Another template has this name.',
        ])['name'];
    }

    private function ensureOwns(Organisation $organisation, EntryFormTemplate $template): void
    {
        abort_unless((int) $template->organisation === $organisation->id, 404);
    }
}
