<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreSharedWishlistRequest extends FormRequest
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
            'property_ids' => ['required', 'array', 'min:1', 'max:50', 'list'],
            'property_ids.*' => ['required', 'string', 'max:100', 'distinct', 'regex:/\A[A-Za-z0-9_-]+\z/'],
        ];
    }
}
