<?php

namespace App\Http\Requests\PHR;

use App\Models\PhrGoal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What is measured never changes: that would be another goal. A direction brings its whole target. */
class UpdateGoalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'direction' => [Rule::requiredIf($this->hasAny(['target_low', 'target_high', 'target_secondary'])), 'string', Rule::in(PhrGoal::DIRECTIONS)],
            ...StoreGoalRequest::shared(),
            'set_on' => ['sometimes', 'required', ...explode('|', StoreGoalRequest::day())],
            'target_date' => ['nullable', 'date_format:Y-m-d', 'after:1900-01-01', 'before:2200-01-01'],
            'status' => ['sometimes', 'string', Rule::in(PhrGoal::STATUSES)],
            'finished_on' => ['nullable', Rule::requiredIf($this->input('status') === PhrGoal::FINISHED), ...explode('|', StoreGoalRequest::day())],
            'plan' => ['sometimes', 'array', 'list', 'max:20'],
            'plan.*' => ['array:medication_id,text'],
            'plan.*.medication_id' => ['nullable', 'integer', 'min:1', 'distinct'],
            'plan.*.text' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'plan.max' => 'A plan has at most 20 lines.',
            'plan.*.text.max' => 'A line of the plan has at most 500 characters.',
        ];
    }
}
