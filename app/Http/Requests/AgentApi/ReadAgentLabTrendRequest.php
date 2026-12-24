<?php

namespace App\Http\Requests\AgentApi;

use Illuminate\Foundation\Http\FormRequest;

final class ReadAgentLabTrendRequest extends FormRequest
{
    public const int MAX_LIMIT = 200;

    public function authorize(): bool
    {
        return $this->user('api') !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['limit' => ['sometimes', 'integer', 'between:1,'.self::MAX_LIMIT]];
    }

    public function limit(int $default): int
    {
        return (int) ($this->validated('limit') ?? $default);
    }
}
