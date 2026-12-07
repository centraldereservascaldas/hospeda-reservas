<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StaysWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'max:100'],
            '_dt' => ['required', 'string', 'max:40', 'date', 'regex:/^\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}(?:\\.\\d{1,6})?(?:Z|[+-]\\d{2}:\\d{2})$/D'],
            'payload' => ['required', 'array'],
        ];
    }
}
