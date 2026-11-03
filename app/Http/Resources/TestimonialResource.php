<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TestimonialResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'descriptor' => $this->descriptor,
            'content' => $this->content,
            'agreed_to_appear' => $this->agreed_to_appear,
            'status' => $this->status->value,
            'published_at' => $this->published_at?->toIso8601String(),
            'created_by' => [
                'id' => $this->createdBy?->id,
                'full_name' => $this->createdBy?->full_name,
            ],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
