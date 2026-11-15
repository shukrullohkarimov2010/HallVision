<?php

namespace App\Http\Requests\Venues;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** PATCH /venues/{id}/privacy. Turning face blur off needs confirm_responsibility=true (06 section 9). */
class UpdatePrivacyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('venue.settings', $this->route('venue'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'clips_enabled' => ['sometimes', 'boolean'],
            'blur_faces' => ['sometimes', 'boolean'],
            'clip_retention_days' => ['sometimes', 'integer', 'between:7,90'],
            'confirm_responsibility' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->has('blur_faces') && ! $this->boolean('blur_faces') && ! $this->boolean('confirm_responsibility')) {
                $validator->errors()->add('confirm_responsibility', __('validation.accepted', ['attribute' => 'confirm_responsibility']));
            }
        }];
    }
}
