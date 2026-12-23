<?php

namespace App\Http\Requests\Platform;

use App\Services\PlatformPendingSignals;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class PendingReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'environment' => ['required', 'in:production,test,native_test,platform'],
            'kind' => ['required', Rule::in(PlatformPendingSignals::KINDS)],
            'resource_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/D'],
            'state' => ['required', 'in:open,in_progress,reviewed'],
            'revision' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'password' => ['sometimes', 'nullable', 'string', 'max:1024'],
        ];
    }
}
