<?php

declare(strict_types=1);

namespace App\Http\Resources\Admin;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ContactSubmissionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'full_name'    => $this->full_name,
            'phone_number' => $this->phone_number,
            'email'        => $this->email,
            'topic'        => $this->topic,
            'message'      => $this->message,
            'created_at'   => $this->created_at?->toIso8601String(),
        ];
    }
}
