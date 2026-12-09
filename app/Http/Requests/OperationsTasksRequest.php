<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class OperationsTasksRequest extends FormRequest
{
    /**
     * JWT, sessão vigente e cases.manage permanecem no grupo da rota.
     * Esta request valida apenas os filtros de leitura da fila operacional.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $overdue = $this->input('overdue');
        if (! is_string($overdue)) {
            return;
        }

        $normalized = strtolower(trim($overdue));
        if (in_array($normalized, ['true', '1'], true)) {
            $this->merge(['overdue' => true]);
        } elseif (in_array($normalized, ['false', '0'], true)) {
            $this->merge(['overdue' => false]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'status' => [
                'sometimes',
                Rule::in(['all', 'open', 'pending', 'doing', 'done', 'cancelled']),
            ],
            'priority' => ['sometimes', Rule::in(['all', 'low', 'normal', 'high'])],
            'scope' => ['sometimes', Rule::in(['all', 'mine'])],
            'overdue' => ['sometimes', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];

        if ($this->input('overdue') !== true) {
            $rules['from'] = ['sometimes', 'date_format:Y-m-d'];
            $rules['to'] = ['sometimes', 'date_format:Y-m-d'];
        }

        return $rules;
    }
}
