<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ApproveAffiliateRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'commissionBasisPoints' => ['required', 'integer', 'min:0', 'max:10000'],
            'applicationVersion' => ['sometimes', 'uuid'],
            'documentsReviewed' => ['sometimes', 'boolean'],
        ];
    }
}
