<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ResetPasswordRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string'],
            'login' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:255', Password::min(10)->letters()->numbers()],
        ];
    }
}
