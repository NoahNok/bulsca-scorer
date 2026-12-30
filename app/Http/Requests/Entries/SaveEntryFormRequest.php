<?php

namespace App\Http\Requests\Entries;

use App\Models\EntryForm;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A competition's Entry form. Times are UK times, as a datetime-local input sends them.
 */
class SaveEntryFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // handled by route middleware
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['code' => EntryForm::normaliseCode($this->string('code')) ?: null]);
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        $limit = ['nullable', 'integer', 'min:1', 'max:100000'];

        return [
            'enabled' => ['required', 'boolean'],
            'opens_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            // there's always an end to it, so one can't be left open by accident
            'closes_at' => [
                'nullable',
                Rule::requiredIf($this->boolean('enabled')),
                'date_format:Y-m-d\TH:i',
                ...($this->filled('opens_at') ? ['after:opens_at'] : []),
            ],
            'enters' => ['required', Rule::in($this->allowedEnters())],
            'ask_competitors' => ['required', 'boolean'],
            'ask_leagues' => ['required', 'boolean'],
            'ask_seeds' => ['sometimes', 'boolean'],
            'intro' => ['nullable', 'string', 'max:5000'],
            'club_limit' => $limit,
            'team_limit' => $limit,
            'competitor_limit' => $limit,
            'remind_unsent' => ['sometimes', 'boolean'],
            'remind_sent_back' => ['sometimes', 'boolean'],
            'remind_closed' => ['sometimes', 'boolean'],
            'needs_code' => ['required', 'boolean'],
            'code' => ['nullable', Rule::requiredIf($this->boolean('needs_code')), 'regex:' . EntryForm::CODE_FORMAT],
        ];
    }

    /** Entries already started are shaped by who enters, so it's fixed once there are any */
    private function allowedEnters(): array
    {
        $comp = $this->route('comp');

        return $comp->entryForm && $comp->onlineEntries()->exists() ? [$comp->entryForm->enters] : EntryForm::ENTERS;
    }

    public function messages(): array
    {
        return [
            'enters.in' => "This can't change now people have started entries.",
            'closes_at.required' => 'Choose when entries close.',
            'closes_at.after' => 'Entries have to close after they open.',
            'code.required' => 'Enter a code, or generate one.',
            'code.regex' => 'Use 4 to 20 letters and digits, with no spaces or symbols.',
            '*_limit.min' => 'Enter 1 or more, or leave it empty.',
            '*_limit.integer' => 'Enter a whole number, or leave it empty.',
        ];
    }

    /** The form's columns, with times in UTC and no code unless one's needed */
    public function columns(): array
    {
        $values = $this->safe()->except(['needs_code']);

        return [
            ...$values,
            'opens_at' => EntryForm::fromLocalInput($values['opens_at'] ?? null),
            'closes_at' => EntryForm::fromLocalInput($values['closes_at'] ?? null),
            'code' => $this->boolean('needs_code') ? $values['code'] : null,
        ];
    }
}
