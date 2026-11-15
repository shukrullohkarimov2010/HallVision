<?php

namespace App\Http\Requests\Venues;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** PATCH /venues/{id}/settings: ranges from docs/03-api.md section 5. All keys optional (deep-merged). */
class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('venue.settings', $this->route('venue'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'thresholds' => ['sometimes', 'array'],
            'thresholds.seat_confirm_sec' => ['sometimes', 'integer', 'between:5,120'],
            'thresholds.leave_confirm_sec' => ['sometimes', 'integer', 'between:15,600'],
            'thresholds.free_confirm_sec' => ['sometimes', 'integer', 'between:5,300'],
            'thresholds.serve_confirm_sec' => ['sometimes', 'integer', 'between:1,30'],
            'thresholds.wait_threshold_sec' => ['sometimes', 'integer', 'between:60,1800'],
            'thresholds.cleaning_sla_sec' => ['sometimes', 'integer', 'between:60,3600'],
            'thresholds.long_stay_sec' => ['sometimes', 'integer', 'between:1800,28800'],
            'thresholds.unknown_after_sec' => ['sometimes', 'integer', 'between:15,300'],
            'thresholds.manual_hold_sec' => ['sometimes', 'integer', 'between:30,900'],
            'staff_detection' => ['sometimes', 'array'],
            'staff_detection.mode' => ['sometimes', 'in:uniform,app,both'],
            'staff_detection.min_ratio' => ['sometimes', 'numeric', 'between:0,1'],
            'staff_detection.uniform_hsv' => ['sometimes', 'array'],
            'staff_detection.uniform_hsv.h' => ['sometimes', 'array', 'size:2'],
            'staff_detection.uniform_hsv.h.*' => ['integer', 'between:0,179'],
            'staff_detection.uniform_hsv.s' => ['sometimes', 'array', 'size:2'],
            'staff_detection.uniform_hsv.s.*' => ['integer', 'between:0,255'],
            'staff_detection.uniform_hsv.v' => ['sometimes', 'array', 'size:2'],
            'staff_detection.uniform_hsv.v.*' => ['integer', 'between:0,255'],
            'use_tableware' => ['sometimes', 'boolean'],
            'notifications' => ['sometimes', 'array'],
            'notifications.quiet_hours' => ['sometimes', 'nullable', 'array'],
            'notifications.quiet_hours.from' => ['required_with:notifications.quiet_hours', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'notifications.quiet_hours.to' => ['required_with:notifications.quiet_hours', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ];
    }
}
