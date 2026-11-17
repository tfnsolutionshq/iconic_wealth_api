<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read Announcement $resource
 */
class AnnouncementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $announcement = $this->resource;

        return [
            'id' => $announcement->id,
            'type' => $announcement->type,
            'title' => $announcement->title,
            'message' => $announcement->message,
            'recipients_count' => $announcement->recipients_count,
            'created_by' => $announcement->createdBy === null ? null : [
                'id' => $announcement->createdBy->id,
                'name' => $announcement->createdBy->full_name,
            ],
            'created_at' => $announcement->created_at?->toIso8601String(),
        ];
    }
}
