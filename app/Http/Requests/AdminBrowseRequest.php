<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AdminBrowseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:5000'],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'provider' => ['sometimes', 'in:mercadopago,cielo'],
            'source' => ['sometimes', 'in:campaign,organic,unknown'],
            'status' => ['sometimes', 'string', 'max:40', 'regex:/^[a-z_]+$/'],
            'listing' => ['sometimes', 'string', 'max:80', 'regex:/^[A-Za-z0-9_-]+$/'],
            'days' => ['sometimes', 'integer', 'in:7,30'],
        ];
    }
}
