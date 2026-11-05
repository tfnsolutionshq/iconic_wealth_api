<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\GeneratePlatformReportAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlatformReportRequest;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    use ApiResponse;

    public function index(PlatformReportRequest $request, GeneratePlatformReportAction $action): JsonResponse
    {
        $report = $action->execute($request->validated());

        return $this->successResponse(
            data: [
                'summary' => $report['summary'],
                'filters' => $report['filters'],
                'members' => $report['members'],
            ],
            message: 'Platform report generated successfully.',
            meta: $report['meta']
        );
    }
}

