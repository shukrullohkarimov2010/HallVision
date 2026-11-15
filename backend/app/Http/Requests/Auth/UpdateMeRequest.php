<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class UpdateMeRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'locale' => ['sometimes', 'required', 'in:ru,tg,en'],
            'password' => ['sometimes', 'required', 'string', 'max:255', Password::min(10)->letters()->numbers()],
            'current_password' => ['required_with:password', 'string', 'current_password'],
        ];
    }
}
