<?php

namespace App\Http\Requests\Entries;

use App\Models\EntryFormQuestion;
use App\Services\OnlineEntries\Questions\QuestionType;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A Question on an Entry form. Prices are in pounds, as they're typed.
 */
class SaveEntryQuestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // handled by route middleware
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        $question = $this->route('question');
        // what was sent wouldn't make sense if these changed
        $fixed = $question && $question->form->hasBeenSent();
        $range = ['nullable', 'integer', $this->input('type') === 'quantity' ? 'min:1' : 'min:-1000000', 'max:1000000'];

        return [
            'scope' => ['required', Rule::in($fixed ? [$question->scope] : EntryFormQuestion::SCOPES)],
            'type' => ['required', Rule::in($fixed ? [$question->type] : array_keys(QuestionType::TYPES))],
            'label' => ['required', 'string', 'max:200'],
            'help' => ['nullable', 'string', 'max:500'],
            'required' => ['required', 'boolean'],
            'unit_price' => ['nullable', 'regex:' . Money::FORMAT],
            'min' => $range,
            'max' => [...$range, ...($this->filled('min') ? ['gte:min'] : [])],
            'choices' => [Rule::requiredIf($this->input('type') === 'choice'), 'array', 'max:50'],
            'choices.*.id' => ['nullable', 'string', 'max:20'],
            'choices.*.label' => ['required', 'string', 'max:200', 'distinct:ignore_case'],
            'choices.*.price' => ['nullable', 'regex:' . Money::FORMAT],
        ];
    }

    public function messages(): array
    {
        return [
            'scope.in' => "This can't change now entries have been sent.",
            'type.in' => "This can't change now entries have been sent.",
            'label.required' => 'Enter the question.',
            'choices.required' => 'Add at least one choice.',
            'choices.*.label.required' => 'Enter a choice, or remove it.',
            'choices.*.label.distinct' => 'Another choice says this.',
            '*.regex' => 'Enter an amount like 10 or 10.50.',
            'choices.*.price.regex' => 'Enter an amount like 10 or 10.50.',
            'max.gte' => "This can't be less than the minimum.",
        ];
    }

    /** The Question's columns, with only what its type uses */
    public function columns(): array
    {
        $values = $this->validated();
        $type = $values['type'];
        $ranged = in_array($type, QuestionType::RANGED);
        $known = array_column($this->route('question')->choices ?? [], 'id');

        return [
            'scope' => $values['scope'],
            'type' => $type,
            'label' => $values['label'],
            'help' => $values['help'] ?? null,
            'required' => $values['required'],
            'unit_price' => in_array($type, QuestionType::PRICED) ? Money::toPence($values['unit_price'] ?? null) : null,
            'min' => $ranged ? $values['min'] ?? null : null,
            'max' => $ranged ? $values['max'] ?? null : null,
            // a choice keeps its id for good, so what's been picked still points to it
            'choices' => $type !== 'choice' ? null : array_map(fn ($choice) => [
                'id' => in_array($choice['id'] ?? null, $known, true) ? $choice['id'] : Str::lower(Str::random(10)),
                'label' => $choice['label'],
                'price' => Money::toPence($choice['price'] ?? null),
            ], array_values($values['choices'])),
        ];
    }
}
