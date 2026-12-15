<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CompetitionSetupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('tournament'));
    }

    public function rules(): array
    {
        $tournament = $this->route('tournament');
        $discipline = $this->input('discipline', 'recognized');
        $category = $this->route('category');
        $memberCount = match ($category?->entry_type) {
            'pair' => 2,
            'team' => 3,
            default => 1,
        };

        return match ($this->route()->getActionMethod()) {
            'court' => ['name' => ['required', 'string', 'max:100', Rule::unique('courts')->where('tournament_id', $tournament->id)]],
            'member' => [
                'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
                'name' => ['nullable', 'string', 'max:100'], 'email' => ['required_without:user_id', 'nullable', 'email', 'max:255'],
                'password' => ['nullable', 'string', 'min:12', 'max:255'],
                'role' => ['required', Rule::in(['judge', 'operator', 'display'])],
                'court_id' => [$this->input('role') === 'operator' ? 'nullable' : 'prohibited', 'integer', Rule::exists('courts', 'id')->where('tournament_id', $tournament->id)],
            ],
            'updateMember' => [
                'name' => ['required', 'string', 'max:100'],
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->route('user')?->id)],
                'password' => ['nullable', 'string', 'min:12', 'max:255'],
                'role' => ['required', Rule::in(['judge', 'operator', 'display'])],
                'court_id' => [$this->input('role') === 'operator' ? 'nullable' : 'prohibited', 'integer', Rule::exists('courts', 'id')->where('tournament_id', $tournament->id)],
            ],
            'bulkCategories' => [
                'age_category_ids' => ['required', 'array', 'min:1'],
                'age_category_ids.*' => ['required', 'string', 'distinct', Rule::in(array_keys(config('poomsae.age_categories')))],
                'genders' => ['required', 'array', 'min:1'],
                'genders.*' => ['required', 'string', 'distinct', Rule::in(['male', 'female'])],
                'format' => ['required', Rule::in(['knockout', 'round_robin'])],
                'judge_count' => ['required', 'integer', Rule::in([3, 5, 7])],
                'discard_each_end' => ['required', 'integer', 'min:0', 'max:2'],
                'execution_mode' => ['required', Rule::in(['alternating', 'simultaneous'])],
                'performance_order' => ['required', Rule::in(['consecutive', 'phased'])],
                'planned_round_count' => ['required', 'integer', 'min:1', 'max:20'],
                'form_draw_timing' => ['required', Rule::in(['day_before', 'morning', 'before_stage'])],
                'form_draw_time' => ['required', 'date_format:H:i'],
                'rules_acknowledged' => ['accepted'],
            ],
            'assignCategoryCourts' => [
                'court_ids' => ['required', 'array', 'min:1'],
                'court_ids.*' => ['required', 'integer', 'distinct', Rule::exists('courts', 'id')->where('tournament_id', $tournament->id)],
            ],
            'category' => [
                'name' => ['required', 'string', 'max:100', Rule::unique('categories')->where('tournament_id', $tournament->id)->ignore($this->route('category')?->id)],
                'discipline' => ['sometimes', Rule::in(['recognized', 'freestyle'])],
                'entry_type' => ['sometimes', Rule::in($discipline === 'freestyle' ? ['individual', 'pair'] : ['individual', 'pair', 'team'])],
                'gender' => ['required', Rule::in(['male', 'female'])],
                'age_category' => ['sometimes', 'required', 'string', Rule::in(array_keys(config('poomsae.age_categories')))],
                'minimum_age' => [$this->filled('age_category') ? 'exclude' : 'nullable', 'integer', 'min:1', 'max:100'],
                'maximum_age' => [$this->filled('age_category') ? 'exclude' : 'nullable', 'integer', 'min:1', 'max:100', 'gte:minimum_age'],
                'format' => ['required', Rule::in(['knockout', 'round_robin'])],
                'execution_mode' => ['sometimes', Rule::in($discipline === 'freestyle' ? ['alternating'] : ['alternating', 'simultaneous'])],
                'performance_order' => ['sometimes', Rule::in($discipline === 'freestyle' ? ['consecutive'] : ['consecutive', 'phased'])],
                'judge_count' => ['required', 'integer', Rule::in([3, 5, 7])],
                'accuracy_max' => ['sometimes', 'integer', Rule::in($discipline === 'freestyle' ? [400, 600] : [400])],
                'discard_each_end' => ['required', 'integer', Rule::in(match ($this->integer('judge_count')) {
                    3 => [0], 7 => [1, 2], default => [1],
                })],
                'rules_acknowledged' => ['accepted'],
                'planned_round_count' => [$this->filled('age_category') && $this->input('format') !== 'knockout' ? 'required' : 'sometimes', 'integer', 'min:1'],
                'allow_form_repetition' => ['sometimes', 'boolean'],
                'form_draw_timing' => ['sometimes', Rule::in(['day_before', 'morning', 'before_stage'])],
                'form_draw_time' => ['sometimes', 'date_format:H:i'],
                'draw_method' => ['sometimes', Rule::in(['random'])],
                'form_names' => [$this->filled('age_category') ? 'exclude' : ($discipline === 'recognized' ? 'required' : 'prohibited'), 'array', 'size:'.($this->has('planned_round_count') ? 8 : 2)],
                'form_names.*' => ['required', 'string', 'max:100', 'distinct'],
                'selected_form_numbers' => [$this->filled('age_category') && $discipline === 'recognized' ? 'sometimes' : 'prohibited', 'array', 'list', 'min:2', 'distinct'],
                'selected_form_numbers.*' => ['required', 'integer', 'min:1', 'max:16'],
            ],
            'entry' => [
                'first_name' => [$memberCount === 1 ? 'required' : 'prohibited', 'string', 'max:100'],
                'last_name' => [$memberCount === 1 ? 'required' : 'prohibited', 'string', 'max:100'],
                'birth_date' => [$memberCount === 1 ? 'required' : 'prohibited', 'date_format:Y-m-d', 'before_or_equal:'.$tournament->starts_on->format('Y-m-d')],
                'gender' => [$memberCount === 1 ? 'required' : 'prohibited', Rule::in(['male', 'female'])],
                'club' => [$memberCount === 1 ? 'nullable' : 'prohibited', 'string', 'max:100'],
                'country_code' => [$memberCount === 1 ? 'nullable' : 'prohibited', 'string', 'max:8'],
                'members' => [$memberCount === 1 ? 'prohibited' : 'required', 'array', 'size:'.$memberCount],
                'members.*.first_name' => ['required', 'string', 'max:100'],
                'members.*.last_name' => ['required', 'string', 'max:100'],
                'members.*.birth_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$tournament->starts_on->format('Y-m-d')],
                'members.*.gender' => ['required', Rule::in(['male', 'female'])],
                'members.*.club' => ['nullable', 'string', 'max:100'],
                'members.*.country_code' => ['nullable', 'string', 'max:8'],
                'music' => [$category?->discipline === 'freestyle' ? 'nullable' : 'prohibited', 'file', 'mimes:mp3,wav,m4a', 'max:20480'],
            ],
            'entryStatus' => ['status' => ['required', Rule::in(['registered', 'checked_in', 'withdrawn'])]],
            default => [],
        };
    }

    public function messages(): array
    {
        return $this->input('discipline', 'recognized') === 'freestyle' ? [
            'execution_mode.in' => 'اجراهای ابداعی فقط نوبتی برگزار می‌شوند؛ اجرای همزمان دو حریف مجاز نیست.',
            'performance_order.in' => 'در ابداعی هر ورودی در هر مرحله یک اجرا دارد و ورودی‌ها به‌ترتیب اجرا می‌کنند.',
        ] : [];
    }
}
