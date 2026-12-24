<?php

namespace App\Http\Requests\PHR;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSinusEventFeedbackBatchRequest extends FormRequest
{
    /**
     * As for enrollments: each document carries an embedding, about 5.5 KB of base64 at
     * YAMNet's 1024 dimensions and at most about 22 KB at the 4096 the column holds, so
     * 100 of them stay well inside PHP's default 8 MB post_max_size.
     */
    public const MAX_BATCH = 100;

    public function authorize(): bool
    {
        return auth()->check();
    }

    /**
     * CSRF-exempt (bearer devices carry no session token), so form-encoded
     * bodies must be refused — see StoreRespiratoryEventBatchRequest.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->isJson()) {
            abort(415, 'This endpoint only accepts application/json request bodies.');
        }
    }

    /**
     * Only the envelope is validated here; each document is validated on its own, so one
     * bad document yields a `rejected` result instead of failing the whole batch.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'documents' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH],
            'documents.*' => ['array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'documents.max' => 'A batch may contain at most '.self::MAX_BATCH.' feedback documents.',
        ];
    }
}
