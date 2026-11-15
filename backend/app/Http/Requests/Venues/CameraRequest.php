<?php

namespace App\Http\Requests\Venues;

use App\Models\Camera;
use App\Models\Venue;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CameraRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('venue.devices', $this->route('camera') ?? $this->route('venue'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $camera = $this->route('camera');
        $venue = $this->route('venue');
        $venueId = $camera instanceof Camera ? $camera->venue_id : ($venue instanceof Venue ? $venue->id : null);
        $req = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$req, 'string', 'min:1', 'max:120'],
            // The device must belong to the same venue (and organization).
            'edge_device_id' => [$req, 'integer', Rule::exists('edge_devices', 'id')->where('venue_id', $venueId)->where('organization_id', $this->organizationId($camera, $venue))],
            'source_type' => ['sometimes', 'in:rtsp,file'],
            'rtsp_url' => ['sometimes', 'nullable', 'string', 'max:1000', 'regex:#^rtsps?://\S+$#i'],
            'file_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'fps_target' => ['sometimes', 'integer', 'between:1,10'],
        ];
    }

    /** @return list<\Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $camera = $this->route('camera');
            $type = $this->input('source_type', $camera instanceof Camera ? $camera->source_type : 'rtsp');

            if ($type === 'rtsp') {
                $hasUrl = $this->filled('rtsp_url') || ($camera instanceof Camera && $camera->rtsp_url_encrypted !== null && ! $this->has('rtsp_url') && $camera->source_type === 'rtsp');
                if (! $hasUrl) {
                    $validator->errors()->add('rtsp_url', __('validation.required', ['attribute' => 'rtsp_url']));
                }
            } else {
                $hasPath = $this->filled('file_path') || ($camera instanceof Camera && $camera->file_path !== null && ! $this->has('file_path'));
                if (! $hasPath) {
                    $validator->errors()->add('file_path', __('validation.required', ['attribute' => 'file_path']));
                }
            }
        }];
    }

    private function organizationId(mixed $camera, mixed $venue): ?int
    {
        return match (true) {
            $camera instanceof Camera => $camera->organization_id,
            $venue instanceof Venue => $venue->organization_id,
            default => null,
        };
    }
}
