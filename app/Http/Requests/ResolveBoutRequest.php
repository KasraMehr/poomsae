<?php

namespace App\Http\Requests;

use App\Models\Bout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ResolveBoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('operate', $this->route('tournament'));
    }

    public function rules(): array
    {
        return [
            'winner_entry_id' => [
                Rule::requiredIf(fn () => ! in_array($this->input('decision_type'), ['reschedule', 'administrative_score'], true) && ($this->input('decision_type') !== 'walkover' || ($this->route('bout') instanceof Bout && $this->route('bout')->entries()->count() === 2))),
                'nullable',
                'integer',
            ],
            'reason' => ['required', 'string', 'min:5', 'max:900'],
            'decision_type' => ['sometimes', Rule::in(['tie', 'walkover', 'reschedule', 'administrative_score'])],
            'scores' => ['required_if:decision_type,administrative_score', 'array'],
            'scores.*' => ['required', 'regex:/^\d{1,2}(?:\.\d{1,6})?$/'],
            'confirmed' => ['accepted_if:decision_type,walkover'],
        ];
    }
}
