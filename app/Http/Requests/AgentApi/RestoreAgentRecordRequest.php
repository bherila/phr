<?php

namespace App\Http\Requests\AgentApi;

use App\Support\AgentApi\AgentRecordSearchCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * records.restore (#468): which deleted record, and the version of its tombstone the caller
 * read (changes.list, or the delete's own answer), so only the delete it saw is undone.
 */
final class RestoreAgentRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('api') !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'resource_type' => ['required', 'string', Rule::in(AgentRecordSearchCatalog::ids())],
            'record_id' => ['required', 'integer', 'min:1'],
            'expected_version' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ];
    }

    public function resourceType(): string
    {
        return (string) $this->validated('resource_type');
    }

    public function recordId(): int
    {
        return (int) $this->validated('record_id');
    }

    public function expectedVersion(): string
    {
        return (string) $this->validated('expected_version');
    }
}
