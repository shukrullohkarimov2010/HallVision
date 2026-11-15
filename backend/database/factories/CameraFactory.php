<?php

namespace Database\Factories;

use App\Models\Camera;
use App\Models\EdgeDevice;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Camera> */
class CameraFactory extends Factory
{
    protected $model = Camera::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'edge_device_id' => EdgeDevice::factory(),
            'venue_id' => fn (array $attrs) => EdgeDevice::withoutGlobalScopes()->find($attrs['edge_device_id'])->venue_id,
            'organization_id' => fn (array $attrs) => EdgeDevice::withoutGlobalScopes()->find($attrs['edge_device_id'])->organization_id,
            'name' => 'Cam '.fake()->numerify('##'),
            'source_type' => 'rtsp',
            'rtsp_url_encrypted' => 'rtsp://admin:secret@192.168.1.20:554/stream1',
            'fps_target' => 3,
            'status' => 'unknown',
        ];
    }
}
