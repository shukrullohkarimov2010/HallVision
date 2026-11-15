<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

/** Used by two-factor confirm and verify (challenge_id only on verify). */
class TwoFactorCodeRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'challenge_id' => ['sometimes', 'required', 'string', 'max:64'],
            'code' => ['required', 'string', 'max:32'],
        ];
    }
}
