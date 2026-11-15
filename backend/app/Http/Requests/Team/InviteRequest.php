<?php

namespace App\Http\Requests\Team;

use App\Enums\Role;
use App\Support\Tenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class InviteRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Coarse check (owner / manager somewhere in the organization); scope and role are checked in the controller.
        return Gate::allows('team.manage');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'venue_id' => ['nullable', 'integer', Rule::exists('venues', 'id')->where('organization_id', Tenant::id())],
            'email' => ['required_without:phone', 'nullable', 'string', 'email:rfc', 'max:190', 'prohibits:phone'],
            'phone' => ['required_without:email', 'nullable', 'string', 'regex:/^\+[1-9]\d{7,14}$/'],
            'role' => ['required', Rule::enum(Role::class)],
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                // An owner is always organization-wide (CHECK chk_memberships_owner_org_wide).
                if ($this->input('role') === Role::Owner->value && $this->filled('venue_id')) {
                    $validator->errors()->add('venue_id', __('validation.prohibited'));
                }
            },
        ];
    }
}
