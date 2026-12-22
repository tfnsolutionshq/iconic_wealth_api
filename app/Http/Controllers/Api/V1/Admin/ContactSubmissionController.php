<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListContactSubmissionsRequest;
use App\Http\Resources\Admin\ContactSubmissionResource;
use App\Models\ContactSubmission;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class ContactSubmissionController extends Controller
{
    use ApiResponse;

    public function index(ListContactSubmissionsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $submissions = ContactSubmission::query()
            ->when(isset($validated['search']), function (Builder $q) use ($validated): void {
                $like = '%'.trim((string) $validated['search']).'%';
                $q->where(function (Builder $q) use ($like): void {
                    $q->where('full_name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('phone_number', 'like', $like)
                        ->orWhere('topic', 'like', $like);
                });
            })
            ->when(isset($validated['topic']), fn (Builder $q): Builder => $q->where('topic', $validated['topic']))
            ->when(isset($validated['from']), fn (Builder $q): Builder => $q->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn (Builder $q): Builder => $q->whereDate('created_at', '<=', $validated['to']))
            ->latest()
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: ContactSubmissionResource::collection($submissions->items())->resolve(),
            message: 'Contact submissions retrieved successfully.',
            meta: [
                'current_page' => $submissions->currentPage(),
                'per_page'     => $submissions->perPage(),
                'last_page'    => $submissions->lastPage(),
                'total'        => $submissions->total(),
            ],
        );
    }

    public function show(ContactSubmission $contactSubmission): JsonResponse
    {
        return $this->successResponse(
            data: (new ContactSubmissionResource($contactSubmission))->resolve(),
            message: 'Contact submission retrieved successfully.',
        );
    }
}
