<?php

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateUsageProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('api') !== null;
    }

    public function rules(): array
    {
        return [
            'usage_profile' => ['required', 'string', Rule::in(User::USAGE_PROFILES)],
            'tenant_id' => ['prohibited'],
            'user_id' => ['prohibited'],
            'roles' => ['prohibited'],
            'permissions' => ['prohibited'],
            'role_ids' => ['prohibited'],
            'auth_version' => ['prohibited'],
            'is_active' => ['prohibited'],
        ];
    }
}
