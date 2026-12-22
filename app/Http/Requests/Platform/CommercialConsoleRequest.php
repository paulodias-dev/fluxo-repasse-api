<?php

namespace App\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;

final class CommercialConsoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // PlatformOperator and route scopes authorize the request.
    }

    public function rules(): array
    {
        return [
            'environment' => ['sometimes', 'in:production,test,native_test'],
            'status' => ['sometimes', 'in:recurring,expiring,expired,pending,in_process,authorized,active,paused,cancelled,superseded,conflict,approved,rejected,refunded,charged_back,in_mediation'],
            'segment' => ['sometimes', 'in:idle,conversion,quota,paid,unpaid'],
            'channel' => ['sometimes', 'in:mercado_pago,apple,google_play'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'from' => ['required_with:to', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:10', 'max:100'],
        ];
    }

    public function filters(): array
    {
        $v = $this->validated();
        if (isset($v['from']) && \Carbon\CarbonImmutable::parse($v['from'])->diffInDays(\Carbon\CarbonImmutable::parse($v['to'])) > 365) {
            throw \Illuminate\Validation\ValidationException::withMessages(['from' => 'O período não pode superar 366 dias.']);
        }

        return $v;
    }
}
