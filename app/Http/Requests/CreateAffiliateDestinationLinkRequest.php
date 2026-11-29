<?php

namespace App\Http\Requests;

use App\Services\AffiliateDestinationUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CreateAffiliateDestinationLinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'destinationUrl' => ['required', 'string', 'max:2048'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $validator->errors()->has('destinationUrl')
                && AffiliateDestinationUrl::normalize((string) $this->input('destinationUrl')) === null) {
                $validator->errors()->add('destinationUrl', 'Informe um endereço público deste site.');
            }
        }];
    }
}
