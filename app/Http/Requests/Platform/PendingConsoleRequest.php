<?php

namespace App\Http\Requests\Platform;

use App\Services\PlatformPendingSignals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PendingConsoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'environment' => ['sometimes', 'in:production,test,native_test'],
            'kind' => ['sometimes', Rule::in(PlatformPendingSignals::KINDS)],
            'state' => ['sometimes', 'in:open,in_progress,reviewed'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:10', 'max:100'],
        ];
    }
}
