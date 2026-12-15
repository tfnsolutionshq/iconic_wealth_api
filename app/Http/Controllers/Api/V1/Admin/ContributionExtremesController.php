<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\GetContributionExtremesAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ContributionExtremesRequest;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;

class ContributionExtremesController extends Controller
{
    use ApiResponse;

    public function index(ContributionExtremesRequest $request, GetContributionExtremesAction $action): JsonResponse
    {
        $year = (int) ($request->validated('year') ?? now()->year);

        return $this->successResponse(
            data: ['year' => $year] + $action->execute($year),
            message: 'Highest and lowest total savings for the year retrieved successfully.'
        );
    }
}
