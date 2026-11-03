<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\TestimonialStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreTestimonialRequest;
use App\Http\Requests\Admin\UpdateTestimonialRequest;
use App\Http\Resources\TestimonialResource;
use App\Models\Testimonial;
use App\Support\Permissions;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TestimonialController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $this->authorize(Permissions::TESTIMONIALS_VIEW_ANY);

        $testimonials = Testimonial::query()
            ->with('createdBy')
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest()
            ->paginate((int) ($request->query('per_page', 15)));

        return $this->successResponse(
            data: TestimonialResource::collection($testimonials->items())->resolve(),
            message: 'Testimonials retrieved successfully.',
            meta: [
                'current_page' => $testimonials->currentPage(),
                'per_page' => $testimonials->perPage(),
                'last_page' => $testimonials->lastPage(),
                'total' => $testimonials->total(),
            ]
        );
    }

    public function store(StoreTestimonialRequest $request): JsonResponse
    {
        /** @var \App\Models\User $actor */
        $actor = $request->user();

        $testimonial = Testimonial::create([
            ...$request->validated(),
            'status' => $request->input('status', TestimonialStatus::DRAFT->value),
            'published_at' => $request->input('status') === TestimonialStatus::PUBLISHED->value ? now() : null,
            'created_by_id' => $actor->id,
        ]);

        $testimonial->load('createdBy');

        return $this->successResponse(
            data: new TestimonialResource($testimonial),
            message: 'Testimonial created successfully.',
            code: Response::HTTP_CREATED
        );
    }

    public function update(UpdateTestimonialRequest $request, Testimonial $testimonial): JsonResponse
    {
        /** @var \App\Models\User $actor */
        $actor = $request->user();

        $testimonial->update([
            ...$request->validated(),
            'updated_by_id' => $actor->id,
        ]);

        $testimonial->load('createdBy');

        return $this->successResponse(
            data: new TestimonialResource($testimonial),
            message: 'Testimonial updated successfully.'
        );
    }

    public function destroy(Request $request, Testimonial $testimonial): JsonResponse
    {
        $this->authorize(Permissions::TESTIMONIALS_DELETE);

        $testimonial->delete();

        return $this->successResponse(message: 'Testimonial deleted successfully.');
    }

    public function publish(Request $request, Testimonial $testimonial): JsonResponse
    {
        $this->authorize(Permissions::TESTIMONIALS_PUBLISH);

        /** @var \App\Models\User $actor */
        $actor = $request->user();

        $testimonial->update([
            'status' => TestimonialStatus::PUBLISHED,
            'published_at' => now(),
            'updated_by_id' => $actor->id,
        ]);

        $testimonial->load('createdBy');

        return $this->successResponse(
            data: new TestimonialResource($testimonial),
            message: 'Testimonial published successfully.'
        );
    }

    public function unpublish(Request $request, Testimonial $testimonial): JsonResponse
    {
        $this->authorize(Permissions::TESTIMONIALS_PUBLISH);

        /** @var \App\Models\User $actor */
        $actor = $request->user();

        $testimonial->update([
            'status' => TestimonialStatus::DRAFT,
            'updated_by_id' => $actor->id,
        ]);

        $testimonial->load('createdBy');

        return $this->successResponse(
            data: new TestimonialResource($testimonial),
            message: 'Testimonial unpublished successfully.'
        );
    }

    public function draft(Request $request, Testimonial $testimonial): JsonResponse
    {
        $this->authorize(Permissions::TESTIMONIALS_UPDATE);

        /** @var \App\Models\User $actor */
        $actor = $request->user();

        $testimonial->update([
            'status' => TestimonialStatus::DRAFT,
            'published_at' => null,
            'updated_by_id' => $actor->id,
        ]);

        $testimonial->load('createdBy');

        return $this->successResponse(
            data: new TestimonialResource($testimonial),
            message: 'Testimonial moved to draft.'
        );
    }
}
