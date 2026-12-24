<?php

namespace App\Http\Requests\PHR;

use App\Support\PHR\PhrClinicalNote;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Says which test an unrecognized series is. `series` and `result_ids` are what the trend page
 * showed, so the choice reaches no result the person did not see.
 */
class ChooseLabTestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'loinc_code' => ['required', 'string', 'max:20', 'regex:'.PhrClinicalNote::LOINC_PATTERN],
            'series' => ['required', 'string', 'size:64'],
            // As many as the series has: the page shows, and offers to set, all of them.
            'result_ids' => ['required', 'array', 'list'],
            'result_ids.*' => ['integer', 'min:1'],
        ];
    }

    /** @return list<int> */
    public function resultIds(): array
    {
        return array_values(array_unique(array_map(intval(...), (array) $this->validated('result_ids'))));
    }
}
