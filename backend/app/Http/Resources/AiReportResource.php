<?php

namespace App\Http\Resources;

use App\Models\AiReport;
use App\Support\Iso;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AiReport */
class AiReportResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'venue_id' => $this->venue_id,
            'period_type' => $this->period_type,
            'period_start' => $this->period_start->toDateString(),
            'period_end' => $this->period_end->toDateString(),
            'language' => $this->language,
            'text' => $this->text,
            'structured' => $this->structured,
            'model' => $this->model,
            'created_at' => Iso::format($this->created_at),
        ];
    }
}
