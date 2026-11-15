<?php

namespace App\Http\Requests\Venues;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** Create (POST) and update (PATCH) of a venue. */
class VenueRequest extends FormRequest
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** Authorization runs before validation so a forbidden user never learns anything from 422 details. */
    public function authorize(): bool
    {
        return $this->isMethod('POST') ? Gate::allows('venue.create') : Gate::allows('venue.settings', $this->route('venue'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:2', 'max:160'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:80'],
            'country' => ['nullable', 'string', 'size:2'],
            'timezone' => [$req, 'timezone:all'],
            'locale' => ['sometimes', 'in:ru,tg,en'],
            'status' => ['sometimes', 'in:active,paused'],
            'working_hours' => ['sometimes', 'array'],
            'working_hours.*' => ['array'],
            'working_hours.*.*' => ['array', 'size:2'],
            'working_hours.*.*.*' => ['regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $hours = $this->input('working_hours');
            if (! is_array($hours)) {
                return;
            }
            foreach ($hours as $day => $intervals) {
                if (! in_array($day, self::DAYS, true)) {
                    $validator->errors()->add("working_hours.$day", __('validation.in', ['attribute' => 'working_hours']));

                    continue;
                }
                foreach ((array) $intervals as $i => $pair) {
                    if (is_array($pair) && count($pair) === 2 && $pair[0] >= $pair[1]) {
                        $validator->errors()->add("working_hours.$day.$i", __('validation.lt.string', ['attribute' => 'working_hours', 'value' => $pair[1]]));
                    }
                }
            }
        }];
    }
}
