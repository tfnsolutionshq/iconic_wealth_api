<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Public;

use App\Enums\TestimonialStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\TestimonialResource;
use App\Models\Testimonial;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TestimonialController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $testimonials = Testimonial::query()
            ->where('status', TestimonialStatus::PUBLISHED)
            ->latest('published_at')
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
}
