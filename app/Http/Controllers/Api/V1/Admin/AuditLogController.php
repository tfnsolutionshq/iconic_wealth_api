<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\ListAuditLogsAction;
use App\DataTransferObjects\Admin\AuditLogFilterData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListAuditLogsRequest;
use App\Http\Resources\AuditLogResource;
use App\Support\Roles;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class AuditLogController extends Controller
{
    use ApiResponse;

    public function index(ListAuditLogsRequest $request, ListAuditLogsAction $action): JsonResponse
    {
        abort_unless(
            $request->user()?->hasRole(Roles::SUPER_ADMIN),
            Response::HTTP_FORBIDDEN,
            'Only a super administrator can view audit logs.'
        );

        $filters = AuditLogFilterData::fromArray($request->validated());
        $result = $action->execute($filters);

        return $this->successResponse(
            data: AuditLogResource::collection($result['items'])->resolve(),
            message: 'Audit logs retrieved successfully.',
            meta: [
                'current_page' => $result['paginator']->currentPage(),
                'per_page' => $result['paginator']->perPage(),
                'last_page' => $result['paginator']->lastPage(),
                'total' => $result['paginator']->total(),
                'counts' => $result['counts'],
            ]
        );
    }
}

