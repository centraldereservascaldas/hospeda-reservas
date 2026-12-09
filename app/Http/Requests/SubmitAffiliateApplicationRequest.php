<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitAffiliateApplicationRequest extends FormRequest
{
    public function rules(): array
    {
        $documentsRequired = config('services.hospeda.affiliate_documents_enabled');
        $imageRules = [
            'bail',
            'required',
            'file',
            'max:2048',
            'extensions:jpg,jpeg,png',
            'mimetypes:image/jpeg,image/png',
            'dimensions:min_width=300,min_height=300,max_width=4096,max_height=4096',
        ];

        return [
            'profileType' => ['required', Rule::in(['individual', 'company'])],
            'companyName' => ['exclude_unless:profileType,company', 'required', 'string', 'max:160'],
            'promotionChannel' => ['nullable', 'string', 'max:160'],
            'identityDocument' => $documentsRequired ? $imageRules : ['prohibited'],
            'companyDocument' => $documentsRequired && $this->input('profileType') === 'company'
                ? $imageRules
                : ['prohibited'],
        ];
    }

    public function messages(): array
    {
        $message = 'Envie uma imagem JPG ou PNG de até 2 MB, entre 300 e 4096 pixels de largura e altura.';

        return [
            'identityDocument.*' => $message,
            'companyDocument.*' => $message,
        ];
    }
}
