<?php

namespace App\Http\Requests\PHR;

use App\Models\PhrGoal;
use App\Support\PHR\Labs\LabAnalyteCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGoalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'measure' => ['required', 'string', Rule::in(PhrGoal::MEASURES)],
            'analyte' => ['nullable', 'string', Rule::in(array_keys(LabAnalyteCatalog::ANALYTES))],
            'name' => ['nullable', 'string', 'max:120'],
            'unit' => ['nullable', 'string', 'max:50'],
            'direction' => ['required', 'string', Rule::in(PhrGoal::DIRECTIONS)],
            ...self::shared(),
            'set_on' => ['required', ...explode('|', self::day())],
            'target_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:set_on', 'before:2200-01-01'],
            'replaces_goal_id' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, mixed> */
    public static function shared(): array
    {
        $number = ['nullable', 'numeric', 'min:0', 'max:1000000000'];

        return [
            'target_low' => $number,
            'target_high' => $number,
            'target_secondary' => $number,
            'clinician_name' => ['nullable', 'string', 'max:255'],
            'recheck_every' => ['nullable', 'string', Rule::in(array_keys(PhrGoal::RECHECKS))],
            'visit_note' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** A day that has come where the person is, which may be a day ahead of the server's. */
    public static function day(): string
    {
        return 'bail|date_format:Y-m-d|after:1900-01-01|before_or_equal:'.now()->addDay()->toDateString();
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'target_date.after_or_equal' => 'The target date is after the day the goal was set.',
            'set_on.before_or_equal' => 'The goal cannot be set in the future.',
        ];
    }
}
