<?php

namespace App\Http\Requests\Venues;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class EdgeDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('venue.devices', $this->route('edge_device') ?? $this->route('venue'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:1', 'max:120'],
            // PATCH only: switch a device off (403 for the agent) or back on.
            'status' => ['sometimes', 'in:disabled,enabled'],
        ];
    }
}
