<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ReviewResolvedFindingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The fixed findings the admin was shown and confirmed, each with the version shown (see ReviewResolvedFindings).
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'findings' => ['required', 'array', 'max:100'],
            'findings.*.id' => ['required', 'integer', 'distinct'],
            'findings.*.version' => ['nullable', 'integer'],
        ];
    }

    /**
     * @return array<int, int|null> Finding id => version.
     */
    public function findingVersions(): array
    {
        return $this->safe()->collect('findings')
            ->mapWithKeys(fn (array $finding): array => [(int) $finding['id'] => isset($finding['version']) ? (int) $finding['version'] : null])
            ->all();
    }
}
